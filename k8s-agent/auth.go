package main

import (
	"crypto/subtle"
	"log"
	"net/http"
	"os"
	"strings"
)

// loadToken reads the shared secret from the token file on disk.
// Returns the trimmed token string or an error.
func loadToken(path string) (string, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return "", err
	}
	return strings.TrimSpace(string(data)), nil
}

// authMiddleware enforces X-Agent-Token header authentication on every request.
// The /health endpoint is exempt to allow basic connectivity checks from load
// balancers and monitoring systems that cannot inject custom headers.
func authMiddleware(token string, next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		// Allow unauthenticated health checks for monitoring/probes.
		if r.URL.Path == "/health" {
			next.ServeHTTP(w, r)
			return
		}

		provided := r.Header.Get("X-Agent-Token")
		if provided == "" {
			writeError(w, http.StatusUnauthorized, "missing X-Agent-Token header")
			return
		}

		if subtle.ConstantTimeCompare([]byte(token), []byte(provided)) != 1 {
			log.Printf("auth: rejected request from %s to %s", r.RemoteAddr, r.URL.Path)
			writeError(w, http.StatusForbidden, "invalid token")
			return
		}

		next.ServeHTTP(w, r)
	})
}
