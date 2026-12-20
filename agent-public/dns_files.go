package main

// dns_files.go — BIND9 file management endpoints for Mcaster1StackSmith.
//
// This is the Phase 2-3 backend layer that the new bind-zones.php /
// bind-zone-editor.php / bind-config-editor.php / bind-zone-new.php pages
// rely on. Every path argument is validated against the /etc/bind/ allow
// list so the agent never edits anything outside the BIND tree.
//
// Public-facing route registration is at the bottom in
// registerDNSFileRoutes() — main.go calls registerDNSRoutes() after this.

import (
	"encoding/json"
	"fmt"
	"io/fs"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"time"
)

// --- Path safety ---

// bindAllowedRoot is the only directory tree the agent will read or write
// via the file endpoints. Any path outside this prefix is rejected.
const bindAllowedRoot = "/etc/bind/"

// bindKeyFileRe matches anything that looks like a TSIG/DNSSEC key file.
// These are read-only via bind-config-editor.php; rotation goes through
// the TSIG keys page.
var bindKeyFileRe = regexp.MustCompile(`(?i)\.key$|\.private$`)

// validateBindPath ensures p is rooted at /etc/bind/ with no traversal.
func validateBindPath(p string) (string, error) {
	if p == "" {
		return "", fmt.Errorf("path is required")
	}
	if strings.ContainsAny(p, "\x00") {
		return "", fmt.Errorf("path contains null byte")
	}
	cleaned := filepath.Clean(p)
	if !strings.HasPrefix(cleaned, bindAllowedRoot) {
		return "", fmt.Errorf("path is not under %s", bindAllowedRoot)
	}
	if strings.Contains(cleaned, "..") {
		return "", fmt.Errorf("path contains traversal sequence")
	}
	return cleaned, nil
}

// --- File listing via include traversal ---

// BindFile is a metadata record for a file under /etc/bind/.
type BindFile struct {
	Path  string `json:"path"`
	Kind  string `json:"kind"` // config | zone | key | other
	Size  int64  `json:"size"`
	Mode  string `json:"mode"`
	Owner string `json:"owner,omitempty"`
}

// classifyBindFile returns a friendly kind tag.
func classifyBindFile(path string) string {
	base := filepath.Base(path)
	switch {
	case bindKeyFileRe.MatchString(path):
		return "key"
	case strings.HasPrefix(base, "db.") || strings.HasPrefix(base, "zones/"):
		return "zone"
	case strings.HasPrefix(base, "named.conf") || strings.HasSuffix(base, ".conf"):
		return "config"
	case base == "rndc.key":
		return "key"
	default:
		return "other"
	}
}

// includeRe captures `include "/etc/bind/foo.conf";` directives.
var includeRe = regexp.MustCompile(`(?m)^\s*include\s+"([^"]+)"\s*;`)

// walkBindIncludes does a recursive include-traversal starting from
// rootFile, returning every reachable file plus a default set of common
// BIND files (named.conf, options, default-zones, etc.) even if not
// referenced via include.
func walkBindIncludes(rootFile string) ([]BindFile, error) {
	seen := map[string]bool{}
	var out []BindFile

	add := func(p string) {
		if p == "" || seen[p] {
			return
		}
		seen[p] = true
		st, err := os.Stat(p)
		if err != nil {
			return
		}
		out = append(out, BindFile{
			Path: p,
			Kind: classifyBindFile(p),
			Size: st.Size(),
			Mode: fmt.Sprintf("%04o", st.Mode().Perm()),
		})
	}

	var walk func(p string)
	walk = func(p string) {
		add(p)
		data, err := os.ReadFile(p)
		if err != nil {
			return
		}
		for _, m := range includeRe.FindAllSubmatch(data, -1) {
			child := string(m[1])
			if !filepath.IsAbs(child) {
				child = filepath.Join(filepath.Dir(p), child)
			}
			child = filepath.Clean(child)
			if strings.HasPrefix(child, bindAllowedRoot) && !seen[child] {
				walk(child)
			}
		}
	}

	walk(rootFile)

	// Always include the standard set even if they aren't pulled in via
	// include directives — this matches the page's documented dropdown.
	standards := []string{
		"/etc/bind/named.conf",
		"/etc/bind/named.conf.options",
		"/etc/bind/named.conf.local",
		"/etc/bind/named.conf.default-zones",
		"/etc/bind/db.local",
		"/etc/bind/db.127",
		"/etc/bind/db.0",
		"/etc/bind/db.255",
		"/etc/bind/mcaster1-xfr.key",
		"/etc/bind/rndc.key",
	}
	for _, s := range standards {
		add(s)
	}

	// Walk the zones directory.
	_ = filepath.WalkDir(bindZonesDir, func(p string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() {
			return nil
		}
		if strings.HasPrefix(filepath.Base(p), "db.") {
			add(p)
		}
		return nil
	})

	sort.Slice(out, func(i, j int) bool { return out[i].Path < out[j].Path })
	return out, nil
}

// --- Handlers ---

// handleBindFiles returns the list of BIND files reachable from named.conf.
func handleBindFiles() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		files, err := walkBindIncludes("/etc/bind/named.conf")
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"files": files})
	}
}

// handleDNSFileGet returns the contents of a /etc/bind/* file.
func handleDNSFileGet() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		p := r.URL.Query().Get("path")
		clean, err := validateBindPath(p)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		st, err := os.Stat(clean)
		if err != nil {
			writeError(w, http.StatusNotFound, err.Error())
			return
		}
		data, err := os.ReadFile(clean)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"path":    clean,
			"content": string(data),
			"size":    st.Size(),
			"mode":    fmt.Sprintf("%04o", st.Mode().Perm()),
		})
	}
}

// dnsFilePutRequest is the JSON body for handleDNSFilePut.
type dnsFilePutRequest struct {
	Path        string `json:"path"`
	Content     string `json:"content"`
	BumpSerial  bool   `json:"bump_serial,omitempty"`
	Reload      bool   `json:"reload,omitempty"`
	Zone        string `json:"zone,omitempty"`
}

// handleDNSFilePut writes a file under /etc/bind/, runs validation
// appropriate for its kind (named-checkzone for zone files,
// named-checkconf for config files), creates a .bak.<ts> backup, and
// optionally bumps the SOA serial + rndc reloads.
//
// Refuses .key files outright — TSIG / DNSSEC key writes go through
// dedicated endpoints.
func handleDNSFilePut() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req dnsFilePutRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body: "+err.Error())
			return
		}
		clean, err := validateBindPath(req.Path)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		if bindKeyFileRe.MatchString(clean) {
			writeError(w, http.StatusForbidden, "key files are read-only via this endpoint")
			return
		}
		if strings.TrimSpace(req.Content) == "" {
			writeError(w, http.StatusBadRequest, "empty content")
			return
		}

		// Backup current file if it exists.
		bak := ""
		if _, err := os.Stat(clean); err == nil {
			bak = fmt.Sprintf("%s.bak.%s", clean, time.Now().Format("20060102-150405"))
			if data, e := os.ReadFile(clean); e == nil {
				_ = os.WriteFile(bak, data, 0o644)
			}
		}

		// Stage the new content to a temp file for validation.
		tmp := clean + ".new"
		if err := os.WriteFile(tmp, []byte(req.Content), 0o644); err != nil {
			writeError(w, http.StatusInternalServerError, "stage write failed: "+err.Error())
			return
		}

		// Validate based on kind.
		kind := classifyBindFile(clean)
		validation := ""
		switch kind {
		case "zone":
			zoneName := req.Zone
			if zoneName == "" {
				zoneName = strings.TrimPrefix(filepath.Base(clean), "db.")
			}
			if out, err := runCommand("named-checkzone", zoneName, tmp); err != nil {
				_ = os.Remove(tmp)
				writeJSON(w, http.StatusBadRequest, map[string]any{
					"error":      "named-checkzone failed",
					"output":     out,
					"backup":     bak,
					"validation": "zone",
				})
				return
			} else {
				validation = out
			}
		case "config":
			// We can't checkconf the staged file directly without rewriting
			// every include, so we swap in then run checkconf and roll back
			// on failure. Backup is already in place.
			if err := os.Rename(tmp, clean); err != nil {
				writeError(w, http.StatusInternalServerError, "swap failed: "+err.Error())
				return
			}
			if out, err := runCommand("named-checkconf", "/etc/bind/named.conf"); err != nil {
				// Roll back.
				if bak != "" {
					_ = copyFile(bak, clean)
				}
				writeJSON(w, http.StatusBadRequest, map[string]any{
					"error":      "named-checkconf failed; rolled back",
					"output":     out,
					"backup":     bak,
					"validation": "conf",
				})
				return
			} else {
				validation = out
			}
		}

		// For zone files we still need to commit the temp into place.
		if kind == "zone" {
			if err := os.Rename(tmp, clean); err != nil {
				writeError(w, http.StatusInternalServerError, "commit failed: "+err.Error())
				return
			}
		}

		// Optional SOA bump after write (zone files only).
		newSerial := ""
		if kind == "zone" && req.BumpSerial {
			if s, err := updateSOASerial(clean); err == nil {
				newSerial = s
			}
		}

		// Optional rndc reload — never restart, per feedback_dovecot24_public.
		reloadOut := ""
		if req.Reload {
			args := []string{"reload"}
			if req.Zone != "" {
				args = append(args, req.Zone)
			}
			out, _ := runCommand("rndc", args...)
			reloadOut = out
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"saved":      true,
			"path":       clean,
			"backup":     bak,
			"validation": validation,
			"serial":     newSerial,
			"reload":     reloadOut,
		})
	}
}

// copyFile copies src to dst, preserving 0644 perms.
func copyFile(src, dst string) error {
	d, err := os.ReadFile(src)
	if err != nil {
		return err
	}
	return os.WriteFile(dst, d, 0o644)
}

// handleDNSFileBackups lists *.bak.* files for a given path.
func handleDNSFileBackups() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		p := r.URL.Query().Get("path")
		clean, err := validateBindPath(p)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		dir := filepath.Dir(clean)
		base := filepath.Base(clean)
		entries, err := os.ReadDir(dir)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		var backups []map[string]any
		prefix := base + ".bak."
		for _, e := range entries {
			if e.IsDir() || !strings.HasPrefix(e.Name(), prefix) {
				continue
			}
			info, _ := e.Info()
			backups = append(backups, map[string]any{
				"path": filepath.Join(dir, e.Name()),
				"size": info.Size(),
				"mtime": info.ModTime().Format(time.RFC3339),
			})
		}
		// Newest first.
		sort.Slice(backups, func(i, j int) bool {
			return backups[i]["path"].(string) > backups[j]["path"].(string)
		})
		writeJSON(w, http.StatusOK, map[string]any{"backups": backups})
	}
}

// dnsFileRestoreRequest is the JSON body for handleDNSFileRestore.
type dnsFileRestoreRequest struct {
	Backup string `json:"backup"`
	Zone   string `json:"zone,omitempty"`
}

// handleDNSFileRestore copies a *.bak.* file back over its original.
func handleDNSFileRestore() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req dnsFileRestoreRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		clean, err := validateBindPath(req.Backup)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		idx := strings.Index(clean, ".bak.")
		if idx < 0 {
			writeError(w, http.StatusBadRequest, "not a backup file (missing .bak. token)")
			return
		}
		original := clean[:idx]
		// Pre-restore backup.
		preBak := fmt.Sprintf("%s.bak.%s", original, time.Now().Format("20060102-150405"))
		if data, err := os.ReadFile(original); err == nil {
			_ = os.WriteFile(preBak, data, 0o644)
		}
		if err := copyFile(clean, original); err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"restored":     true,
			"original":     original,
			"pre_backup":   preBak,
			"from":         clean,
		})
	}
}

// handleDNSCheckConf runs named-checkconf and returns its output.
func handleDNSCheckConf() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out, err := runCommand("named-checkconf", "/etc/bind/named.conf")
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     err == nil,
			"output": out,
		})
	}
}

// handleDNSCheckZone runs named-checkzone for ?zone=&path=.
func handleDNSCheckZone() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		zone := r.URL.Query().Get("zone")
		path := r.URL.Query().Get("path")
		if err := validateDomainName(zone); err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		clean, err := validateBindPath(path)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		out, err := runCommand("named-checkzone", zone, clean)
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     err == nil,
			"output": out,
		})
	}
}

// handleDNSReload runs rndc reload, optionally for a single zone.
func handleDNSReload() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		zone := r.URL.Query().Get("zone")
		args := []string{"reload"}
		if zone != "" {
			if err := validateDomainName(zone); err != nil {
				writeError(w, http.StatusBadRequest, err.Error())
				return
			}
			args = append(args, zone)
		}
		out, err := runCommand("rndc", args...)
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     err == nil,
			"output": out,
		})
	}
}

// --- Wizard ---

// dnsWizardRequest is the JSON body for handleDNSZoneWizard.
type dnsWizardRequest struct {
	Domain      string `json:"domain"`
	ApexIP      string `json:"apex_ip"`
	AdminEmail  string `json:"admin_email"`
	GenDKIM     bool   `json:"gen_dkim"`
}

// handleDNSZoneWizard renders a new zone from the standard mcaster1.net
// template, appends a TSIG-gated zone block to named.conf.local, runs
// opendkim-genkey, drops the DKIM TXT record into the zone, and validates
// + reloads. Each step is reported back in the steps map.
func handleDNSZoneWizard() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req dnsWizardRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		if err := validateDomainName(req.Domain); err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		if req.ApexIP == "" {
			req.ApexIP = "15.204.91.208"
		}
		if req.AdminEmail == "" {
			req.AdminEmail = "davestj@gmail.com"
		}

		steps := map[string]bool{
			"render": false, "append": false, "dkim": false,
			"dkim_record": false, "check": false, "reload": false,
		}
		notes := map[string]string{}

		// 1. Render zone file from template.
		zonePath, err := zoneFilePath(req.Domain)
		if err != nil {
			writeJSON(w, http.StatusBadRequest, map[string]any{"steps": steps, "error": err.Error()})
			return
		}
		if _, err := os.Stat(zonePath); err == nil {
			writeJSON(w, http.StatusConflict, map[string]any{"steps": steps, "error": "zone file already exists: " + zonePath})
			return
		}
		zoneContent := renderWizardZone(req.Domain, req.ApexIP, req.AdminEmail)
		if err := os.WriteFile(zonePath, []byte(zoneContent), 0o644); err != nil {
			writeJSON(w, http.StatusInternalServerError, map[string]any{"steps": steps, "error": "render: " + err.Error()})
			return
		}
		steps["render"] = true

		// 2. Append zone block to named.conf.local with TSIG AXFR.
		zoneBlock := fmt.Sprintf(`
zone "%s" IN {
    type master;
    file "%s";
    allow-transfer { key "mcaster1-xfr"; };
    also-notify { 135.148.27.174 key "mcaster1-xfr"; };
    notify yes;
};
`, req.Domain, zonePath)
		if err := bindAppendToFile(namedConfLocalPath, zoneBlock); err != nil {
			notes["append"] = err.Error()
			writeJSON(w, http.StatusInternalServerError, map[string]any{"steps": steps, "notes": notes, "error": "append: " + err.Error()})
			return
		}
		steps["append"] = true

		// 3. opendkim-genkey for new zone (only when requested).
		dkimTXT := ""
		if req.GenDKIM {
			dkimDir := filepath.Join("/etc/opendkim/keys", req.Domain)
			if err := os.MkdirAll(dkimDir, 0o755); err == nil {
				cmd := exec.Command("opendkim-genkey", "-b", "2048", "-d", req.Domain, "-s", "default", "-D", dkimDir)
				if out, err := cmd.CombinedOutput(); err == nil {
					steps["dkim"] = true
					_ = exec.Command("chown", "-R", "opendkim:opendkim", dkimDir).Run()
					// Read default.txt and parse the TXT record.
					if data, err := os.ReadFile(filepath.Join(dkimDir, "default.txt")); err == nil {
						dkimTXT = extractDkimTXT(string(data))
					} else {
						notes["dkim"] = "default.txt missing: " + err.Error()
					}
				} else {
					notes["dkim"] = string(out)
				}
			} else {
				notes["dkim"] = err.Error()
			}
		}

		// 4. Insert DKIM TXT record.
		if dkimTXT != "" {
			line := fmt.Sprintf("default._domainkey IN TXT ( %s )\n", dkimTXT)
			if err := bindAppendToFile(zonePath, line); err == nil {
				steps["dkim_record"] = true
			} else {
				notes["dkim_record"] = err.Error()
			}
		}

		// 5. named-checkconf + named-checkzone.
		if out, err := runCommand("named-checkconf", "/etc/bind/named.conf"); err != nil {
			notes["check"] = "checkconf: " + out
			writeJSON(w, http.StatusBadRequest, map[string]any{"steps": steps, "notes": notes, "error": "checkconf failed"})
			return
		}
		if out, err := runCommand("named-checkzone", req.Domain, zonePath); err != nil {
			notes["check"] = "checkzone: " + out
			writeJSON(w, http.StatusBadRequest, map[string]any{"steps": steps, "notes": notes, "error": "checkzone failed"})
			return
		}
		steps["check"] = true

		// 6. rndc reload.
		if out, err := runCommand("rndc", "reload"); err != nil {
			notes["reload"] = out
			writeJSON(w, http.StatusInternalServerError, map[string]any{"steps": steps, "notes": notes, "error": "rndc reload failed"})
			return
		}
		steps["reload"] = true

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":      true,
			"domain":  req.Domain,
			"path":    zonePath,
			"steps":   steps,
			"notes":   notes,
			"dkim_record_inserted": steps["dkim_record"],
		})
	}
}

// renderWizardZone returns the standard zone-file text for a new domain,
// matching the existing mcaster1.net layout (dual-NS, mail/webmail/autoconfig
// hosts, SPF, DMARC).
func renderWizardZone(domain, apexIP, adminEmail string) string {
	serial := time.Now().Format("20060102") + "01"
	// SOA email replaces the @ with a dot per RFC 1035.
	soaContact := strings.Replace(adminEmail, "@", ".", 1) + "."
	return fmt.Sprintf(`$TTL 600
@   IN SOA ns0.mcaster1.net. %s (
    %s  ; serial
    7200          ; refresh
    3600          ; retry
    1209600       ; expire
    600 )         ; negative cache TTL
@   IN NS ns0.mcaster1.net.
@   IN NS ns1.mcaster1.net.
@   IN MX 10 mail
@   IN A  %s
us-west IN A 15.204.91.208
us-east IN A 135.148.27.174
www IN CNAME %s.
mail IN A 135.148.27.174
@   IN TXT "v=spf1 mx ip4:135.148.27.174 -all"
_dmarc IN TXT "v=DMARC1; p=reject; rua=mailto:%s; ruf=mailto:%s; fo=1; adkim=r; aspf=r; pct=100"
autoconfig IN A 135.148.27.174
webmail    IN A 135.148.27.174
`, soaContact, serial, apexIP, domain, adminEmail, adminEmail)
}

// extractDkimTXT pulls the parenthesised quoted record out of an
// opendkim-genkey default.txt — the file looks like:
//   default._domainkey  IN  TXT ( "v=DKIM1; k=rsa; "
//     "p=MIIBIj..." )  ; ----- DKIM key default for example.com
func extractDkimTXT(s string) string {
	start := strings.Index(s, "(")
	end := strings.LastIndex(s, ")")
	if start < 0 || end < 0 || end <= start {
		return ""
	}
	body := strings.TrimSpace(s[start+1 : end])
	// Collapse whitespace.
	body = strings.Join(strings.Fields(body), " ")
	return body
}

// bindAppendToFile appends content with an O_APPEND open. Named to avoid
// colliding with mail.go's appendToFile.
func bindAppendToFile(path, content string) error {
	f, err := os.OpenFile(path, os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0o644)
	if err != nil {
		return err
	}
	defer f.Close()
	_, err = f.WriteString(content)
	return err
}

// --- TSIG list (Phase 4 stub returning what we can read) ---

// handleDNSTSIGList scans /etc/bind/*.key for TSIG declarations and reports
// names + algorithms only — never the secret bytes.
func handleDNSTSIGList() http.HandlerFunc {
	keyDecl := regexp.MustCompile(`(?m)^\s*key\s+"?([A-Za-z0-9_\-]+)"?\s*\{`)
	algoRe := regexp.MustCompile(`(?m)^\s*algorithm\s+([A-Za-z0-9\-]+)\s*;`)
	return func(w http.ResponseWriter, r *http.Request) {
		entries, err := os.ReadDir(bindAllowedRoot)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		out := []map[string]any{}
		for _, e := range entries {
			if e.IsDir() || !strings.HasSuffix(e.Name(), ".key") {
				continue
			}
			path := filepath.Join(bindAllowedRoot, e.Name())
			data, err := os.ReadFile(path)
			if err != nil {
				continue
			}
			body := string(data)
			m := keyDecl.FindStringSubmatch(body)
			am := algoRe.FindStringSubmatch(body)
			if len(m) < 2 {
				continue
			}
			st, _ := os.Stat(path)
			info := map[string]any{
				"name":      m[1],
				"algorithm": "hmac-sha256",
				"file":      path,
				"size":      st.Size(),
				"mode":      fmt.Sprintf("%04o", st.Mode().Perm()),
			}
			if len(am) >= 2 {
				info["algorithm"] = am[1]
			}
			out = append(out, info)
		}
		writeJSON(w, http.StatusOK, map[string]any{"keys": out})
	}
}

// --- Log tail (Phase 5 stub reading common bind log paths) ---

// handleDNSLogTail returns the last N lines of the named log channel.
func handleDNSLogTail() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		channel := r.URL.Query().Get("channel")
		linesArg := r.URL.Query().Get("lines")
		n, _ := strconv.Atoi(linesArg)
		if n <= 0 || n > 2000 {
			n = 200
		}
		paths := map[string][]string{
			"query":   {"/var/log/named/query.log", "/var/log/named/queries.log"},
			"general": {"/var/log/named/named.log", "/var/log/syslog"},
			"xfer":    {"/var/log/named/xfer.log", "/var/log/named/transfer.log"},
		}
		set, ok := paths[channel]
		if !ok {
			writeError(w, http.StatusBadRequest, "invalid channel")
			return
		}
		var picked string
		for _, p := range set {
			if _, err := os.Stat(p); err == nil {
				picked = p
				break
			}
		}
		if picked == "" {
			writeJSON(w, http.StatusOK, map[string]any{"lines": []string{}, "error": "no log file found for channel " + channel})
			return
		}
		ls, err := tailFile(picked, n)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"path": picked, "lines": ls})
	}
}

// --- Route registration ---

// registerDNSFileRoutes wires up the new endpoints. main.go calls this
// after registerDNSRoutes() so we share the same HTTP mux.
func registerDNSFileRoutes(mux *http.ServeMux) {
	mux.HandleFunc("GET /dns/bind/files", handleBindFiles())
	mux.HandleFunc("GET /dns/file", handleDNSFileGet())
	mux.HandleFunc("PUT /dns/file", handleDNSFilePut())
	mux.HandleFunc("GET /dns/file/backups", handleDNSFileBackups())
	mux.HandleFunc("POST /dns/file/restore", handleDNSFileRestore())
	mux.HandleFunc("GET /dns/checkconf", handleDNSCheckConf())
	mux.HandleFunc("GET /dns/checkzone", handleDNSCheckZone())
	mux.HandleFunc("POST /dns/reload", handleDNSReload())
	mux.HandleFunc("POST /dns/zone/wizard", handleDNSZoneWizard())
	mux.HandleFunc("GET /dns/tsig/list", handleDNSTSIGList())
	mux.HandleFunc("GET /dns/log/tail", handleDNSLogTail())
}
