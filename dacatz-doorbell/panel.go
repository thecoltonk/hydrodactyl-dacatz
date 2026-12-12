package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"
)

const maxPanelBody = 1 << 20

// errUnauthorized: the panel no longer knows our token (reset or removed).
var errUnauthorized = errors.New("the panel rejected this node's token")

// Panel talks to the panel's node API for the doorbell.
type Panel struct {
	base    string
	token   string
	version string
	client  *http.Client
}

// PollReport is what the daemon tells the panel on every poll.
type PollReport struct {
	Held    int
	APIPort int
	Scheme  string
}

// PollResult is the panel's answer to a poll.
type PollResult struct {
	Servers    []SleepingServer `json:"servers"`
	ReleaseKey string           `json:"release_key"`
}

func NewPanel(base, token, version string) *Panel {
	return &Panel{
		base:    strings.TrimRight(base, "/"),
		token:   token,
		version: version,
		client:  &http.Client{Timeout: 10 * time.Second},
	}
}

func (p *Panel) endpoint(path string) string {
	return p.base + "/api/remote/dacatz/doorbell/" + path
}

func (p *Panel) do(req *http.Request, out any) error {
	req.Header.Set("Authorization", "Bearer "+p.token)
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "dacatz-doorbell/"+p.version)
	res, err := p.client.Do(req)
	if err != nil {
		return err
	}
	defer res.Body.Close()
	body, err := io.ReadAll(io.LimitReader(res.Body, maxPanelBody))
	if err != nil {
		return err
	}
	if res.StatusCode == http.StatusUnauthorized || res.StatusCode == http.StatusForbidden {
		return errUnauthorized
	}
	if res.StatusCode < 200 || res.StatusCode > 299 {
		return fmt.Errorf("panel answered %s", res.Status)
	}
	if err := json.Unmarshal(body, out); err != nil {
		return fmt.Errorf("bad panel response: %w", err)
	}
	return nil
}

// Servers fetches this node's sleeping servers.
func (p *Panel) Servers(ctx context.Context, r PollReport) (*PollResult, error) {
	q := url.Values{}
	q.Set("held", strconv.Itoa(r.Held))
	q.Set("api_port", strconv.Itoa(r.APIPort))
	q.Set("scheme", r.Scheme)
	q.Set("version", p.version)
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, p.endpoint("servers")+"?"+q.Encode(), nil)
	if err != nil {
		return nil, err
	}
	var out PollResult
	if err := p.do(req, &out); err != nil {
		return nil, err
	}
	return &out, nil
}

// Wake asks the panel to start a server because a player joined.
func (p *Panel) Wake(ctx context.Context, uuid, player string) (bool, string, error) {
	payload, _ := json.Marshal(map[string]string{"uuid": uuid, "player": player})
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, p.endpoint("wake"), bytes.NewReader(payload))
	if err != nil {
		return false, "", err
	}
	req.Header.Set("Content-Type", "application/json")
	var out struct {
		OK      bool   `json:"ok"`
		Message string `json:"message"`
	}
	if err := p.do(req, &out); err != nil {
		return false, "", err
	}
	if !out.OK && out.Message == "" {
		return false, "", errors.New("panel refused without a reason")
	}
	return out.OK, out.Message, nil
}
