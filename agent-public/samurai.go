package main

// Samurai-aligned endpoints — Phase #16 of the Samurai plan
// (docs/SAMURAI_PLAN.md). Adds the threat-AI / cert / log / GPU / AV /
// container-event hooks the orchestrator polls per-host. Each endpoint
// returns JSON sourced from real OS state — no synthetic data.

import (
	"context"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

// registerSamuraiRoutes wires the new endpoints. Called from main.go.
func registerSamuraiRoutes(mux *http.ServeMux) {
	mux.HandleFunc("GET /system/gpu",                handleSystemGPU())
	mux.HandleFunc("GET /system/logs",               handleSystemLogs())
	mux.HandleFunc("GET /system/cert-watch",         handleSystemCertWatch())
	mux.HandleFunc("GET /containers/events",         handleContainerEvents())
	mux.HandleFunc("POST /samurai/inference/smoke",  handleSamuraiInferenceSmoke())
	mux.HandleFunc("POST /av/scan",                  handleAVScan())
	mux.HandleFunc("GET /av/status",                 handleAVStatus())
}

// ── /system/gpu ────────────────────────────────────────────────────────────

type GPUDetail struct {
	Class       string `json:"class"`              // nvidia | amd | intel | none
	Vendor      string `json:"vendor,omitempty"`
	Model       string `json:"model,omitempty"`
	DriverInfo  string `json:"driver,omitempty"`
	VRAMTotalMB int    `json:"vram_total_mb,omitempty"`
}

func handleSystemGPU() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var d GPUDetail
		d.Class = "none"

		if _, err := exec.LookPath("nvidia-smi"); err == nil {
			out, err := runCommand("nvidia-smi",
				"--query-gpu=name,driver_version,memory.total",
				"--format=csv,noheader,nounits")
			if err == nil && len(strings.TrimSpace(out)) > 0 {
				line := strings.SplitN(strings.TrimSpace(out), "\n", 2)[0]
				parts := strings.Split(line, ",")
				d.Class  = "nvidia"
				d.Vendor = "NVIDIA"
				if len(parts) > 0 { d.Model      = strings.TrimSpace(parts[0]) }
				if len(parts) > 1 { d.DriverInfo = strings.TrimSpace(parts[1]) }
				if len(parts) > 2 {
					if mb, e := strconv.Atoi(strings.TrimSpace(parts[2])); e == nil {
						d.VRAMTotalMB = mb
					}
				}
			}
		}

		// Fallback / additional detection via lspci.
		if d.Class == "none" {
			if out, err := runCommand("lspci"); err == nil {
				lines := strings.Split(out, "\n")
				for _, l := range lines {
					ll := strings.ToLower(l)
					if !(strings.Contains(ll, "vga") || strings.Contains(ll, "3d") || strings.Contains(ll, "display")) {
						continue
					}
					if strings.Contains(ll, "nvidia") {
						d.Class = "nvidia"; d.Vendor = "NVIDIA"; d.Model = strings.TrimSpace(l)
						break
					}
					if strings.Contains(ll, "amd") || strings.Contains(ll, "advanced micro devices") {
						d.Class = "amd"; d.Vendor = "AMD"; d.Model = strings.TrimSpace(l)
						break
					}
					if strings.Contains(ll, "intel") {
						d.Class = "intel"; d.Vendor = "Intel"; d.Model = strings.TrimSpace(l)
					}
				}
			}
		}

		writeJSON(w, http.StatusOK, d)
	}
}

// ── /system/logs ───────────────────────────────────────────────────────────

func handleSystemLogs() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		log := r.URL.Query().Get("log")
		if log == "" { log = "syslog" }
		linesS := r.URL.Query().Get("lines")
		lines := 200
		if n, err := strconv.Atoi(linesS); err == nil && n > 0 {
			if n > 5000 { n = 5000 }
			lines = n
		}
		filter := r.URL.Query().Get("filter")

		// Allowed sources — never tail arbitrary paths.
		paths := map[string][]string{
			"syslog":   {"/var/log/syslog", "/var/log/messages"},
			"auth":     {"/var/log/auth.log", "/var/log/secure"},
			"mail":     {"/var/log/mail.log", "/var/log/maillog"},
			"rspamd":   {"/var/log/rspamd/rspamd.log"},
			"dovecot":  {"/var/log/dovecot/dovecot.log", "/var/log/mail.log"},
			"kern":     {"/var/log/kern.log"},
			"audit":    {"/var/log/audit/audit.log"},
		}
		candidates, ok := paths[log]
		if !ok {
			writeError(w, http.StatusBadRequest, "unknown log source — valid: syslog,auth,mail,rspamd,dovecot,kern,audit")
			return
		}

		var (
			path string
			out  string
		)
		// Prefer journalctl when available + the source maps to a unit.
		journalUnits := map[string]string{
			"auth":    "ssh.service,sshd.service",
			"mail":    "postfix@-.service,postfix.service",
			"rspamd":  "rspamd.service",
			"dovecot": "dovecot.service",
			"audit":   "auditd.service",
		}
		if _, err := exec.LookPath("journalctl"); err == nil {
			args := []string{"--no-pager", "-n", strconv.Itoa(lines)}
			if u, hasUnit := journalUnits[log]; hasUnit {
				for _, x := range strings.Split(u, ",") {
					args = append(args, "-u", x)
				}
			}
			if o, e := runCommand("journalctl", args...); e == nil && o != "" {
				out = o
				path = "journalctl:" + log
			}
		}
		if out == "" {
			for _, p := range candidates {
				if _, e := os.Stat(p); e == nil { path = p; break }
			}
			if path == "" {
				writeError(w, http.StatusNotFound, "no log file found for source "+log)
				return
			}
			o, e := runCommand("tail", "-n", strconv.Itoa(lines), path)
			if e != nil {
				writeError(w, http.StatusInternalServerError, "tail: "+e.Error())
				return
			}
			out = o
		}

		if filter != "" {
			var keep []string
			for _, line := range strings.Split(out, "\n") {
				if strings.Contains(line, filter) { keep = append(keep, line) }
			}
			out = strings.Join(keep, "\n")
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"log":    out,
			"path":   path,
			"lines":  strings.Count(out, "\n"),
			"filter": filter,
		})
	}
}

// ── /system/cert-watch ─────────────────────────────────────────────────────

type CertEntry struct {
	Path     string    `json:"path"`
	Subject  string    `json:"subject"`
	Issuer   string    `json:"issuer,omitempty"`
	NotAfter time.Time `json:"not_after"`
	DaysLeft int       `json:"days_left"`
	SAN      []string  `json:"san,omitempty"`
}

func handleSystemCertWatch() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var entries []CertEntry
		roots := []string{
			"/etc/ssl/bthl",
			"/etc/ssl/mcaster1.local",
			"/etc/ssl/casterclub",
			"/etc/letsencrypt/live",
			"/etc/ssl/certs",
		}
		for _, root := range roots {
			if _, err := os.Stat(root); err != nil { continue }
			filepath.Walk(root, func(p string, info os.FileInfo, err error) error {
				if err != nil || info == nil || info.IsDir() { return nil }
				ext := strings.ToLower(filepath.Ext(p))
				if ext != ".pem" && ext != ".crt" && ext != ".cer" { return nil }
				data, err := os.ReadFile(p)
				if err != nil { return nil }
				blk, _ := pem.Decode(data)
				for blk != nil {
					if blk.Type == "CERTIFICATE" {
						if c, err := x509.ParseCertificate(blk.Bytes); err == nil {
							e := CertEntry{
								Path:     p,
								Subject:  c.Subject.CommonName,
								Issuer:   c.Issuer.CommonName,
								NotAfter: c.NotAfter,
								DaysLeft: int(time.Until(c.NotAfter).Hours() / 24),
								SAN:      append([]string(nil), c.DNSNames...),
							}
							entries = append(entries, e)
							break
						}
					}
					blk, _ = pem.Decode(blk.Bytes)
				}
				return nil
			})
		}

		// Sort by days_left ascending — most urgent first.
		for i := 0; i < len(entries); i++ {
			for j := i + 1; j < len(entries); j++ {
				if entries[j].DaysLeft < entries[i].DaysLeft {
					entries[i], entries[j] = entries[j], entries[i]
				}
			}
		}

		soonest := -1
		if len(entries) > 0 { soonest = entries[0].DaysLeft }
		writeJSON(w, http.StatusOK, map[string]any{
			"certs":             entries,
			"count":             len(entries),
			"soonest_days_left": soonest,
		})
	}
}

// ── /containers/events ─────────────────────────────────────────────────────

func handleContainerEvents() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Snapshot recent docker events (last 5 min) — real read-only.
		// containerd-only hosts would use `ctr events --until` but for now
		// docker is the universal denominator.
		if _, err := exec.LookPath("docker"); err != nil {
			writeJSON(w, http.StatusOK, map[string]any{
				"available": false, "events": []any{},
				"note": "docker CLI not installed",
			})
			return
		}
		ctx, cancel := context.WithTimeout(context.Background(), 4*time.Second)
		defer cancel()
		// `--since 5m --until 0s` returns past 5min then exits.
		cmd := exec.CommandContext(ctx, "docker", "events",
			"--since", "5m", "--until", "0s",
			"--format", "{{json .}}")
		out, err := cmd.CombinedOutput()
		if err != nil && ctx.Err() == nil {
			writeError(w, http.StatusInternalServerError, "docker events: "+err.Error())
			return
		}
		var events []map[string]any
		for _, line := range strings.Split(string(out), "\n") {
			line = strings.TrimSpace(line)
			if line == "" { continue }
			var ev map[string]any
			if json.Unmarshal([]byte(line), &ev) == nil {
				events = append(events, ev)
			}
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"available": true,
			"events":    events,
			"count":     len(events),
		})
	}
}

// ── /samurai/inference/smoke ───────────────────────────────────────────────

func handleSamuraiInferenceSmoke() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req struct {
			Model  string `json:"model"`
			Prompt string `json:"prompt"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON")
			return
		}
		if req.Model  == "" { req.Model  = "phi3:mini" }
		if req.Prompt == "" { req.Prompt = "Reply with the single word: PONG" }

		body, _ := json.Marshal(map[string]any{
			"model":  req.Model,
			"prompt": req.Prompt,
			"stream": false,
			"options": map[string]any{
				"num_predict": 8,
				"temperature": 0,
			},
		})
		client := &http.Client{Timeout: 30 * time.Second}
		start := time.Now()
		resp, err := client.Post("http://127.0.0.1:11434/api/generate",
			"application/json", strings.NewReader(string(body)))
		if err != nil {
			writeError(w, http.StatusServiceUnavailable, "ollama unreachable: "+err.Error())
			return
		}
		defer resp.Body.Close()
		raw, _ := io.ReadAll(resp.Body)
		latency := time.Since(start).Milliseconds()

		var ollama map[string]any
		json.Unmarshal(raw, &ollama)

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":           resp.StatusCode == 200,
			"model":        req.Model,
			"http_status":  resp.StatusCode,
			"latency_ms":   latency,
			"raw":          ollama,
		})
	}
}

// ── /av/scan + /av/status ─────────────────────────────────────────────────

func handleAVStatus() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out := map[string]any{
			"clamav_installed":   false,
			"clamd_running":      false,
			"freshclam_running":  false,
		}
		if _, err := exec.LookPath("clamscan"); err == nil {
			out["clamav_installed"] = true
		}
		if v, err := runCommand("systemctl", "is-active", "clamav-daemon"); err == nil &&
			strings.TrimSpace(v) == "active" {
			out["clamd_running"] = true
		}
		if v, err := runCommand("systemctl", "is-active", "clamav-freshclam"); err == nil &&
			strings.TrimSpace(v) == "active" {
			out["freshclam_running"] = true
		}
		// DB freshness — read /var/lib/clamav/main.cvd / daily.cvd timestamps.
		if st, err := os.Stat("/var/lib/clamav/daily.cvd"); err == nil {
			out["daily_cvd_age_hours"] = int(time.Since(st.ModTime()).Hours())
		} else if st, err := os.Stat("/var/lib/clamav/daily.cld"); err == nil {
			out["daily_cld_age_hours"] = int(time.Since(st.ModTime()).Hours())
		}
		writeJSON(w, http.StatusOK, out)
	}
}

func handleAVScan() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Accept raw bytes (Content-Type: application/octet-stream). Cap at
		// 32 MB to stay below typical mail attachment size.
		if r.ContentLength > 32*1024*1024 {
			writeError(w, http.StatusRequestEntityTooLarge, "max 32MB")
			return
		}
		f, err := os.CreateTemp("", "mc1av-*.bin")
		if err != nil {
			writeError(w, http.StatusInternalServerError, "tmp: "+err.Error())
			return
		}
		defer os.Remove(f.Name())
		if _, err := io.Copy(f, r.Body); err != nil {
			f.Close()
			writeError(w, http.StatusInternalServerError, "write: "+err.Error())
			return
		}
		f.Close()

		// Try clamdscan (daemon, fast) first, then clamscan as fallback.
		var (
			tool      string
			out       string
			scanErr   error
			exitCode  int
			startedAt = time.Now()
		)
		if _, err := exec.LookPath("clamdscan"); err == nil {
			tool = "clamdscan"
			out, scanErr = runCommand("clamdscan", "--no-summary", "--fdpass", f.Name())
		} else if _, err := exec.LookPath("clamscan"); err == nil {
			tool = "clamscan"
			out, scanErr = runCommand("clamscan", "--no-summary", f.Name())
		} else {
			writeError(w, http.StatusServiceUnavailable, "no clamav binary installed")
			return
		}

		// clamscan exit codes: 0 = clean, 1 = infected, 2 = error.
		verdict := "clean"
		if ee, ok := scanErr.(*exec.ExitError); ok {
			exitCode = ee.ExitCode()
			if exitCode == 1 { verdict = "infected" }
			if exitCode == 2 { verdict = "error" }
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"tool":        tool,
			"verdict":     verdict,
			"exit_code":   exitCode,
			"output":      strings.TrimSpace(out),
			"size_bytes":  r.ContentLength,
			"latency_ms":  time.Since(startedAt).Milliseconds(),
		})
	}
}

// runCommand is defined in platform.go; re-declared as a local prototype is
// not needed — go links across files in the same package.

func init() {
	// Keep fmt import live without shadowing.
	_ = fmt.Sprintf
}
