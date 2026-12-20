// Mcaster1 StackSmith Kubernetes Agent
//
// Lightweight REST agent for Kubernetes nodes. Provides a JSON API for
// node-level operations: drain, cordon, upgrade, cert rotation, log
// retrieval, and pod/metrics inspection. Runs on every K8s node.
//
// Build: make linux
// Run:   ./stacksmith-k8s-agent -port 9591 -cert /path/to/cert.crt -key /path/to/cert.key

package main

import (
	"context"
	"crypto/tls"
	"flag"
	"fmt"
	"log"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"
)

const (
	defaultPort     = 9591
	shutdownTimeout = 10 * time.Second
	cmdTimeout      = 30 * time.Second
)

func main() {
	// --- Flag parsing ---
	port := flag.Int("port", defaultPort, "HTTPS listen port")
	tokenFile := flag.String("token-file", "/opt/stacksmith/k8s-agent-token", "Path to agent token file")

	defaultCert := "/etc/ssl/mcaster1.local/star.mcaster1.local.crt"
	defaultKey := "/etc/ssl/mcaster1.local/star.mcaster1.local.key"
	certFile := flag.String("cert", defaultCert, "Path to TLS certificate")
	keyFile := flag.String("key", defaultKey, "Path to TLS private key")
	insecure := flag.Bool("insecure", false, "Run in HTTP mode (no TLS) — for nodes without certs")

	flag.Parse()

	// --- Load auth token ---
	token, err := loadToken(*tokenFile)
	if err != nil {
		log.Fatalf("FATAL: cannot read agent token from %s: %v", *tokenFile, err)
	}
	if len(token) < 16 {
		log.Fatalf("FATAL: agent token is too short (%d chars) — minimum 16 characters required", len(token))
	}
	log.Printf("Loaded agent token from %s (%d chars)", *tokenFile, len(token))

	// --- Detect node info ---
	hostname, _ := os.Hostname()
	k8sVersion := getKubeletVersion()
	log.Printf("K8s Agent | Host: %s | K8s: %s", hostname, k8sVersion)

	// --- Verify TLS certs exist (skip in insecure mode) ---
	if !*insecure {
		if _, err := os.Stat(*certFile); err != nil {
			log.Fatalf("FATAL: TLS certificate not found: %s", *certFile)
		}
		if _, err := os.Stat(*keyFile); err != nil {
			log.Fatalf("FATAL: TLS private key not found: %s", *keyFile)
		}
	}

	// --- Build routes ---
	startTime := time.Now()
	mux := http.NewServeMux()

	// Health (unauthenticated — for probes).
	mux.HandleFunc("GET /health", handleHealth(startTime))

	// Node info + pod listing.
	mux.HandleFunc("GET /node", handleNodeInfo())
	mux.HandleFunc("GET /pods", handleNodePods())

	// Node lifecycle operations.
	mux.HandleFunc("POST /drain", handleDrain())
	mux.HandleFunc("POST /cordon", handleCordon(true))
	mux.HandleFunc("POST /uncordon", handleCordon(false))
	mux.HandleFunc("POST /upgrade", handleUpgrade())
	mux.HandleFunc("POST /restart-kubelet", handleRestartKubelet())

	// Certificate management.
	mux.HandleFunc("GET /certs", handleCertStatus())
	mux.HandleFunc("POST /certs/rotate", handleCertRotate())

	// Logs + exec.
	mux.HandleFunc("GET /logs", handleLogs())
	mux.HandleFunc("POST /exec", handleExec())

	// Metrics + full status.
	mux.HandleFunc("GET /metrics", handleMetrics())
	mux.HandleFunc("GET /status", handleFullStatus(startTime))

	// Catch-all 404.
	mux.HandleFunc("/", handleNotFound())

	// --- TLS config ---
	tlsCfg := &tls.Config{
		MinVersion: tls.VersionTLS12,
		CipherSuites: []uint16{
			tls.TLS_ECDHE_ECDSA_WITH_AES_256_GCM_SHA384,
			tls.TLS_ECDHE_RSA_WITH_AES_256_GCM_SHA384,
			tls.TLS_ECDHE_ECDSA_WITH_AES_128_GCM_SHA256,
			tls.TLS_ECDHE_RSA_WITH_AES_128_GCM_SHA256,
			tls.TLS_ECDHE_ECDSA_WITH_CHACHA20_POLY1305_SHA256,
			tls.TLS_ECDHE_RSA_WITH_CHACHA20_POLY1305_SHA256,
		},
	}

	// --- Server ---
	addr := fmt.Sprintf(":%d", *port)
	var tlsPtr *tls.Config
	if !*insecure {
		tlsPtr = tlsCfg
	}
	server := &http.Server{
		Addr:         addr,
		Handler:      authMiddleware(token, mux),
		TLSConfig:    tlsPtr,
		ReadTimeout:  30 * time.Second,
		WriteTimeout: 120 * time.Second, // longer for drain/upgrade operations
		IdleTimeout:  120 * time.Second,
	}

	// --- Graceful shutdown ---
	done := make(chan os.Signal, 1)
	signal.Notify(done, syscall.SIGINT, syscall.SIGTERM)

	errCh := make(chan error, 1)
	go func() {
		if *insecure {
			log.Printf("StackSmith K8s Agent listening on http://0.0.0.0%s (INSECURE MODE)", addr)
			errCh <- server.ListenAndServe()
		} else {
			log.Printf("StackSmith K8s Agent listening on https://0.0.0.0%s", addr)
			errCh <- server.ListenAndServeTLS(*certFile, *keyFile)
		}
	}()

	select {
	case err := <-errCh:
		if err != nil && err != http.ErrServerClosed {
			log.Fatalf("FATAL: server error: %v", err)
		}
	case <-done:
	}
	log.Println("Shutting down...")

	ctx, cancel := context.WithTimeout(context.Background(), shutdownTimeout)
	defer cancel()

	if err := server.Shutdown(ctx); err != nil {
		log.Fatalf("FATAL: shutdown error: %v", err)
	}
	log.Println("K8s Agent stopped cleanly")
}

// getKubeletVersion returns the kubelet version string or "unknown".
func getKubeletVersion() string {
	out, err := runCommand("kubelet", "--version")
	if err != nil {
		return "unknown"
	}
	return trimOutput(out)
}
