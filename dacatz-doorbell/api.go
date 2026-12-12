package main

import (
	"crypto/subtle"
	"encoding/json"
	"io"
	"net/http"
	"strings"
	"sync"
)

const maxAPIBody = 4096

// API is the local HTTP API the panel calls before it starts a server.
type API struct {
	bell *Doorbell

	mu  sync.RWMutex
	key string
}

func NewAPI(bell *Doorbell) *API {
	return &API{bell: bell}
}

// SetKey stores the key the panel signs release calls with. It arrives with
// every poll, so a key reset on the panel reaches the daemon within one poll.
func (a *API) SetKey(key string) {
	a.mu.Lock()
	a.key = key
	a.mu.Unlock()
}

func (a *API) authorized(r *http.Request) (ok, ready bool) {
	a.mu.RLock()
	key := a.key
	a.mu.RUnlock()
	if key == "" {
		return false, false
	}
	got, found := strings.CutPrefix(r.Header.Get("Authorization"), "Bearer ")
	if !found {
		return false, true
	}
	return subtle.ConstantTimeCompare([]byte(got), []byte(key)) == 1, true
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}

func (a *API) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("/health", func(w http.ResponseWriter, r *http.Request) {
		writeJSON(w, http.StatusOK, map[string]any{"ok": true, "held": a.bell.Held(), "version": version})
	})
	mux.HandleFunc("/release", a.release)
	return mux
}

func (a *API) release(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]string{"error": "POST only"})
		return
	}
	ok, ready := a.authorized(r)
	if !ready {
		writeJSON(w, http.StatusServiceUnavailable, map[string]string{"error": "not synced with the panel yet"})
		return
	}
	if !ok {
		writeJSON(w, http.StatusUnauthorized, map[string]string{"error": "unauthorized"})
		return
	}
	var body struct {
		UUID string `json:"uuid"`
	}
	if err := json.NewDecoder(io.LimitReader(r.Body, maxAPIBody)).Decode(&body); err != nil || body.UUID == "" {
		writeJSON(w, http.StatusBadRequest, map[string]string{"error": "uuid required"})
		return
	}
	// Synchronous: the listener is closed (port free) before we answer.
	held := a.bell.Release(body.UUID)
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "released": held})
}
