package main

// Ollama integration — the agent reports whether Ollama is installed locally
// and (if running) proxies a simple /api/tags listing so the StackSmith UI
// can adapt features based on which models are available.

import (
	"encoding/json"
	"fmt"
	"net/http"
	"os/exec"
	"strings"
	"time"
)

const ollamaDefaultURL = "http://127.0.0.1:11434"

// registerSystemRoutes is called from main.go to register adaptive system probes.
func registerSystemRoutes(mux *http.ServeMux) {
	mux.HandleFunc("GET /system/ollama", handleOllamaStatus())
	mux.HandleFunc("POST /system/ollama/pull", handleOllamaPull())
}

// handleOllamaStatus returns whether Ollama is installed, running, its version,
// and the list of locally available models.
func handleOllamaStatus() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out := map[string]any{
			"installed": false,
			"running":   false,
			"host":      ollamaDefaultURL,
		}

		if _, err := exec.LookPath("ollama"); err == nil {
			out["installed"] = true
			if v, err := runCommand("ollama", "--version"); err == nil {
				out["version"] = strings.TrimSpace(v)
			}
		}

		// Probe HTTP API for liveness + model list.
		client := &http.Client{Timeout: 4 * time.Second}
		resp, err := client.Get(ollamaDefaultURL + "/api/tags")
		if err == nil && resp.StatusCode == 200 {
			defer resp.Body.Close()
			out["running"] = true
			var tags struct {
				Models []map[string]any `json:"models"`
			}
			if err := json.NewDecoder(resp.Body).Decode(&tags); err == nil {
				names := make([]string, 0, len(tags.Models))
				for _, m := range tags.Models {
					if n, ok := m["name"].(string); ok {
						names = append(names, n)
					}
				}
				out["models"] = names
			}
		} else if resp != nil {
			resp.Body.Close()
		}

		writeJSON(w, http.StatusOK, out)
	}
}

// handleOllamaPull triggers a model pull on the local Ollama daemon.
func handleOllamaPull() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req struct {
			Model string `json:"model"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON")
			return
		}
		req.Model = strings.TrimSpace(req.Model)
		if req.Model == "" {
			writeError(w, http.StatusBadRequest, "model required")
			return
		}
		if _, err := exec.LookPath("ollama"); err != nil {
			writeError(w, http.StatusServiceUnavailable, "ollama not installed")
			return
		}
		out, err := runCommand("ollama", "pull", req.Model)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("ollama pull: %s — %s", err, out))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"status": "ok", "model": req.Model, "output": strings.TrimSpace(out)})
	}
}
