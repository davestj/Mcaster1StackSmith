// Command agent — stacksmith-k8-agent.
// DaemonSet-deployed Go binary that:
//   1. binds to in-cluster ServiceAccount
//   2. registers itself with StackSmith on startup (push)
//   3. heartbeats every 30s (push)
//   4. serves an HTTPS+mTLS API on :31430 for StackSmith pull-side
//
// See Mcaster1StackSmith/docs/AGENT_K8S_PLAN.md for the full design.
package main

import (
	"context"
	"flag"
	"fmt"
	"log"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/api"
	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/config"
	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/k8s"
	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/prom"
	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/registry"
)

const Version = "0.0.2-dev"

func main() {
	cfgPath := flag.String("c", "/etc/stacksmith-k8-agent/agent.yaml", "config file path")
	showVersion := flag.Bool("version", false, "print version and exit")
	flag.Parse()

	if *showVersion {
		fmt.Println(Version)
		return
	}

	cfg, err := config.Load(*cfgPath)
	if err != nil {
		log.Fatalf("config load: %v", err)
	}

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()

	// In-cluster K8s client.
	kc, err := k8s.NewInCluster()
	if err != nil {
		log.Fatalf("k8s client: %v", err)
	}

	// Detect Prometheus once at startup; stays cached.
	pp, err := prom.Discover(ctx, kc)
	if err != nil {
		log.Printf("prom discover: %v (continuing without prom)", err)
	}

	// Register with StackSmith. Idempotent — safe to call on every startup.
	reg, err := registry.Register(ctx, cfg, kc, Version, pp)
	if err != nil {
		log.Printf("register: %v (will retry via heartbeat)", err)
	}

	// Heartbeat loop (30s) — also keeps last_seen fresh.
	go registry.HeartbeatLoop(ctx, cfg, kc, reg, 30*time.Second)

	// Pull-side HTTPS+mTLS server on :31430.
	srv := api.NewServer(cfg, kc, pp)
	go func() {
		if err := srv.ListenAndServe(); err != nil {
			log.Printf("api server: %v", err)
		}
	}()

	// Graceful shutdown.
	sig := make(chan os.Signal, 1)
	signal.Notify(sig, syscall.SIGINT, syscall.SIGTERM)
	<-sig
	log.Printf("shutdown")
	srv.Shutdown(context.Background())
	cancel()
	time.Sleep(500 * time.Millisecond)
}
