package main

import (
	"bufio"
	"context"
	"encoding/binary"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"
)

type fakeWaker struct {
	mu      sync.Mutex
	calls   []string
	ok      bool
	message string
	err     error
	// portFreeAtWake records whether the port could be bound when Wake ran.
	portFreeAtWake bool
	addr           string
}

func (f *fakeWaker) Wake(_ context.Context, uuid, player string) (bool, string, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	f.calls = append(f.calls, uuid+":"+player)
	if f.addr != "" {
		if ln, err := net.Listen("tcp", f.addr); err == nil {
			f.portFreeAtWake = true
			ln.Close()
		}
	}
	return f.ok, f.message, f.err
}

func (f *fakeWaker) count() int {
	f.mu.Lock()
	defer f.mu.Unlock()
	return len(f.calls)
}

func quietLog() *slog.Logger { return slog.New(slog.NewTextHandler(io.Discard, nil)) }

// freePort finds a loopback port nobody is using.
func freePort(t *testing.T) int {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	return ln.Addr().(*net.TCPAddr).Port
}

func startBell(t *testing.T, w *fakeWaker) (*Doorbell, SleepingServer) {
	t.Helper()
	srv := SleepingServer{UUID: "aaaa-bbbb", IP: "127.0.0.1", Port: freePort(t), MOTD: "zzz"}
	w.addr = srv.addr()
	bell := NewDoorbell(w, quietLog())
	t.Cleanup(bell.Close)
	bell.Sync([]SleepingServer{srv})
	if bell.Held() != 1 {
		t.Fatalf("held = %d", bell.Held())
	}
	return bell, srv
}

func dial(t *testing.T, s SleepingServer) (net.Conn, *bufio.Reader) {
	t.Helper()
	c, err := net.DialTimeout("tcp", s.addr(), time.Second)
	if err != nil {
		t.Fatal(err)
	}
	_ = c.SetDeadline(time.Now().Add(3 * time.Second))
	t.Cleanup(func() { c.Close() })
	return c, bufio.NewReader(c)
}

func readJSONString(t *testing.T, r *bufio.Reader, wantID int32) string {
	t.Helper()
	p, err := readPacket(r)
	if err != nil {
		t.Fatal(err)
	}
	if p.id != wantID {
		t.Fatalf("packet id %d, want %d", p.id, wantID)
	}
	s, err := readString(p.data, 32767)
	if err != nil {
		t.Fatal(err)
	}
	return s
}

func TestStatusPingNeverWakes(t *testing.T) {
	w := &fakeWaker{ok: true}
	bell, srv := startBell(t, w)

	c, r := dial(t, srv)
	c.Write(handshakeBytes(767, "localhost", uint16(srv.Port), stateStatus))
	c.Write(framePacket(0x00, nil))
	raw := readJSONString(t, r, 0x00)
	if !strings.Contains(raw, `"text":"zzz"`) || !strings.Contains(raw, `"protocol":767`) {
		t.Fatalf("status = %s", raw)
	}
	var ping [8]byte
	binary.BigEndian.PutUint64(ping[:], 42)
	c.Write(framePacket(0x01, ping[:]))
	p, err := readPacket(r)
	if err != nil || p.id != 0x01 {
		t.Fatalf("pong: %v id=%d", err, p.id)
	}
	if v, _ := readPing(p); v != 42 {
		t.Fatalf("pong payload %d", v)
	}
	if w.count() != 0 || bell.Held() != 1 {
		t.Fatalf("status ping woke the server: calls=%d held=%d", w.count(), bell.Held())
	}
}

func TestLoginReleasesPortBeforeWaking(t *testing.T) {
	w := &fakeWaker{ok: true}
	bell, srv := startBell(t, w)

	c, r := dial(t, srv)
	c.Write(handshakeBytes(767, "localhost", uint16(srv.Port), stateLogin))
	c.Write(framePacket(0x00, append(appendString(nil, "Alex"), make([]byte, 16)...)))
	raw := readJSONString(t, r, 0x00)
	if !strings.Contains(raw, defaultWakeMessage) {
		t.Fatalf("disconnect = %s", raw)
	}
	if w.count() != 1 || w.calls[0] != "aaaa-bbbb:Alex" {
		t.Fatalf("calls = %v", w.calls)
	}
	if !w.portFreeAtWake {
		t.Fatal("port was still held when the panel was asked to wake")
	}
	if bell.Held() != 0 {
		t.Fatal("listener still held after wake")
	}
	// The panel still lists it until the server reports running: stay off the port.
	bell.Sync([]SleepingServer{srv})
	if bell.Held() != 0 {
		t.Fatal("rebound a just-woken server's port")
	}
}

func TestRefusedWakeKicksWithReasonAndRebinds(t *testing.T) {
	w := &fakeWaker{ok: false, message: "Your plan is at its limit."}
	bell, srv := startBell(t, w)

	c, r := dial(t, srv)
	c.Write(handshakeBytes(767, "localhost", uint16(srv.Port), stateLogin))
	c.Write(framePacket(0x00, appendString(nil, "Alex")))
	raw := readJSONString(t, r, 0x00)
	if !strings.Contains(raw, "Your plan is at its limit.") {
		t.Fatalf("disconnect = %s", raw)
	}
	if bell.Held() != 1 {
		t.Fatal("port not taken back after a refused wake")
	}
}

func TestPanelDownKicksAndRebinds(t *testing.T) {
	w := &fakeWaker{err: io.ErrUnexpectedEOF}
	bell, srv := startBell(t, w)

	c, r := dial(t, srv)
	c.Write(handshakeBytes(767, "localhost", uint16(srv.Port), stateLogin))
	c.Write(framePacket(0x00, appendString(nil, "Alex")))
	if raw := readJSONString(t, r, 0x00); !strings.Contains(raw, "Couldn't reach the panel") {
		t.Fatalf("disconnect = %s", raw)
	}
	if bell.Held() != 1 {
		t.Fatal("port not taken back")
	}
}

func TestLegacyAndGarbageIgnored(t *testing.T) {
	w := &fakeWaker{ok: true}
	bell, srv := startBell(t, w)

	for _, junk := range [][]byte{
		{0xFE, 0x01, 0xFA},
		{0xff, 0xff, 0xff, 0xff, 0xff, 0xff},
		appendVarInt(nil, 1_000_000),
		framePacket(0x05, []byte("hello")),
	} {
		c, r := dial(t, srv)
		c.Write(junk)
		if _, err := r.ReadByte(); err == nil {
			t.Errorf("got a reply to % x", junk[:3])
		}
	}
	if w.count() != 0 || bell.Held() != 1 {
		t.Fatalf("calls=%d held=%d", w.count(), bell.Held())
	}
}

func TestSyncAddsRemovesAndUpdates(t *testing.T) {
	w := &fakeWaker{}
	bell := NewDoorbell(w, quietLog())
	defer bell.Close()
	a := SleepingServer{UUID: "a", IP: "127.0.0.1", Port: freePort(t), MOTD: "one"}
	b := SleepingServer{UUID: "b", IP: "127.0.0.1", Port: freePort(t), MOTD: "two"}

	bell.Sync([]SleepingServer{a, b})
	if bell.Held() != 2 {
		t.Fatalf("held = %d", bell.Held())
	}
	a.MOTD = "changed"
	bell.Sync([]SleepingServer{a})
	if bell.Held() != 1 {
		t.Fatalf("held = %d", bell.Held())
	}
	if ln, err := net.Listen("tcp", b.addr()); err != nil {
		t.Fatalf("b's port not freed: %v", err)
	} else {
		ln.Close()
	}
	c, r := dial(t, a)
	c.Write(handshakeBytes(767, "x", 1, stateStatus))
	c.Write(framePacket(0x00, nil))
	if raw := readJSONString(t, r, 0x00); !strings.Contains(raw, "changed") {
		t.Fatalf("motd not updated: %s", raw)
	}
	// A port someone else owns is skipped without breaking the rest.
	taken, _ := net.Listen("tcp", "127.0.0.1:0")
	defer taken.Close()
	busy := SleepingServer{UUID: "busy", IP: "127.0.0.1", Port: taken.Addr().(*net.TCPAddr).Port}
	bell.Sync([]SleepingServer{a, busy})
	if bell.Held() != 1 {
		t.Fatalf("held = %d", bell.Held())
	}
}

func TestReleaseAPI(t *testing.T) {
	w := &fakeWaker{}
	bell, srv := startBell(t, w)
	api := NewAPI(bell)
	h := api.Handler()

	post := func(auth, body string) *httptest.ResponseRecorder {
		req := httptest.NewRequest(http.MethodPost, "/release", strings.NewReader(body))
		if auth != "" {
			req.Header.Set("Authorization", auth)
		}
		rec := httptest.NewRecorder()
		h.ServeHTTP(rec, req)
		return rec
	}

	if rec := post("Bearer x", `{"uuid":"aaaa-bbbb"}`); rec.Code != http.StatusServiceUnavailable {
		t.Fatalf("before key: %d", rec.Code)
	}
	api.SetKey("secret-key")
	if rec := post("Bearer wrong", `{"uuid":"aaaa-bbbb"}`); rec.Code != http.StatusUnauthorized {
		t.Fatalf("wrong key: %d", rec.Code)
	}
	if rec := post("", `{"uuid":"aaaa-bbbb"}`); rec.Code != http.StatusUnauthorized {
		t.Fatalf("no key: %d", rec.Code)
	}
	if rec := post("Bearer secret-key", `{}`); rec.Code != http.StatusBadRequest {
		t.Fatalf("no uuid: %d", rec.Code)
	}
	rec := post("Bearer secret-key", `{"uuid":"aaaa-bbbb"}`)
	if rec.Code != http.StatusOK || !strings.Contains(rec.Body.String(), `"released":true`) {
		t.Fatalf("release: %d %s", rec.Code, rec.Body)
	}
	// When /release answers, the port is already free.
	ln, err := net.Listen("tcp", srv.addr())
	if err != nil {
		t.Fatalf("port not free after release: %v", err)
	}
	ln.Close()
	bell.Sync([]SleepingServer{srv})
	if bell.Held() != 0 {
		t.Fatal("released server rebound on next sync")
	}
	rec = post("Bearer secret-key", `{"uuid":"aaaa-bbbb"}`)
	if !strings.Contains(rec.Body.String(), `"released":false`) {
		t.Fatalf("second release: %s", rec.Body)
	}
}

func TestNewSleepEndsTheHoldEarly(t *testing.T) {
	w := &fakeWaker{}
	srv := SleepingServer{UUID: "aaaa-bbbb", IP: "127.0.0.1", Port: freePort(t), MOTD: "zzz", SleptAt: 1000}
	w.addr = srv.addr()
	bell := NewDoorbell(w, quietLog())
	t.Cleanup(bell.Close)
	bell.Sync([]SleepingServer{srv})
	bell.Release(srv.UUID)

	// Same sleep still listed (a panel Start, before the panel clears the flag): keep the port free.
	bell.Sync([]SleepingServer{srv})
	if bell.Held() != 0 {
		t.Fatal("rebound the same sleep during the hold")
	}
	// It woke and fell asleep again within the hold: take the port back.
	srv.SleptAt = 1090
	bell.Sync([]SleepingServer{srv})
	if bell.Held() != 1 {
		t.Fatal("not rebound after a new sleep")
	}
}

func TestReleaseHoldExpires(t *testing.T) {
	w := &fakeWaker{}
	bell, srv := startBell(t, w)
	now := time.Now()
	bell.now = func() time.Time { return now }
	bell.Release(srv.UUID)
	bell.Sync([]SleepingServer{srv})
	if bell.Held() != 0 {
		t.Fatal("rebound during hold")
	}
	now = now.Add(releaseHold + time.Second)
	bell.Sync([]SleepingServer{srv})
	if bell.Held() != 1 {
		t.Fatal("not rebound after hold expired")
	}
}

func TestPanelClient(t *testing.T) {
	var gotAuth, gotQuery string
	var gotWake map[string]string
	ts := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotAuth = r.Header.Get("Authorization")
		switch r.URL.Path {
		case "/api/remote/dacatz/doorbell/servers":
			gotQuery = r.URL.RawQuery
			w.Write([]byte(`{"servers":[{"uuid":"u1","ip":"10.0.0.2","port":25565,"motd":"hi"}],"release_key":"rk"}`))
		case "/api/remote/dacatz/doorbell/wake":
			json.NewDecoder(r.Body).Decode(&gotWake)
			w.Write([]byte(`{"ok":false,"message":"Box guard: node is full."}`))
		default:
			http.NotFound(w, r)
		}
	}))
	defer ts.Close()

	p := NewPanel(ts.URL+"/", "node-token", "test")
	res, err := p.Servers(context.Background(), PollReport{Held: 3, APIPort: 8091, Scheme: "http"})
	if err != nil {
		t.Fatal(err)
	}
	if gotAuth != "Bearer node-token" {
		t.Errorf("auth = %q", gotAuth)
	}
	for _, want := range []string{"held=3", "api_port=8091", "scheme=http", "version=test"} {
		if !strings.Contains(gotQuery, want) {
			t.Errorf("query %q lacks %s", gotQuery, want)
		}
	}
	if res.ReleaseKey != "rk" || len(res.Servers) != 1 || res.Servers[0].addr() != "10.0.0.2:25565" {
		t.Fatalf("res = %+v", res)
	}

	ok, msg, err := p.Wake(context.Background(), "u1", "Alex")
	if err != nil || ok || msg != "Box guard: node is full." {
		t.Fatalf("wake = %v %q %v", ok, msg, err)
	}
	if gotWake["uuid"] != "u1" || gotWake["player"] != "Alex" {
		t.Fatalf("wake body = %v", gotWake)
	}
}

func TestPanelClientErrors(t *testing.T) {
	ts := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusForbidden)
	}))
	defer ts.Close()
	if _, err := NewPanel(ts.URL, "x", "t").Servers(context.Background(), PollReport{}); !errors.Is(err, errUnauthorized) {
		t.Fatalf("403: got %v, want errUnauthorized", err)
	}
}

func TestLoadConfig(t *testing.T) {
	dir := t.TempDir()
	write := func(s string) string {
		path := dir + "/c" + strconv.Itoa(len(s)) + ".json"
		if err := writeFile(path, s); err != nil {
			t.Fatal(err)
		}
		return path
	}
	c, err := loadConfig(write(`{"panel_url":"https://panel.example.com/","token":"t"}`))
	if err != nil {
		t.Fatal(err)
	}
	if c.PanelURL != "https://panel.example.com" || c.APIPort != 8091 || c.PollSeconds != 12 || c.APIHost != "0.0.0.0" || c.scheme() != "http" {
		t.Fatalf("defaults: %+v", c)
	}
	for _, bad := range []string{
		`{"panel_url":"panel.example.com","token":"t"}`,
		`{"panel_url":"https://p","token":""}`,
		`{"panel_url":"https://p","token":"t","tls_cert":"/x"}`,
		`{not json`,
	} {
		if _, err := loadConfig(write(bad)); err == nil {
			t.Errorf("accepted %s", bad)
		}
	}
}

func writeFile(path, s string) error {
	return os.WriteFile(path, []byte(s), 0o600)
}
