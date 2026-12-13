package main

import (
	"bufio"
	"context"
	"errors"
	"log/slog"
	"net"
	"strconv"
	"sync"
	"time"
)

const (
	// How long a released port stays unbound even if the panel still lists the
	// server (the server is starting, or the panel hasn't caught up yet). A new
	// sleep (a different slept_at from the panel) ends the hold early.
	releaseHold = 3 * time.Minute

	readTimeout  = 5 * time.Second
	wakeTimeout  = 15 * time.Second
	writeTimeout = 5 * time.Second

	defaultWakeMessage = "Waking up, rejoin in about a minute"
	panelDownMessage   = "Couldn't reach the panel to wake the server. Try again in a minute."
)

// SleepingServer is one entry from the panel's list.
type SleepingServer struct {
	UUID string `json:"uuid"`
	IP   string `json:"ip"`
	Port int    `json:"port"`
	MOTD string `json:"motd"`
	// SleptAt identifies this sleep (the panel's slept_at, unix seconds). Only
	// compared for equality: a new value means the server fell asleep again.
	SleptAt int64 `json:"slept_at,omitempty"`
}

func (s SleepingServer) addr() string {
	ip := s.IP
	if ip == "" {
		ip = "0.0.0.0"
	}
	return net.JoinHostPort(ip, strconv.Itoa(s.Port))
}

// Waker asks the panel to start a server.
type Waker interface {
	Wake(ctx context.Context, uuid, player string) (ok bool, message string, err error)
}

type entry struct {
	server SleepingServer
	ln     net.Listener
}

// Doorbell holds one listener per sleeping server.
type Doorbell struct {
	waker  Waker
	log    *slog.Logger
	listen func(network, address string) (net.Listener, error)
	now    func() time.Time

	mu       sync.Mutex
	entries  map[string]*entry
	held     map[string]hold   // uuid -> released until (and which sleep it was)
	seen     map[string]int64  // uuid -> SleptAt from the last panel list
	failures map[string]string // uuid -> last bind error (logged once)
}

type hold struct {
	until   time.Time
	sleptAt int64
}

func NewDoorbell(waker Waker, log *slog.Logger) *Doorbell {
	return &Doorbell{
		waker:    waker,
		log:      log,
		listen:   net.Listen,
		now:      time.Now,
		entries:  map[string]*entry{},
		held:     map[string]hold{},
		seen:     map[string]int64{},
		failures: map[string]string{},
	}
}

// Sync makes the listeners match the panel's list.
func (d *Doorbell) Sync(servers []SleepingServer) {
	d.mu.Lock()
	defer d.mu.Unlock()

	want := map[string]SleepingServer{}
	for _, s := range servers {
		if s.UUID == "" || s.Port < 1 || s.Port > 65535 {
			continue
		}
		want[s.UUID] = s
	}
	for uuid, e := range d.entries {
		s, ok := want[uuid]
		if !ok || s.addr() != e.server.addr() {
			d.closeLocked(uuid)
			continue
		}
		e.server.MOTD = s.MOTD
	}
	now := d.now()
	for uuid, h := range d.held {
		s, listed := want[uuid]
		// Expired, or the panel says it fell asleep again since the release.
		if now.After(h.until) || (listed && s.SleptAt != 0 && s.SleptAt != h.sleptAt) {
			delete(d.held, uuid)
		}
	}
	d.seen = map[string]int64{}
	for uuid, s := range want {
		d.seen[uuid] = s.SleptAt
	}
	for uuid, s := range want {
		if _, ok := d.entries[uuid]; ok {
			continue
		}
		if _, held := d.held[uuid]; held {
			continue
		}
		d.bindLocked(s)
	}
	for uuid := range d.failures {
		if _, ok := want[uuid]; !ok {
			delete(d.failures, uuid)
		}
	}
}

// Release drops a server's listener and keeps the port free for a while, so
// the server's container can bind it. Returns whether a listener was held.
func (d *Doorbell) Release(uuid string) bool {
	d.mu.Lock()
	defer d.mu.Unlock()
	d.held[uuid] = hold{until: d.now().Add(releaseHold), sleptAt: d.seen[uuid]}
	return d.closeLocked(uuid)
}

// Held is how many ports are bound right now.
func (d *Doorbell) Held() int {
	d.mu.Lock()
	defer d.mu.Unlock()
	return len(d.entries)
}

// Close drops every listener.
func (d *Doorbell) Close() {
	d.mu.Lock()
	defer d.mu.Unlock()
	for uuid := range d.entries {
		d.closeLocked(uuid)
	}
}

func (d *Doorbell) closeLocked(uuid string) bool {
	e, ok := d.entries[uuid]
	if !ok {
		return false
	}
	delete(d.entries, uuid)
	_ = e.ln.Close() // returns once the socket is closed: the port is free
	return true
}

func (d *Doorbell) bindLocked(s SleepingServer) {
	ln, err := d.listen("tcp", s.addr())
	if err != nil {
		// Usually the server is running and owns the port; try again next sync.
		if d.failures[s.UUID] != err.Error() {
			d.log.Info("cannot bind sleeping server's port", "uuid", s.UUID, "addr", s.addr(), "error", err)
			d.failures[s.UUID] = err.Error()
		}
		return
	}
	delete(d.failures, s.UUID)
	e := &entry{server: s, ln: ln}
	d.entries[s.UUID] = e
	d.log.Info("listening for sleeping server", "uuid", s.UUID, "addr", s.addr())
	go d.accept(e)
}

func (d *Doorbell) accept(e *entry) {
	for {
		conn, err := e.ln.Accept()
		if err != nil {
			if errors.Is(err, net.ErrClosed) {
				return
			}
			var ne net.Error
			if errors.As(err, &ne) && ne.Timeout() {
				continue
			}
			return
		}
		go d.handle(e, conn)
	}
}

func (d *Doorbell) motd(e *entry) string {
	d.mu.Lock()
	defer d.mu.Unlock()
	return e.server.MOTD
}

// handle speaks just enough protocol to answer a status ping or catch a login.
func (d *Doorbell) handle(e *entry, conn net.Conn) {
	defer conn.Close()
	_ = conn.SetDeadline(time.Now().Add(readTimeout))
	r := bufio.NewReaderSize(conn, 512)

	first, err := r.Peek(1)
	if err != nil || first[0] == legacyPingByte {
		return // pre-1.7 ping or nothing: ignore
	}
	p, err := readPacket(r)
	if err != nil {
		return
	}
	hs, err := parseHandshake(p)
	if err != nil {
		return
	}

	switch hs.nextState {
	case stateStatus:
		d.status(e, conn, r, hs)
	case stateLogin, stateTransfer:
		d.login(e, conn, r)
	}
}

// status answers the list ping. It never wakes the server.
func (d *Doorbell) status(e *entry, conn net.Conn, r *bufio.Reader, hs handshake) {
	p, err := readPacket(r)
	if err != nil || p.id != 0x00 {
		return
	}
	if _, err := conn.Write(statusPacket(d.motd(e), hs.protocol)); err != nil {
		return
	}
	p, err = readPacket(r)
	if err != nil {
		return
	}
	if payload, err := readPing(p); err == nil {
		_, _ = conn.Write(pongPacket(payload))
	}
}

// login: free the port first, then ask the panel to wake the server, then
// kick the player with a "rejoin" message (or the panel's reason).
func (d *Doorbell) login(e *entry, conn net.Conn, r *bufio.Reader) {
	p, err := readPacket(r)
	if err != nil {
		return
	}
	player, err := parseLoginStart(p)
	if err != nil {
		return
	}
	uuid := e.server.UUID
	d.Release(uuid)

	ctx, cancel := context.WithTimeout(context.Background(), wakeTimeout)
	defer cancel()
	ok, message, err := d.waker.Wake(ctx, uuid, player)
	switch {
	case err != nil:
		d.log.Warn("wake request failed", "uuid", uuid, "player", player, "error", err)
		message = panelDownMessage
		d.rebind(e.server)
	case !ok:
		d.log.Info("wake refused", "uuid", uuid, "player", player, "reason", message)
		d.rebind(e.server)
	default:
		d.log.Info("woke server", "uuid", uuid, "player", player)
	}
	if message == "" {
		message = defaultWakeMessage
	}
	_ = conn.SetWriteDeadline(time.Now().Add(writeTimeout))
	_, _ = conn.Write(loginDisconnectPacket(message))
}

// rebind takes a server back after a wake that didn't start it.
func (d *Doorbell) rebind(s SleepingServer) {
	d.mu.Lock()
	defer d.mu.Unlock()
	delete(d.held, s.UUID)
	if _, ok := d.entries[s.UUID]; !ok {
		d.bindLocked(s)
	}
}
