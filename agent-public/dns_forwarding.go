package main

// dns_forwarding.go — agent-side endpoints for GoDaddy-style HTTP forwarding.
//
// PHP page web/bind-forwarding.php is the canonical orchestrator and calls:
//   POST /dns/zone/record           — append <name> A <target> to zone, bump+reload
//   DELETE /dns/zone/record         — remove a record line
//   POST /letsencrypt/issue         — certbot --webroot --non-interactive
//   POST /letsencrypt/revoke        — certbot revoke --cert-path
//   POST /nginx/forward/install     — render template, write vhost, nginx -t + -s reload
//   POST /nginx/forward/remove      — remove vhost, nginx -t + -s reload
//
// Hard rules:
//   - Path validation: every fs touch lives under
//     /etc/bind/zones/, /etc/nginx/sites-enabled/forward-*.conf,
//     /etc/letsencrypt/{live,archive}/, /var/www/letsencrypt,
//     /var/www/forward-<zone>/.
//   - No traversal sequences, no shell metas in user-supplied fields.
//   - certbot is invoked NON-interactively, no key bytes ever logged or
//     echoed.
//   - nginx is reloaded (-s reload), never restarted.

import (
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

// --- Constants -------------------------------------------------------------

const (
	leWebroot         = "/var/www/letsencrypt"
	leAdminEmail      = "davestj@gmail.com"
	nginxTemplatePath = "/etc/mcaster1/forward.conf.tmpl"
	maskedRootBase    = "/var/www/forward-"
)

var fqdnRe = regexp.MustCompile(`^[a-z0-9][a-z0-9\.\-]+\.[a-z]{2,}$`)

// --- /dns/zone/record ------------------------------------------------------

type zoneRecordRequest struct {
	Domain string `json:"domain"`
	Name   string `json:"name"`
	Type   string `json:"type"`
	Data   string `json:"data"`
	TTL    int    `json:"ttl"`
}

// validRecordType — minimal subset accepted by this endpoint.
// The full record editor uses /dns/file directly.
var validRecordType = map[string]bool{
	"A": true, "AAAA": true, "CNAME": true, "MX": true,
	"TXT": true, "NS": true, "PTR": true, "TLSA": true,
	"SRV": true, "CAA": true, "HTTPS": true, "SVCB": true,
}

func renderRecordLine(name, rtype, data string, ttl int) string {
	ttlStr := ""
	if ttl > 0 {
		ttlStr = fmt.Sprintf("%d ", ttl)
	}
	if name == "" {
		name = "@"
	}
	return fmt.Sprintf("%s %sIN %s %s", name, ttlStr, rtype, data)
}

// handleDNSZoneRecordAdd appends a record to the zone file, bumps SOA, reloads.
func handleDNSZoneRecordAdd() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req zoneRecordRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		if err := validateDomainName(req.Domain); err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		req.Type = strings.ToUpper(strings.TrimSpace(req.Type))
		if !validRecordType[req.Type] {
			writeError(w, http.StatusBadRequest, "unsupported record type")
			return
		}
		if strings.ContainsAny(req.Name, "\x00\n;") || strings.ContainsAny(req.Data, "\x00\n;") {
			writeError(w, http.StatusBadRequest, "field contains forbidden characters")
			return
		}
		if len(req.Data) == 0 || len(req.Data) > 4096 {
			writeError(w, http.StatusBadRequest, "data field length out of range")
			return
		}
		zonePath, err := zoneFilePath(req.Domain)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		// Idempotency check — don't double-write the same line.
		existing, err := os.ReadFile(zonePath)
		if err != nil {
			writeError(w, http.StatusNotFound, err.Error())
			return
		}
		line := renderRecordLine(req.Name, req.Type, req.Data, req.TTL)
		if strings.Contains(string(existing), line) {
			writeJSON(w, http.StatusOK, map[string]any{
				"ok": true, "noop": true, "line": line,
			})
			return
		}
		// Backup, append, validate, bump serial, reload.
		bak := fmt.Sprintf("%s.bak.%s", zonePath, time.Now().Format("20060102-150405"))
		_ = os.WriteFile(bak, existing, 0o644)

		if err := bindAppendToFile(zonePath, line+"\n"); err != nil {
			writeError(w, http.StatusInternalServerError, "append failed: "+err.Error())
			return
		}
		if out, err := runCommand("named-checkzone", req.Domain, zonePath); err != nil {
			_ = os.WriteFile(zonePath, existing, 0o644) // roll back
			writeJSON(w, http.StatusBadRequest, map[string]any{
				"ok": false, "error": "named-checkzone failed; rolled back",
				"output": out, "backup": bak,
			})
			return
		}
		serial, _ := updateSOASerial(zonePath)
		out, _ := runCommand("rndc", "reload", req.Domain)
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"line":   line,
			"backup": bak,
			"serial": serial,
			"output": out,
		})
	}
}

// handleDNSZoneRecordDelete removes a matching line from the zone, bumps + reloads.
func handleDNSZoneRecordDelete() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req zoneRecordRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		if err := validateDomainName(req.Domain); err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		req.Type = strings.ToUpper(strings.TrimSpace(req.Type))
		if !validRecordType[req.Type] {
			writeError(w, http.StatusBadRequest, "unsupported record type")
			return
		}
		zonePath, err := zoneFilePath(req.Domain)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		existing, err := os.ReadFile(zonePath)
		if err != nil {
			writeError(w, http.StatusNotFound, err.Error())
			return
		}
		bak := fmt.Sprintf("%s.bak.%s", zonePath, time.Now().Format("20060102-150405"))
		_ = os.WriteFile(bak, existing, 0o644)

		// Strip lines that match name + type + data (data optional).
		nameQ := regexp.QuoteMeta(req.Name)
		if req.Name == "" {
			nameQ = "@"
		}
		dataQ := ""
		if req.Data != "" {
			dataQ = `\s+` + regexp.QuoteMeta(req.Data)
		}
		re := regexp.MustCompile(`(?m)^\s*` + nameQ + `\s+(?:\d+\s+)?(?:IN\s+)?` + req.Type + dataQ + `.*$\n?`)
		newText := re.ReplaceAllString(string(existing), "")
		if newText == string(existing) {
			writeJSON(w, http.StatusOK, map[string]any{
				"ok": true, "noop": true, "removed": 0,
			})
			return
		}
		if err := os.WriteFile(zonePath, []byte(newText), 0o644); err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		if out, err := runCommand("named-checkzone", req.Domain, zonePath); err != nil {
			_ = os.WriteFile(zonePath, existing, 0o644)
			writeJSON(w, http.StatusBadRequest, map[string]any{
				"ok": false, "error": "named-checkzone failed; rolled back",
				"output": out, "backup": bak,
			})
			return
		}
		serial, _ := updateSOASerial(zonePath)
		out, _ := runCommand("rndc", "reload", req.Domain)
		writeJSON(w, http.StatusOK, map[string]any{
			"ok": true, "backup": bak, "serial": serial, "output": out,
		})
	}
}

// --- Let's Encrypt ---------------------------------------------------------

type leIssueRequest struct {
	Domain   string `json:"domain"`
	Webroot  string `json:"webroot"`
	AgreeTos bool   `json:"agree_tos"`
}

func handleLetsEncryptIssue() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req leIssueRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		domain := strings.ToLower(strings.TrimSpace(req.Domain))
		if !fqdnRe.MatchString(domain) {
			writeError(w, http.StatusBadRequest, "invalid domain")
			return
		}
		webroot := req.Webroot
		if webroot == "" {
			webroot = leWebroot
		}
		// webroot must be /var/www/letsencrypt or a subdir thereof.
		clean := filepath.Clean(webroot)
		if !strings.HasPrefix(clean, "/var/www/letsencrypt") {
			writeError(w, http.StatusBadRequest, "webroot must be under /var/www/letsencrypt")
			return
		}
		if strings.Contains(clean, "..") || strings.ContainsAny(clean, ";|`$<>'\"") {
			writeError(w, http.StatusBadRequest, "webroot path invalid")
			return
		}
		// Already issued? Treat as a successful no-op.
		live := filepath.Join(leLiveRoot, domain, "fullchain.pem")
		if _, err := os.Stat(live); err == nil {
			writeJSON(w, http.StatusOK, map[string]any{
				"ok": true, "already_issued": true,
				"cert": live,
			})
			return
		}
		// Issue. NEVER capture stdout that may contain key bytes — certbot
		// only prints them in --dry-run; we run real-mode here. Output is
		// renewal log lines.
		args := []string{
			"certonly", "--webroot",
			"-w", clean,
			"-d", domain,
			"--non-interactive", "--agree-tos",
			"-m", leAdminEmail,
			"--deploy-hook", "/etc/letsencrypt/renewal-hooks/deploy/forward-nginx.sh",
		}
		out, err := runCommand("certbot", args...)
		// Sanity-strip: certbot output should not include the privkey, but
		// belt-and-braces.
		safe := stripPossibleKeyBytes(out)
		if err != nil {
			writeJSON(w, http.StatusInternalServerError, map[string]any{
				"ok": false, "error": "certbot issue failed",
				"output": safe,
			})
			return
		}
		// Apply ACL via setfacl so nginx can read the privkey (renewal hook
		// already does this; mirror it here for first-issue).
		_ = exec.Command("setfacl", "-Rm", "u:www-data:rX",
			filepath.Join(leLiveRoot, domain),
			filepath.Join(leArchiveRoot, domain),
		).Run()
		writeJSON(w, http.StatusOK, map[string]any{
			"ok": true, "output": safe,
			"cert": filepath.Join(leLiveRoot, domain, "fullchain.pem"),
		})
	}
}

type leRevokeRequest struct {
	Domain string `json:"domain"`
}

func handleLetsEncryptRevoke() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req leRevokeRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		domain := strings.ToLower(strings.TrimSpace(req.Domain))
		if !fqdnRe.MatchString(domain) {
			writeError(w, http.StatusBadRequest, "invalid domain")
			return
		}
		certPath := filepath.Join(leLiveRoot, domain, "fullchain.pem")
		if _, err := validateLePath(certPath); err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		if _, err := os.Stat(certPath); err != nil {
			writeJSON(w, http.StatusOK, map[string]any{
				"ok": true, "already_revoked": true,
			})
			return
		}
		out, err := runCommand("certbot", "revoke",
			"--cert-path", certPath,
			"--non-interactive")
		safe := stripPossibleKeyBytes(out)
		if err != nil {
			writeJSON(w, http.StatusInternalServerError, map[string]any{
				"ok": false, "error": "certbot revoke failed",
				"output": safe,
			})
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"ok": true, "output": safe})
	}
}

// stripPossibleKeyBytes strips any -----BEGIN PRIVATE KEY----- block from
// command output before we send it back to the orchestrator.
func stripPossibleKeyBytes(s string) string {
	pemRe := regexp.MustCompile(`-----BEGIN [^-]+PRIVATE KEY-----[\s\S]*?-----END [^-]+PRIVATE KEY-----`)
	return pemRe.ReplaceAllString(s, "[REDACTED PRIVATE KEY BLOCK]")
}

// --- Nginx forwarding vhost ------------------------------------------------

type nginxForwardInstallRequest struct {
	Path        string `json:"path"`
	Content     string `json:"content"`
	MaskedHTML  string `json:"masked_html,omitempty"`
	MaskedPath  string `json:"masked_path,omitempty"`
	// Newer payload (preferred) — agent renders from template.
	Zone        string `json:"zone,omitempty"`
	Host        string `json:"host,omitempty"`
	Dest        string `json:"dest,omitempty"`
	Mode        string `json:"mode,omitempty"`        // redirect | masked
	RedirectCode int   `json:"redirect_code,omitempty"`
	CertPath    string `json:"cert_path,omitempty"`
	KeyPath     string `json:"key_path,omitempty"`
}

// renderNginxFromTemplate substitutes the variables documented in
// etc/nginx-templates/forward.conf.tmpl.
func renderNginxFromTemplate(tmpl string, req nginxForwardInstallRequest) string {
	mode := req.Mode
	if mode == "" {
		mode = "redirect"
	}
	maskedRoot := maskedRootBase + req.Zone + "/" + req.Host
	repls := map[string]string{
		"{{FQDN}}":          req.Host,
		"{{ZONE}}":          req.Zone,
		"{{DEST}}":          req.Dest,
		"{{REDIRECT_CODE}}": fmt.Sprintf("%d", req.RedirectCode),
		"{{SSL_CERT}}":      req.CertPath,
		"{{SSL_KEY}}":       req.KeyPath,
		"{{MASKED_ROOT}}":   maskedRoot,
	}
	// Pick the matching {{IF MODE=...}} block, drop the others.
	out := tmpl
	if mode == "redirect" {
		out = stripBlock(out, "{{IF MODE=masked}}", "{{ENDIF}}")
		out = stripMarkers(out, "{{IF MODE=redirect}}", "{{ENDIF}}")
	} else {
		out = stripBlock(out, "{{IF MODE=redirect}}", "{{ENDIF}}")
		out = stripMarkers(out, "{{IF MODE=masked}}", "{{ENDIF}}")
	}
	for k, v := range repls {
		out = strings.ReplaceAll(out, k, v)
	}
	return out
}

func stripBlock(s, openTag, closeTag string) string {
	for {
		oi := strings.Index(s, openTag)
		if oi < 0 {
			break
		}
		ci := strings.Index(s[oi:], closeTag)
		if ci < 0 {
			break
		}
		s = s[:oi] + s[oi+ci+len(closeTag):]
	}
	return s
}

func stripMarkers(s, a, b string) string {
	s = strings.ReplaceAll(s, a, "")
	s = strings.ReplaceAll(s, b, "")
	return s
}

func handleNginxForwardInstall() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req nginxForwardInstallRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		// Path: prefer caller-supplied; otherwise synthesize from zone.
		path := req.Path
		if path == "" && req.Zone != "" {
			path = bindNginxForwardPfx + req.Zone + bindNginxForwardSfx
		}
		clean, err := validateNginxPath(path)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		// Body: prefer pre-rendered content; otherwise render from template.
		body := req.Content
		if body == "" && req.Zone != "" && req.Host != "" {
			tmpl, terr := os.ReadFile(nginxTemplatePath)
			if terr != nil {
				writeError(w, http.StatusInternalServerError, "template not installed: "+terr.Error())
				return
			}
			body = renderNginxFromTemplate(string(tmpl), req)
		}
		if strings.TrimSpace(body) == "" {
			writeError(w, http.StatusBadRequest, "empty content")
			return
		}
		// Backup if existing.
		bak := ""
		if data, err := os.ReadFile(clean); err == nil {
			bak = fmt.Sprintf("%s.bak.%s", clean, time.Now().Format("20060102-150405"))
			_ = os.WriteFile(bak, data, 0o644)
		}
		if err := os.WriteFile(clean, []byte(body), 0o644); err != nil {
			writeError(w, http.StatusInternalServerError, "write failed: "+err.Error())
			return
		}
		// Optional masked index.html drop.
		if req.MaskedHTML != "" && req.MaskedPath != "" {
			mp := filepath.Clean(req.MaskedPath)
			if !strings.HasPrefix(mp, maskedRootBase) || strings.Contains(mp, "..") {
				writeError(w, http.StatusBadRequest, "masked path validation failed")
				return
			}
			if err := os.MkdirAll(filepath.Dir(mp), 0o755); err == nil {
				_ = os.WriteFile(mp, []byte(req.MaskedHTML), 0o644)
			}
		}
		// Validate config.
		if out, err := runCommand("nginx", "-t"); err != nil {
			// Roll back.
			if bak != "" {
				if data, e := os.ReadFile(bak); e == nil {
					_ = os.WriteFile(clean, data, 0o644)
				}
			} else {
				_ = os.Remove(clean)
			}
			writeJSON(w, http.StatusBadRequest, map[string]any{
				"ok": false, "error": "nginx -t failed; rolled back",
				"output": out, "backup": bak,
			})
			return
		}
		// Reload, never restart.
		out, _ := runCommand("nginx", "-s", "reload")
		writeJSON(w, http.StatusOK, map[string]any{
			"ok": true, "path": clean, "backup": bak, "output": out,
		})
	}
}

type nginxForwardRemoveRequest struct {
	Path string `json:"path"`
	FQDN string `json:"fqdn,omitempty"`
}

func handleNginxForwardRemove() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req nginxForwardRemoveRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		clean, err := validateNginxPath(req.Path)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		if _, err := os.Stat(clean); err != nil {
			writeJSON(w, http.StatusOK, map[string]any{"ok": true, "noop": true})
			return
		}
		bak := fmt.Sprintf("%s.bak.%s", clean, time.Now().Format("20060102-150405"))
		if data, err := os.ReadFile(clean); err == nil {
			_ = os.WriteFile(bak, data, 0o644)
		}
		if err := os.Remove(clean); err != nil {
			writeError(w, http.StatusInternalServerError, "remove failed: "+err.Error())
			return
		}
		if out, err := runCommand("nginx", "-t"); err != nil {
			// Restore.
			if data, e := os.ReadFile(bak); e == nil {
				_ = os.WriteFile(clean, data, 0o644)
			}
			writeJSON(w, http.StatusBadRequest, map[string]any{
				"ok": false, "error": "nginx -t failed; restored",
				"output": out, "backup": bak,
			})
			return
		}
		out, _ := runCommand("nginx", "-s", "reload")
		writeJSON(w, http.StatusOK, map[string]any{
			"ok": true, "removed": clean, "backup": bak, "output": out,
		})
	}
}

// --- Route registration ----------------------------------------------------

// registerDNSForwardingRoutes wires the forwarding endpoints. main.go calls
// this alongside the other DNS route registrars.
func registerDNSForwardingRoutes(mux *http.ServeMux) {
	mux.HandleFunc("POST /dns/zone/record",   handleDNSZoneRecordAdd())
	mux.HandleFunc("DELETE /dns/zone/record", handleDNSZoneRecordDelete())

	mux.HandleFunc("POST /letsencrypt/issue",  handleLetsEncryptIssue())
	mux.HandleFunc("POST /letsencrypt/revoke", handleLetsEncryptRevoke())

	mux.HandleFunc("POST /nginx/forward/install", handleNginxForwardInstall())
	mux.HandleFunc("POST /nginx/forward/remove",  handleNginxForwardRemove())
}
