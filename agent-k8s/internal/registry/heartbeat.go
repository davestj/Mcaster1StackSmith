// Package registry handles agent registration + heartbeat with StackSmith.
package registry

import (
	"bytes"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"fmt"
	"log"
	"net/http"
	"os"
	"time"

	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/config"
	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/k8s"
	"github.com/davestj/mcaster1-stacksmith/agent-k8s/internal/prom"
)

type Registration struct {
	AgentID   string `json:"agent_id"`
	Token     string `json:"token"` // long-lived token returned by StackSmith on first register
	Endpoint  string `json:"endpoint"`
}

type registerReq struct {
	ClusterID         int    `json:"cluster_id"`
	AgentID           string `json:"agent_id"`
	NodeName          string `json:"node_name"`
	Version           string `json:"version"`
	Endpoint          string `json:"endpoint"`           // how StackSmith reaches this agent for pull
	PrometheusPresent bool   `json:"prometheus_present"`
	PrometheusURL     string `json:"prometheus_url,omitempty"`
}

type heartbeatReq struct {
	ClusterID   int    `json:"cluster_id"`
	AgentID     string `json:"agent_id"`
	Version     string `json:"version"`
	NodesTotal  int    `json:"nodes_total"`
	NodesReady  int    `json:"nodes_ready"`
	UptimeSecs  int    `json:"uptime_secs"`
}

func Register(ctx context.Context, cfg *config.Config, kc *k8s.Client, version string, pp *prom.Presence) (*Registration, error) {
	endpoint := fmt.Sprintf("https://%s:%d", cfg.NodeName, cfg.API.Port)
	body, _ := json.Marshal(registerReq{
		ClusterID:         cfg.ClusterID,
		AgentID:           hostnamePlus(cfg),
		NodeName:          cfg.NodeName,
		Version:           version,
		Endpoint:          endpoint,
		PrometheusPresent: pp != nil && pp.Found,
		PrometheusURL:     promURL(pp),
	})

	cli := stacksmithClient(cfg)
	req, _ := http.NewRequestWithContext(ctx, "POST",
		cfg.StackSmith.BaseURL+"/api/k8s-agent/v1/?api=agent_register",
		bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Authorization", "Bearer "+cfg.StackSmith.BootstrapToken)

	resp, err := cli.Do(req)
	if err != nil {
		return nil, fmt.Errorf("register: %w", err)
	}
	defer resp.Body.Close()
	if resp.StatusCode != 200 {
		return nil, fmt.Errorf("register: HTTP %d", resp.StatusCode)
	}

	var r Registration
	if err := json.NewDecoder(resp.Body).Decode(&r); err != nil {
		return nil, fmt.Errorf("register decode: %w", err)
	}
	log.Printf("registered with StackSmith: agent_id=%s", r.AgentID)
	return &r, nil
}

func HeartbeatLoop(ctx context.Context, cfg *config.Config, kc *k8s.Client, reg *Registration, every time.Duration) {
	t := time.NewTicker(every)
	defer t.Stop()
	start := time.Now()
	cli := stacksmithClient(cfg)

	for {
		select {
		case <-ctx.Done():
			return
		case <-t.C:
			total, ready, err := kc.NodeReadySummary(ctx)
			if err != nil {
				log.Printf("hb: node summary: %v", err)
				continue
			}
			body, _ := json.Marshal(heartbeatReq{
				ClusterID:  cfg.ClusterID,
				AgentID:    hostnamePlus(cfg),
				Version:    "0.0.1-dev",
				NodesTotal: total,
				NodesReady: ready,
				UptimeSecs: int(time.Since(start).Seconds()),
			})
			req, _ := http.NewRequestWithContext(ctx, "POST",
				cfg.StackSmith.BaseURL+"/api/k8s-agent/v1/?api=agent_heartbeat",
				bytes.NewReader(body))
			req.Header.Set("Content-Type", "application/json")
			tok := cfg.StackSmith.BootstrapToken
			if reg != nil && reg.Token != "" {
				tok = reg.Token
			}
			req.Header.Set("Authorization", "Bearer "+tok)
			resp, err := cli.Do(req)
			if err != nil {
				log.Printf("hb: %v", err)
				continue
			}
			resp.Body.Close()
		}
	}
}

func stacksmithClient(cfg *config.Config) *http.Client {
	tlsCfg := &tls.Config{}
	if cfg.StackSmith.CABundle != "" {
		if pem, err := os.ReadFile(cfg.StackSmith.CABundle); err == nil {
			pool := x509.NewCertPool()
			pool.AppendCertsFromPEM(pem)
			tlsCfg.RootCAs = pool
		} else {
			// Lab fallback: no CA pinned → trust the chain. C-3 will pin per-cluster.
			tlsCfg.InsecureSkipVerify = true
		}
	} else {
		tlsCfg.InsecureSkipVerify = true
	}
	return &http.Client{
		Timeout:   10 * time.Second,
		Transport: &http.Transport{TLSClientConfig: tlsCfg},
	}
}

func hostnamePlus(cfg *config.Config) string {
	return fmt.Sprintf("%s-%d", cfg.NodeName, cfg.ClusterID)
}

func promURL(pp *prom.Presence) string {
	if pp == nil || !pp.Found {
		return ""
	}
	return pp.URL
}
