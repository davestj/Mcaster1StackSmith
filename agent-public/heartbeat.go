package main

import (
	"bytes"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"os/exec"
	"runtime"
	"strconv"
	"strings"
	"sync"
	"time"
)

// Phase 0.5 — agent → StackSmith heartbeat pusher.
// Every interval we POST {hostname, ip, load, ram%, disk%, uptime} to
// the StackSmith ingest URL. The mothership tracks last_seen and emails
// dstjohn when a host goes silent past its miss thresholds.

type heartbeatConfig struct {
	URL          string        // POST endpoint, e.g. https://stacksmith.bthlcorp.local:9580/heartbeat-in.php
	Token        string        // X-Agent-Token shared secret (same agent token)
	Hostname     string        // override; defaults to os.Hostname()
	Interval     time.Duration // default 60s
	InsecureTLS  bool          // skip TLS verification (homelab self-signed)
	AgentVersion string        // baked from main()
}

// loadHeartbeatConfig reads /opt/stacksmith/etc/heartbeat.conf if present,
// falls back to env vars, then to safe defaults. Returns (cfg, ok) — when
// ok is false, no URL was provided and the heartbeat goroutine is skipped.
func loadHeartbeatConfig(token, agentVersion string) (heartbeatConfig, bool) {
	cfg := heartbeatConfig{
		Token:        token,
		Interval:     60 * time.Second,
		AgentVersion: agentVersion,
		InsecureTLS:  true, // homelab uses BTHL CA which agents may not have in trust store
	}
	hostname, _ := os.Hostname()
	cfg.Hostname = hostname

	// File-based override (preferred for production).
	confPath := "/opt/stacksmith/etc/heartbeat.conf"
	if runtime.GOOS == "windows" {
		confPath = `C:\stacksmith\heartbeat.conf`
	}
	if data, err := os.ReadFile(confPath); err == nil {
		for _, raw := range strings.Split(string(data), "\n") {
			line := strings.TrimSpace(raw)
			if line == "" || strings.HasPrefix(line, "#") {
				continue
			}
			eq := strings.IndexByte(line, '=')
			if eq < 0 {
				continue
			}
			k := strings.TrimSpace(line[:eq])
			v := strings.Trim(strings.TrimSpace(line[eq+1:]), `"`)
			switch k {
			case "url":
				cfg.URL = v
			case "hostname":
				cfg.Hostname = v
			case "interval_sec":
				if n, err := strconv.Atoi(v); err == nil && n > 0 {
					cfg.Interval = time.Duration(n) * time.Second
				}
			case "insecure_tls":
				cfg.InsecureTLS = v == "1" || strings.EqualFold(v, "true")
			}
		}
	}

	// Env var overrides (handy for Docker / one-shot).
	if v := os.Getenv("MC1_HEARTBEAT_URL"); v != "" {
		cfg.URL = v
	}
	if v := os.Getenv("MC1_HEARTBEAT_INTERVAL"); v != "" {
		if n, err := strconv.Atoi(v); err == nil && n > 0 {
			cfg.Interval = time.Duration(n) * time.Second
		}
	}

	if cfg.URL == "" {
		return cfg, false
	}
	return cfg, true
}

// startHeartbeatLoop launches the background pusher. Returns immediately.
// Survives transient StackSmith outages: we just retry next tick.
func startHeartbeatLoop(cfg heartbeatConfig, platform Platform, startTime time.Time) {
	client := &http.Client{
		Timeout: 10 * time.Second,
		Transport: &http.Transport{
			TLSClientConfig: &tls.Config{InsecureSkipVerify: cfg.InsecureTLS},
		},
	}

	go func() {
		// First beat after a short jitter so a fleet of agents don't all hit
		// the mothership at the same instant after restart.
		time.Sleep(time.Duration(time.Now().UnixNano()%5000) * time.Millisecond)
		send := func() {
			body := buildHeartbeatPayload(cfg, platform, startTime)
			b, _ := json.Marshal(body)
			req, err := http.NewRequest("POST", cfg.URL, bytes.NewReader(b))
			if err != nil {
				log.Printf("heartbeat: request build failed: %v", err)
				return
			}
			req.Header.Set("Content-Type", "application/json")
			req.Header.Set("X-Agent-Token", cfg.Token)
			req.Header.Set("X-Agent-Hostname", cfg.Hostname)
			resp, err := client.Do(req)
			if err != nil {
				// Don't spam logs — failure is expected during scheduled
				// maintenance of the mothership.
				log.Printf("heartbeat: post failed (%v) — will retry next tick", err)
				return
			}
			io.Copy(io.Discard, resp.Body)
			resp.Body.Close()
			if resp.StatusCode >= 400 {
				log.Printf("heartbeat: mothership returned HTTP %d", resp.StatusCode)
			}
		}
		send()

		ticker := time.NewTicker(cfg.Interval)
		defer ticker.Stop()
		for range ticker.C {
			send()
		}
	}()
	log.Printf("heartbeat: pushing to %s every %s as host=%s",
		cfg.URL, cfg.Interval, cfg.Hostname)
}

// Cached hostname/ip computed once per process for low cost on the hot path.
var (
	hbOnce      sync.Once
	hbPrimaryIP string
)

func buildHeartbeatPayload(cfg heartbeatConfig, platform Platform, startTime time.Time) map[string]any {
	hbOnce.Do(func() {
		hbPrimaryIP = detectPrimaryIPv4()
	})
	bootTime := ""
	if bt, err := readBootTimeUTC(); err == nil {
		bootTime = bt.UTC().Format(time.RFC3339)
	}
	payload := map[string]any{
		"hostname":          cfg.Hostname,
		"primary_ip":        hbPrimaryIP,
		"agent_version":     cfg.AgentVersion,
		"agent_platform":    string(platform),
		"agent_uptime_sec":  int64(time.Since(startTime).Seconds()),
		"boot_time":         bootTime,
		"sent_at":           time.Now().UTC().Format(time.RFC3339),
		"goos":              runtime.GOOS,
		"goarch":            runtime.GOARCH,
		"interval_sec":      int(cfg.Interval / time.Second),
	}
	// Non-fatal samples — best effort, never block the heartbeat.
	if load, ok := readLoad1(); ok {
		payload["sample_load_1m"] = load
	}
	if used, total, ok := readMemMB(); ok {
		payload["sample_ram_used_mb"] = used
		payload["sample_ram_total_mb"] = total
		if total > 0 {
			payload["sample_ram_pct"] = float64(used) / float64(total) * 100
		}
	}
	if used, total, ok := readDiskMB("/"); ok {
		payload["sample_disk_used_mb"] = used
		payload["sample_disk_total_mb"] = total
		if total > 0 {
			payload["sample_disk_pct"] = float64(used) / float64(total) * 100
		}
	}
	return payload
}

// detectPrimaryIPv4 returns the IPv4 address of whichever interface owns the
// default route. On Linux: read /proc/net/route. On Windows: shell `ipconfig`
// (good enough for heartbeat metadata).
func detectPrimaryIPv4() string {
	if runtime.GOOS == "linux" {
		if out, err := exec.Command("ip", "-4", "-o", "route", "get", "1.1.1.1").Output(); err == nil {
			// "1.1.1.1 via 10.3.3.1 dev eth0 src 10.3.3.179 uid 0"
			parts := strings.Fields(string(out))
			for i, w := range parts {
				if w == "src" && i+1 < len(parts) {
					return parts[i+1]
				}
			}
		}
	}
	if runtime.GOOS == "windows" {
		if out, err := exec.Command("powershell", "-NoProfile", "-Command",
			`(Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -notmatch '^127\.|^169\.254\.' } | Select-Object -First 1).IPAddress`).Output(); err == nil {
			return strings.TrimSpace(string(out))
		}
	}
	return ""
}

func readLoad1() (float64, bool) {
	if runtime.GOOS == "linux" {
		if data, err := os.ReadFile("/proc/loadavg"); err == nil {
			f := strings.Fields(string(data))
			if len(f) > 0 {
				if v, err := strconv.ParseFloat(f[0], 64); err == nil {
					return v, true
				}
			}
		}
	}
	return 0, false
}

func readMemMB() (used, total int64, ok bool) {
	if runtime.GOOS != "linux" {
		return 0, 0, false
	}
	data, err := os.ReadFile("/proc/meminfo")
	if err != nil {
		return 0, 0, false
	}
	var memTotal, memAvailable int64
	for _, line := range strings.Split(string(data), "\n") {
		f := strings.Fields(line)
		if len(f) < 2 {
			continue
		}
		v, err := strconv.ParseInt(f[1], 10, 64)
		if err != nil {
			continue
		}
		switch f[0] {
		case "MemTotal:":
			memTotal = v / 1024
		case "MemAvailable:":
			memAvailable = v / 1024
		}
	}
	if memTotal == 0 {
		return 0, 0, false
	}
	return memTotal - memAvailable, memTotal, true
}

func readDiskMB(mount string) (used, total int64, ok bool) {
	if runtime.GOOS != "linux" {
		return 0, 0, false
	}
	out, err := exec.Command("df", "-BM", "--output=used,size", mount).Output()
	if err != nil {
		return 0, 0, false
	}
	lines := strings.Split(strings.TrimSpace(string(out)), "\n")
	if len(lines) < 2 {
		return 0, 0, false
	}
	f := strings.Fields(lines[1])
	if len(f) < 2 {
		return 0, 0, false
	}
	parse := func(s string) int64 {
		v, _ := strconv.ParseInt(strings.TrimSuffix(s, "M"), 10, 64)
		return v
	}
	return parse(f[0]), parse(f[1]), true
}

func readBootTimeUTC() (time.Time, error) {
	if runtime.GOOS == "linux" {
		data, err := os.ReadFile("/proc/uptime")
		if err != nil {
			return time.Time{}, err
		}
		f := strings.Fields(string(data))
		if len(f) < 1 {
			return time.Time{}, fmt.Errorf("malformed /proc/uptime")
		}
		secs, err := strconv.ParseFloat(f[0], 64)
		if err != nil {
			return time.Time{}, err
		}
		return time.Now().Add(-time.Duration(secs * float64(time.Second))), nil
	}
	return time.Time{}, fmt.Errorf("boot time unsupported on %s", runtime.GOOS)
}
