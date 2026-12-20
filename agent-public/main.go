// Mcaster1 StackSmith Public Cloud Agent
//
// REST agent for public cloud / VPS hosts (OVH, Hetzner, etc.).
// Provides a JSON API for nginx, services, firewall, SSL, database,
// hosting, and user management — plus VM lifecycle and filesystem browsing.
//
// Build: make linux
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
	// --- Flag parsing ---
	port := flag.Int("port", defaultPort, "HTTPS listen port")
	tokenFile := flag.String("token-file", tokenFilePath(), "Path to agent token file")

	// Default cert paths for public cloud (Let's Encrypt / mcaster1.com).
	defaultCert := "/etc/ssl/mcaster1.com/mcaster1.com-fullchain.crt"
	defaultKey := "/etc/ssl/mcaster1.com/mcaster1.key"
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

	// DNS management.
	registerDNSRoutes(mux)
	registerDNSFileRoutes(mux)
	registerDNSNamedOptionsRoutes(mux)
	registerDNSForwardingRoutes(mux)

	// TLS / DANE probe — feeds bind-zone-editor's TLSA auto-pin button.
	registerSSLProbeRoute(mux)

	// Adaptive system probes (Ollama).
	registerSystemRoutes(mux)

	// Samurai threat-AI integration endpoints.
	registerSamuraiRoutes(mux)

	// Settings + per-domain DKIM (legacy public-only — kept for backward compat).
	mux.HandleFunc("GET /mail/settings", handleMailSettings())
	mux.HandleFunc("POST /mail/settings", handleMailUpdateSettings())
	mux.HandleFunc("GET /mail/dkim/{domain}", handleMailDKIMGet())
	mux.HandleFunc("POST /mail/dkim/{domain}", handleMailDKIMRegenerate())

	// Nginx management.
	mux.HandleFunc("GET /nginx/sites", handleNginxSites())
	mux.HandleFunc("GET /nginx/status", handleNginxStatus())
	mux.HandleFunc("POST /nginx/reload", handleNginxReload())

	// Nginx site management.
	mux.HandleFunc("POST /nginx/site/create", handleNginxSiteCreate())
	mux.HandleFunc("POST /nginx/site/delete", handleNginxSiteDelete())
	mux.HandleFunc("POST /nginx/site/enable", handleNginxSiteToggle(true))
	mux.HandleFunc("POST /nginx/site/disable", handleNginxSiteToggle(false))
	mux.HandleFunc("GET /nginx/site/{name}", handleNginxSiteConfig())
	mux.HandleFunc("POST /nginx/site/{name}", handleNginxSiteConfig())
	mux.HandleFunc("GET /nginx/logs/{site}", handleNginxLogs())
	mux.HandleFunc("POST /nginx/certbot", handleNginxCertbot())

	// Service management.
	mux.HandleFunc("GET /services", handleListServices())
	mux.HandleFunc("POST /service/{name}/action", handleServiceAction())

	// Firewall.
	mux.HandleFunc("GET /firewall/status", handleFirewallStatus())
	mux.HandleFunc("POST /firewall/reload", handleFirewallReload())

	// SSL certificates.
	mux.HandleFunc("GET /ssl/certs", handleSSLCerts())
	mux.HandleFunc("POST /ssl/renew", handleSSLRenew())

	// Database.
	mux.HandleFunc("GET /db/status", handleDBStatus())
	mux.HandleFunc("GET /db/databases", handleDBDatabases())
	mux.HandleFunc("POST /db/query", handleDBQuery())

	// Database management (additional).
	mux.HandleFunc("POST /db/execute", handleDBExecute())
	mux.HandleFunc("POST /db/create-database", handleDBCreateDatabase())
	mux.HandleFunc("POST /db/drop-database", handleDBDropDatabase())
	mux.HandleFunc("GET /db/tables", handleDBTables())
	mux.HandleFunc("GET /db/columns", handleDBColumns())
	mux.HandleFunc("GET /db/users", handleDBUsers())
	mux.HandleFunc("POST /db/create-user", handleDBCreateUser())
	mux.HandleFunc("POST /db/drop-user", handleDBDropUser())
	mux.HandleFunc("GET /db/replication", handleDBReplication())
	mux.HandleFunc("POST /db/replication/action", handleDBReplicationAction())
	mux.HandleFunc("POST /db/backup", handleDBBackup())
	mux.HandleFunc("GET /db/processlist", handleDBProcesslist())

	// Apps (BackDraft, DBOPSMan).
	mux.HandleFunc("GET /apps/status", handleAppsStatus())
	mux.HandleFunc("POST /apps/restart", handleAppRestart())

	// Hosting.
	mux.HandleFunc("GET /hosting/sites", handleHostingSites())

	// Users.
	mux.HandleFunc("GET /users", handleUsers())

	// Podman / Docker container management.
	mux.HandleFunc("GET /containers", handleContainerList())
	mux.HandleFunc("GET /container/{name}", handleContainerInspect())
	mux.HandleFunc("POST /container/{name}/start", handleContainerAction("start"))
	mux.HandleFunc("POST /container/{name}/stop", handleContainerAction("stop"))
	mux.HandleFunc("POST /container/{name}/restart", handleContainerAction("restart"))
	mux.HandleFunc("POST /container/{name}/remove", handleContainerAction("rm"))
	mux.HandleFunc("GET /container/{name}/logs", handleContainerLogs())
	mux.HandleFunc("GET /images", handleImageList())
	mux.HandleFunc("POST /images/pull", handleImagePull())
	mux.HandleFunc("POST /images/remove", handleImageRemove())
	mux.HandleFunc("POST /container/run", handleContainerRun())

	// Container networks, volumes, stats.
	mux.HandleFunc("GET /networks", handleNetworkList())
	mux.HandleFunc("POST /networks/create", handleNetworkCreate())
	mux.HandleFunc("POST /networks/remove", handleNetworkRemove())
	mux.HandleFunc("GET /volumes", handleVolumeList())
	mux.HandleFunc("POST /volumes/create", handleVolumeCreate())
	mux.HandleFunc("POST /volumes/remove", handleVolumeRemove())
	mux.HandleFunc("GET /container/{name}/stats", handleContainerStats())
	mux.HandleFunc("POST /images/tag", handleImageTag())
	mux.HandleFunc("POST /images/search", handleImageSearch())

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

	// --- Graceful shutdown ---
	done := make(chan os.Signal, 1)
	signal.Notify(done, syscall.SIGINT, syscall.SIGTERM)

	errCh := make(chan error, 1)
	go func() {
		if *insecure {
			log.Printf("StackSmith Public Cloud Agent listening on http://0.0.0.0%s (INSECURE MODE)", addr)
			errCh <- server.ListenAndServe()
		} else {
			log.Printf("StackSmith Public Cloud Agent listening on https://0.0.0.0%s", addr)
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
	log.Println("Agent stopped cleanly")
}
