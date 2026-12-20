// Mcaster1 StackSmith Agent
//
// Lightweight REST agent for hypervisor hosts (KVM Linux / Hyper-V Windows).
// Provides a JSON API for VM lifecycle management, host resource monitoring,
// and filesystem browsing — replacing SSH-based command execution.
//
// Build: make linux  (or)  make windows
// Run:   ./stacksmith-agent -port 9590 -cert /path/to/cert.crt -key /path/to/cert.key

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
	"runtime"
	"syscall"
	"time"
)

const (
	defaultPort     = 9590
	shutdownTimeout = 10 * time.Second
	cmdTimeout      = 30 * time.Second
)

// contextWithTimeout creates a context with the given timeout.
// This is in main.go to avoid circular references.
func contextWithTimeout(d time.Duration) (context.Context, context.CancelFunc) {
	return context.WithTimeout(context.Background(), d)
}

func main() {
	// --- Service commands (Windows) ---
	// Handle install/uninstall/start/stop before flag parsing
	if len(os.Args) > 1 {
		switch os.Args[1] {
		case "install":
			if err := installService(); err != nil {
				log.Fatalf("Failed to install service: %v", err)
			}
			return
		case "uninstall":
			if err := uninstallService(); err != nil {
				log.Fatalf("Failed to uninstall service: %v", err)
			}
			return
		case "start":
			if err := startService(); err != nil {
				log.Fatalf("Failed to start service: %v", err)
			}
			return
		case "stop":
			if err := stopService(); err != nil {
				log.Fatalf("Failed to stop service: %v", err)
			}
			return
		}
	}

	// --- Flag parsing ---
	port := flag.Int("port", defaultPort, "HTTPS listen port")
	tokenFile := flag.String("token-file", tokenFilePath(), "Path to agent token file")

	// Default cert paths for Linux; override via flags for other locations.
	defaultCert := "/etc/ssl/mcaster1.local/star.mcaster1.local.crt"
	defaultKey := "/etc/ssl/mcaster1.local/star.mcaster1.local.key"
	if runtime.GOOS == "windows" {
		defaultCert = `C:\stacksmith\cert.crt`
		defaultKey = `C:\stacksmith\cert.key`
	}
	certFile := flag.String("cert", defaultCert, "Path to TLS certificate")
	keyFile := flag.String("key", defaultKey, "Path to TLS private key")
	insecure := flag.Bool("insecure", false, "Run in HTTP mode (no TLS) — for hosts without certs")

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

	// --- Detect platform ---
	platform := detectPlatform()
	hostname, _ := os.Hostname()
	log.Printf("Platform: %s | Host: %s | OS: %s/%s", platform, hostname, runtime.GOOS, runtime.GOARCH)

	if platform == PlatformNone {
		log.Printf("WARNING: no hypervisor detected — VM endpoints will return 503")
	}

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
	mux.HandleFunc("GET /health", handleHealth(platform, startTime))

	// VM endpoints.
	mux.HandleFunc("GET /vms", handleListVMs(platform))
	mux.HandleFunc("GET /vm/{name}", handleVMDetail(platform))
	mux.HandleFunc("POST /vm/{name}/start", handleVMAction(platform, "start"))
	mux.HandleFunc("POST /vm/{name}/stop", handleVMAction(platform, "stop"))
	mux.HandleFunc("POST /vm/{name}/reboot", handleVMAction(platform, "reboot"))
	mux.HandleFunc("POST /vm/{name}/suspend", handleVMAction(platform, "suspend"))
	mux.HandleFunc("POST /vm/{name}/resume", handleVMAction(platform, "resume"))
	mux.HandleFunc("POST /vm/{name}/destroy", handleVMAction(platform, "destroy"))
	mux.HandleFunc("POST /vm/{name}/snapshot", handleCreateSnapshot(platform))
	mux.HandleFunc("GET /vm/{name}/snapshots", handleListSnapshots(platform))

	// Host endpoints.
	mux.HandleFunc("GET /host/resources", handleHostResources(platform))
	mux.HandleFunc("GET /host/disks", handleHostDisks(platform))

	// System profiling.
	mux.HandleFunc("GET /profile", handleProfile(platform))

	// Remote execution + task polling.
	mux.HandleFunc("POST /exec", handleExec())
	mux.HandleFunc("GET /tasks", handleTasks(platform))

	// Deep VM probe — full specs, disk images, NICs, snapshots.
	mux.HandleFunc("GET /vms/deep", handleVMDeepProbeAll(platform))
	mux.HandleFunc("GET /vm/{name}/deep", handleVMDeepProbe(platform))

	// Storage / Volume management.
	mux.HandleFunc("GET /storage/disks", handleStorageDisks(platform))
	mux.HandleFunc("POST /storage/create", handleCreateVolume(platform))

	// Filesystem browser.
	mux.HandleFunc("GET /fs/browse", handleFSBrowse())

	// Mail server management.
	registerMailRoutes(mux)
	registerMailExtraRoutes(mux)
	registerMailFetchRoutes(mux)

	// Adaptive system probes (Ollama).
	registerSystemRoutes(mux)

	// Samurai threat-AI integration endpoints.
	registerSamuraiRoutes(mux)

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
		WriteTimeout: 60 * time.Second,
		IdleTimeout:  120 * time.Second,
	}

	// Start push loop — reports VM inventory to StackSmith every 30s
	StartPushLoop(platform, token)

	// Server start function — called directly or by Windows Service
	serverStart := func() {
		if *insecure {
			log.Printf("StackSmith Agent listening on http://0.0.0.0%s (INSECURE MODE)", addr)
			if err := server.ListenAndServe(); err != nil && err != http.ErrServerClosed {
				log.Fatalf("FATAL: server error: %v", err)
			}
		} else {
			log.Printf("StackSmith Agent listening on https://0.0.0.0%s", addr)
			if err := server.ListenAndServeTLS(*certFile, *keyFile); err != nil && err != http.ErrServerClosed {
				log.Fatalf("FATAL: server error: %v", err)
			}
		}
	}

	// If running as a Windows Service, delegate to the service handler
	if isWindowsService() {
		log.Println("Running as Windows Service")
		if err := runAsService(serverStart); err != nil {
			log.Fatalf("FATAL: Windows Service error: %v", err)
		}
		return
	}

	// Interactive mode — run with graceful shutdown
	done := make(chan os.Signal, 1)
	signal.Notify(done, syscall.SIGINT, syscall.SIGTERM)

	go serverStart()

	<-done
	log.Println("Shutting down...")

	ctx, cancel := context.WithTimeout(context.Background(), shutdownTimeout)
	defer cancel()

	if err := server.Shutdown(ctx); err != nil {
		log.Fatalf("FATAL: shutdown error: %v", err)
	}
	log.Println("Agent stopped cleanly")
}
