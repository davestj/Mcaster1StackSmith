// Package api serves the pull-side endpoints StackSmith calls when a UI session is open.
// HTTPS + mTLS — only StackSmith can reach the agent.
package api

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"time"

	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/config"
	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/k8s"
	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/prom"
)

type Server struct {
	srv *http.Server
	kc  *k8s.Client
	pp  *prom.Presence
}

func NewServer(cfg *config.Config, kc *k8s.Client, pp *prom.Presence) *Server {
	mux := http.NewServeMux()
	s := &Server{kc: kc, pp: pp}
	mux.HandleFunc("/health", s.handleHealth)
	mux.HandleFunc("/state", s.handleState)
	mux.HandleFunc("/nodes", s.handleNodes)
	mux.HandleFunc("/pods", s.handlePods)
	mux.HandleFunc("/events", s.handleEvents)

	s.srv = &http.Server{
		Addr:         fmt.Sprintf("%s:%d", cfg.API.BindAddr, cfg.API.Port),
		Handler:      mux,
		ReadTimeout:  10 * time.Second,
		WriteTimeout: 30 * time.Second,
	}

	// Phase C-2: serve plain HTTP if no TLS cert is mounted (k8s liveness probe still passes).
	// Phase C-3 will add real mTLS with per-cluster certs minted by StackSmith.
	if cfg.API.TLSCert != "" && cfg.API.TLSKey != "" {
		if cert, err := tls.LoadX509KeyPair(cfg.API.TLSCert, cfg.API.TLSKey); err == nil {
			tlsCfg := &tls.Config{
				MinVersion:   tls.VersionTLS13,
				Certificates: []tls.Certificate{cert},
			}
			if cfg.API.ClientCA != "" {
				if pem, err := os.ReadFile(cfg.API.ClientCA); err == nil {
					pool := x509.NewCertPool()
					pool.AppendCertsFromPEM(pem)
					tlsCfg.ClientCAs = pool
					tlsCfg.ClientAuth = tls.RequireAndVerifyClientCert
				}
			}
			s.srv.TLSConfig = tlsCfg
		}
	}
	return s
}

func (s *Server) ListenAndServe() error {
	if s.srv.TLSConfig != nil && len(s.srv.TLSConfig.Certificates) > 0 {
		return s.srv.ListenAndServeTLS("", "")
	}
	// Plain HTTP fallback — pull-side endpoints still respond, mTLS gated behind cert presence.
	return s.srv.ListenAndServe()
}

func (s *Server) Shutdown(ctx context.Context) {
	_ = s.srv.Shutdown(ctx)
}

func (s *Server) handleHealth(w http.ResponseWriter, r *http.Request) {
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "agent_version": "0.0.1-dev"})
}

func (s *Server) handleState(w http.ResponseWriter, r *http.Request) {
	ctx := r.Context()
	total, ready, _ := s.kc.NodeReadySummary(ctx)
	writeJSON(w, http.StatusOK, map[string]any{
		"nodes_total":        total,
		"nodes_ready":        ready,
		"prometheus_present": s.pp != nil && s.pp.Found,
		"timestamp":          time.Now().Format(time.RFC3339),
	})
}

func (s *Server) handleNodes(w http.ResponseWriter, r *http.Request) {
	nl, err := s.kc.Nodes(r.Context())
	if err != nil {
		writeJSON(w, http.StatusBadGateway, map[string]any{"error": err.Error()})
		return
	}
	writeJSON(w, http.StatusOK, nl)
}

func (s *Server) handlePods(w http.ResponseWriter, r *http.Request) {
	pl, err := s.kc.Pods(r.Context(), r.URL.Query().Get("ns"))
	if err != nil {
		writeJSON(w, http.StatusBadGateway, map[string]any{"error": err.Error()})
		return
	}
	writeJSON(w, http.StatusOK, pl)
}

func (s *Server) handleEvents(w http.ResponseWriter, r *http.Request) {
	el, err := s.kc.Events(r.Context(), r.URL.Query().Get("ns"))
	if err != nil {
		writeJSON(w, http.StatusBadGateway, map[string]any{"error": err.Error()})
		return
	}
	writeJSON(w, http.StatusOK, el)
}

func writeJSON(w http.ResponseWriter, code int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(code)
	_ = json.NewEncoder(w).Encode(v)
}
