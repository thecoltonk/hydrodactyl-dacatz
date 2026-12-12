// Command dacatz-doorbell holds the ports of sleeping Minecraft servers on a
// node. It answers server-list pings with a "sleeping" MOTD and, when a player
// tries to join, frees the port and asks the panel to start the server.
package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"strconv"
	"strings"
	"syscall"
	"time"
)

var version = "dev"

// Config lives in /etc/dacatz-doorbell/config.json by default.
type Config struct {
	PanelURL    string `json:"panel_url"`
	Token       string `json:"token"`
	APIHost     string `json:"api_host"`
	APIPort     int    `json:"api_port"`
	PollSeconds int    `json:"poll_seconds"`
	TLSCert     string `json:"tls_cert"`
	TLSKey      string `json:"tls_key"`
}

func loadConfig(path string) (*Config, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	c := &Config{}
	if err := json.Unmarshal(raw, c); err != nil {
		return nil, fmt.Errorf("%s: %w", path, err)
	}
	if c.APIHost == "" {
		c.APIHost = "0.0.0.0"
	}
	if c.APIPort == 0 {
		c.APIPort = 8091
	}
	if c.PollSeconds == 0 {
		c.PollSeconds = 12
	}
	if c.PollSeconds < 5 {
		c.PollSeconds = 5
	}
	c.PanelURL = strings.TrimRight(c.PanelURL, "/")
	switch {
	case !strings.HasPrefix(c.PanelURL, "http://") && !strings.HasPrefix(c.PanelURL, "https://"):
		return nil, errors.New("panel_url must start with http:// or https://")
	case c.Token == "":
		return nil, errors.New("token is required")
	case c.APIPort < 1 || c.APIPort > 65535:
		return nil, errors.New("api_port must be 1-65535")
	case (c.TLSCert == "") != (c.TLSKey == ""):
		return nil, errors.New("set both tls_cert and tls_key, or neither")
	}
	return c, nil
}

func (c *Config) scheme() string {
	if c.TLSCert != "" {
		return "https"
	}
	return "http"
}

func main() {
	configPath := flag.String("config", "/etc/dacatz-doorbell/config.json", "path to config.json")
	showVersion := flag.Bool("version", false, "print the version and exit")
	flag.Parse()
	if *showVersion {
		fmt.Println(version)
		return
	}

	log := slog.New(slog.NewTextHandler(os.Stderr, nil))
	cfg, err := loadConfig(*configPath)
	if err != nil {
		log.Error("cannot load config", "error", err)
		os.Exit(1)
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	if err := run(ctx, cfg, log); err != nil {
		log.Error("stopped", "error", err)
		os.Exit(1)
	}
}

func run(ctx context.Context, cfg *Config, log *slog.Logger) error {
	panel := NewPanel(cfg.PanelURL, cfg.Token, version)
	bell := NewDoorbell(panel, log)
	defer bell.Close()
	api := NewAPI(bell)

	srv := &http.Server{
		Addr:              net.JoinHostPort(cfg.APIHost, strconv.Itoa(cfg.APIPort)),
		Handler:           api.Handler(),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       10 * time.Second,
		WriteTimeout:      10 * time.Second,
		MaxHeaderBytes:    8 << 10,
	}
	errs := make(chan error, 1)
	go func() {
		log.Info("local API listening", "addr", srv.Addr, "scheme", cfg.scheme(), "version", version)
		var err error
		if cfg.TLSCert != "" {
			err = srv.ListenAndServeTLS(cfg.TLSCert, cfg.TLSKey)
		} else {
			err = srv.ListenAndServe()
		}
		if !errors.Is(err, http.ErrServerClosed) {
			errs <- err
		}
	}()

	poll := func() {
		pctx, cancel := context.WithTimeout(ctx, 10*time.Second)
		defer cancel()
		res, err := panel.Servers(pctx, PollReport{Held: bell.Held(), APIPort: cfg.APIPort, Scheme: cfg.scheme()})
		if errors.Is(err, errUnauthorized) {
			// Token reset or node removed: the panel can no longer release our
			// ports, so stop holding any.
			log.Error("panel rejected the token; releasing all ports", "error", err)
			api.SetKey("")
			bell.Sync(nil)
			return
		}
		if err != nil {
			// Keep holding what we have: a panel blip shouldn't free ports.
			log.Warn("cannot reach the panel", "error", err)
			return
		}
		api.SetKey(res.ReleaseKey)
		bell.Sync(res.Servers)
	}

	poll()
	ticker := time.NewTicker(time.Duration(cfg.PollSeconds) * time.Second)
	defer ticker.Stop()
	for {
		select {
		case <-ctx.Done():
			shutdown, cancel := context.WithTimeout(context.Background(), 5*time.Second)
			defer cancel()
			_ = srv.Shutdown(shutdown)
			return nil
		case err := <-errs:
			return err
		case <-ticker.C:
			poll()
		}
	}
}
