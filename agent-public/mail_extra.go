package main

// Extended mail handlers — aliases, DKIM, logs, transport, relay, spam,
// and mailbox password reset. All handlers operate on real Postfix/Dovecot
// config files and runtime state — no synthetic data.

import (
	"bufio"
	"encoding/json"
	"fmt"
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

// virtualAliasMapsPath is declared in mail.go for the public agent — reuse it here.
const (
	transportMapsPath = "/etc/postfix/transport"
	mailLogPath       = "/var/log/mail.log"
)

// Alias represents a single virtual alias.
type Alias struct {
	Source      string `json:"source"`
	Destination string `json:"destination"`
}

// TransportEntry represents one /etc/postfix/transport line.
type TransportEntry struct {
	Domain string `json:"domain"`
	Rule   string `json:"rule"`
}

// DKIMDomain holds DKIM/SPF/DMARC info for one domain.
type DKIMDomain struct {
	Domain    string `json:"domain"`
	Selector  string `json:"selector,omitempty"`
	PublicKey string `json:"public_key,omitempty"`
	SPF       string `json:"spf,omitempty"`
	DMARC     string `json:"dmarc,omitempty"`
	Source    string `json:"source"` // "opendkim" or "rspamd"
}

// registerMailExtraRoutes is called from main.go after registerMailRoutes.
func registerMailExtraRoutes(mux *http.ServeMux) {
	// Aliases.
	mux.HandleFunc("GET /mail/aliases", handleAliasList())
	mux.HandleFunc("POST /mail/aliases", handleAliasAdd())
	mux.HandleFunc("DELETE /mail/aliases", handleAliasDelete())

	// DKIM / SPF / DMARC.
	mux.HandleFunc("GET /mail/dkim", handleDKIMList())
	mux.HandleFunc("POST /mail/dkim/regenerate", handleDKIMRegenerate())

	// Logs (extended — supports log selector + filter).
	mux.HandleFunc("GET /mail/logs", handleMailLogsTail())

	// Transport map.
	mux.HandleFunc("GET /mail/transport", handleTransportList())
	mux.HandleFunc("POST /mail/transport", handleTransportAdd())
	mux.HandleFunc("DELETE /mail/transport", handleTransportDelete())

	// Relay (mynetworks / relay_domains / postconf reads).
	mux.HandleFunc("GET /mail/relay", handleRelayGet())
	mux.HandleFunc("POST /mail/relay", handleRelaySet())

	// Spam / Rspamd.
	mux.HandleFunc("GET /mail/spam", handleSpamStat())
	mux.HandleFunc("GET /mail/spam/history", handleSpamHistory())

	// Mailbox password reset.
	mux.HandleFunc("POST /mail/mailboxes/password", handleMailboxPassword())
}

// ── Aliases ────────────────────────────────────────────────────────────────

func handleAliasList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		entries, err := readAliasFile(virtualAliasMapsPath)
		if err != nil && !os.IsNotExist(err) {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("read aliases: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"aliases": entries,
			"count":   len(entries),
			"path":    virtualAliasMapsPath,
		})
	}
}

func handleAliasAdd() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req struct {
			Source      string `json:"source"`
			Destination string `json:"destination"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON")
			return
		}
		req.Source = strings.TrimSpace(req.Source)
		req.Destination = strings.TrimSpace(req.Destination)
		if req.Source == "" || req.Destination == "" {
			writeError(w, http.StatusBadRequest, "source and destination required")
			return
		}

		// Read existing, dedupe identical, then append.
		existing, _ := readAliasFile(virtualAliasMapsPath)
		for _, a := range existing {
			if a.Source == req.Source && a.Destination == req.Destination {
				writeJSON(w, http.StatusOK, map[string]any{"status": "already exists", "source": req.Source, "destination": req.Destination})
				return
			}
		}

		line := fmt.Sprintf("%s\t%s\n", req.Source, req.Destination)
		if err := appendToFile(virtualAliasMapsPath, line); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("append alias: %s", err))
			return
		}
		if _, err := runCommand("postmap", virtualAliasMapsPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("postmap failed: %s", err))
			return
		}
		writeJSON(w, http.StatusCreated, map[string]any{"status": "ok", "source": req.Source, "destination": req.Destination})
	}
}

func handleAliasDelete() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		src := r.URL.Query().Get("source")
		dst := r.URL.Query().Get("destination")
		if src == "" {
			writeError(w, http.StatusBadRequest, "source query parameter required")
			return
		}

		entries, err := readAliasFile(virtualAliasMapsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("read aliases: %s", err))
			return
		}

		removed := 0
		kept := make([]Alias, 0, len(entries))
		for _, a := range entries {
			if a.Source == src && (dst == "" || a.Destination == dst) {
				removed++
				continue
			}
			kept = append(kept, a)
		}
		if removed == 0 {
			writeError(w, http.StatusNotFound, "alias not found")
			return
		}
		if err := writeAliasFile(virtualAliasMapsPath, kept); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("write aliases: %s", err))
			return
		}
		if _, err := runCommand("postmap", virtualAliasMapsPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("postmap failed: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"status": "ok", "removed": removed})
	}
}

func readAliasFile(path string) ([]Alias, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	out := make([]Alias, 0)
	for _, line := range strings.Split(string(data), "\n") {
		s := strings.TrimSpace(line)
		if s == "" || strings.HasPrefix(s, "#") {
			continue
		}
		// Postfix alias map format: "source<whitespace>destination"
		fields := strings.Fields(s)
		if len(fields) < 2 {
			continue
		}
		out = append(out, Alias{Source: fields[0], Destination: strings.Join(fields[1:], " ")})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Source < out[j].Source })
	return out, nil
}

func writeAliasFile(path string, entries []Alias) error {
	var buf strings.Builder
	for _, a := range entries {
		buf.WriteString(a.Source + "\t" + a.Destination + "\n")
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, []byte(buf.String()), 0644); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// ── DKIM / SPF / DMARC ─────────────────────────────────────────────────────

func handleDKIMList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		domains, err := readLines(virtualDomainsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("read domains: %s", err))
			return
		}

		out := make([]DKIMDomain, 0, len(domains))
		for _, raw := range domains {
			raw = strings.TrimSpace(raw)
			if raw == "" || strings.HasPrefix(raw, "#") {
				continue
			}
			// virtual_domains uses Postfix hash-map format: "<domain>\tOK"
			fields := strings.Fields(raw)
			d := fields[0]
			info := DKIMDomain{Domain: d}
			info.Selector, info.PublicKey, info.Source = lookupDKIMKey(d)
			info.SPF = digTXTFirstMatching(d, "v=spf1")
			info.DMARC = digTXTFirstMatching("_dmarc."+d, "v=DMARC1")
			out = append(out, info)
		}

		writeJSON(w, http.StatusOK, map[string]any{"domains": out})
	}
}

// lookupDKIMKey checks OpenDKIM and Rspamd standard locations for a DKIM key.
// Returns (selector, public_key, source). Empty if not found.
func lookupDKIMKey(domain string) (selector, key, source string) {
	// OpenDKIM common pattern: /etc/opendkim/keys/<domain>/<selector>.txt or .public
	if entries, err := os.ReadDir("/etc/opendkim/keys/" + domain); err == nil {
		for _, e := range entries {
			name := e.Name()
			if strings.HasSuffix(name, ".txt") || strings.HasSuffix(name, ".public") {
				sel := strings.TrimSuffix(strings.TrimSuffix(name, ".txt"), ".public")
				if data, err := os.ReadFile(filepath.Join("/etc/opendkim/keys", domain, name)); err == nil {
					return sel, strings.TrimSpace(string(data)), "opendkim"
				}
			}
		}
	}

	// Rspamd default: /var/lib/rspamd/dkim/<domain>.<selector>.key (private) — public is .pub
	if entries, err := os.ReadDir("/var/lib/rspamd/dkim"); err == nil {
		prefix := domain + "."
		for _, e := range entries {
			name := e.Name()
			if strings.HasPrefix(name, prefix) && strings.HasSuffix(name, ".pub") {
				sel := strings.TrimSuffix(strings.TrimPrefix(name, prefix), ".pub")
				if data, err := os.ReadFile(filepath.Join("/var/lib/rspamd/dkim", name)); err == nil {
					return sel, strings.TrimSpace(string(data)), "rspamd"
				}
			}
		}
	}
	return "", "", ""
}

// digTXTFirstMatching runs `dig +short TXT <name>` and returns the first
// record whose contents (after stripping quotes) starts with `prefix`.
// Returns empty string if no record matches.
func digTXTFirstMatching(name, prefix string) string {
	out, err := runCommand("dig", "+short", "TXT", name)
	if err != nil {
		return ""
	}
	for _, line := range strings.Split(out, "\n") {
		// Remove surrounding quotes and concat continuation chunks "...""...".
		s := strings.TrimSpace(line)
		if s == "" {
			continue
		}
		// dig wraps each chunk in quotes: "v=DMARC1; p=quarantine;"
		s = strings.ReplaceAll(s, `" "`, "")
		s = strings.Trim(s, `"`)
		if strings.HasPrefix(s, prefix) {
			return s
		}
	}
	return ""
}

func handleDKIMRegenerate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req struct {
			Domain   string `json:"domain"`
			Selector string `json:"selector"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON")
			return
		}
		req.Domain = strings.TrimSpace(req.Domain)
		if req.Domain == "" {
			writeError(w, http.StatusBadRequest, "domain required")
			return
		}
		if req.Selector == "" {
			req.Selector = "mail"
		}

		// Use rspamadm if available, else opendkim-genkey.
		if _, err := exec.LookPath("rspamadm"); err == nil {
			dir := "/var/lib/rspamd/dkim"
			if err := os.MkdirAll(dir, 0750); err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("mkdir %s: %s", dir, err))
				return
			}
			privPath := filepath.Join(dir, req.Domain+"."+req.Selector+".key")
			pubPath := filepath.Join(dir, req.Domain+"."+req.Selector+".pub")
			out, err := runCommand("rspamadm", "dkim_keygen", "-d", req.Domain, "-s", req.Selector, "-k", privPath)
			if err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("rspamadm dkim_keygen: %s — %s", err, out))
				return
			}
			// rspamadm prints the public TXT record to stdout — capture it.
			if err := os.WriteFile(pubPath, []byte(out), 0640); err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("write pub: %s", err))
				return
			}
			runCommand("chown", "_rspamd:_rspamd", privPath)
			runCommand("chmod", "0440", privPath)

			writeJSON(w, http.StatusOK, map[string]any{
				"status":     "ok",
				"domain":     req.Domain,
				"selector":   req.Selector,
				"public_key": strings.TrimSpace(out),
				"source":     "rspamd",
				"warning":    "DNS TXT record at " + req.Selector + "._domainkey." + req.Domain + " MUST be updated before this key is trusted.",
			})
			return
		}

		if _, err := exec.LookPath("opendkim-genkey"); err == nil {
			dir := "/etc/opendkim/keys/" + req.Domain
			if err := os.MkdirAll(dir, 0700); err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("mkdir: %s", err))
				return
			}
			out, err := runCommandIn(dir, "opendkim-genkey", "-s", req.Selector, "-d", req.Domain)
			if err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("opendkim-genkey: %s — %s", err, out))
				return
			}
			pub, _ := os.ReadFile(filepath.Join(dir, req.Selector+".txt"))
			runCommand("chown", "-R", "opendkim:opendkim", dir)

			writeJSON(w, http.StatusOK, map[string]any{
				"status":     "ok",
				"domain":     req.Domain,
				"selector":   req.Selector,
				"public_key": strings.TrimSpace(string(pub)),
				"source":     "opendkim",
				"warning":    "DNS TXT record at " + req.Selector + "._domainkey." + req.Domain + " MUST be updated before this key is trusted.",
			})
			return
		}

		writeError(w, http.StatusServiceUnavailable, "neither rspamadm nor opendkim-genkey is installed")
	}
}

// ── Logs ───────────────────────────────────────────────────────────────────

func handleMailLogsTail() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		lines, _ := strconv.Atoi(r.URL.Query().Get("lines"))
		if lines <= 0 {
			lines = 200
		}
		if lines > 5000 {
			lines = 5000
		}
		filter := r.URL.Query().Get("filter")
		logKey := r.URL.Query().Get("log")
		if logKey == "" {
			logKey = "mail"
		}

		text, source, err := readMailLog(logKey, lines, filter)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("log read: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"log":    text,
			"path":   source,
			"lines":  strings.Count(text, "\n"),
			"filter": filter,
		})
	}
}

func readMailLog(key string, n int, filter string) (string, string, error) {
	// Prefer journalctl when systemd-journal is the active log target.
	if _, err := exec.LookPath("journalctl"); err == nil {
		args := []string{"--no-pager", "-n", strconv.Itoa(n)}
		switch key {
		case "postfix":
			args = append(args, "-u", "postfix@-.service", "-u", "postfix.service")
		case "dovecot":
			args = append(args, "-u", "dovecot.service")
		case "rspamd":
			args = append(args, "-u", "rspamd.service")
		default:
			args = append(args, "-t", "postfix", "-t", "dovecot", "-t", "rspamd")
		}
		if out, err := runCommand("journalctl", args...); err == nil && out != "" {
			return applyLogFilter(out, filter), "journalctl:" + key, nil
		}
	}

	// Fall back to /var/log/mail.log.
	path := mailLogPath
	if key == "rspamd" {
		path = "/var/log/rspamd/rspamd.log"
	}
	if _, err := os.Stat(path); err != nil {
		return "", path, err
	}
	out, err := runCommand("tail", "-n", strconv.Itoa(n), path)
	if err != nil {
		return "", path, err
	}
	return applyLogFilter(out, filter), path, nil
}

func applyLogFilter(text, filter string) string {
	if filter == "" {
		return text
	}
	var keep []string
	for _, line := range strings.Split(text, "\n") {
		if strings.Contains(line, filter) {
			keep = append(keep, line)
		}
	}
	return strings.Join(keep, "\n")
}

// ── Transport ──────────────────────────────────────────────────────────────

func handleTransportList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		entries, err := readTransportFile(transportMapsPath)
		if err != nil && !os.IsNotExist(err) {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("read transport: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"entries": entries,
			"count":   len(entries),
			"path":    transportMapsPath,
		})
	}
}

func handleTransportAdd() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req struct {
			Domain string `json:"domain"`
			Rule   string `json:"rule"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON")
			return
		}
		req.Domain = strings.TrimSpace(req.Domain)
		req.Rule = strings.TrimSpace(req.Rule)
		if req.Domain == "" || req.Rule == "" {
			writeError(w, http.StatusBadRequest, "domain and rule required")
			return
		}

		entries, _ := readTransportFile(transportMapsPath)
		// Replace if exists.
		found := false
		for i, e := range entries {
			if e.Domain == req.Domain {
				entries[i].Rule = req.Rule
				found = true
				break
			}
		}
		if !found {
			entries = append(entries, TransportEntry{Domain: req.Domain, Rule: req.Rule})
		}
		if err := writeTransportFile(transportMapsPath, entries); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("write transport: %s", err))
			return
		}
		if _, err := runCommand("postmap", transportMapsPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("postmap failed: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"status": "ok", "domain": req.Domain, "rule": req.Rule})
	}
}

func handleTransportDelete() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		domain := r.URL.Query().Get("domain")
		if domain == "" {
			writeError(w, http.StatusBadRequest, "domain required")
			return
		}
		entries, err := readTransportFile(transportMapsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("read transport: %s", err))
			return
		}
		kept := make([]TransportEntry, 0, len(entries))
		removed := 0
		for _, e := range entries {
			if e.Domain == domain {
				removed++
				continue
			}
			kept = append(kept, e)
		}
		if removed == 0 {
			writeError(w, http.StatusNotFound, "domain not in transport map")
			return
		}
		if err := writeTransportFile(transportMapsPath, kept); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("write transport: %s", err))
			return
		}
		if _, err := runCommand("postmap", transportMapsPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("postmap failed: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"status": "ok", "removed": removed})
	}
}

func readTransportFile(path string) ([]TransportEntry, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	out := make([]TransportEntry, 0)
	for _, line := range strings.Split(string(data), "\n") {
		s := strings.TrimSpace(line)
		if s == "" || strings.HasPrefix(s, "#") {
			continue
		}
		fields := strings.Fields(s)
		if len(fields) < 2 {
			continue
		}
		out = append(out, TransportEntry{Domain: fields[0], Rule: strings.Join(fields[1:], " ")})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Domain < out[j].Domain })
	return out, nil
}

func writeTransportFile(path string, entries []TransportEntry) error {
	var buf strings.Builder
	for _, e := range entries {
		buf.WriteString(e.Domain + "\t" + e.Rule + "\n")
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, []byte(buf.String()), 0644); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

// ── Relay (postconf-driven) ────────────────────────────────────────────────

var relayAllowedKeys = map[string]bool{
	"mynetworks":               true,
	"relay_domains":            true,
	"relayhost":                true,
	"smtpd_relay_restrictions": true,
}

func handleRelayGet() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out := map[string]any{}
		for k := range relayAllowedKeys {
			out[k] = postconfGet(k)
		}
		writeJSON(w, http.StatusOK, out)
	}
}

func handleRelaySet() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req struct {
			Key   string `json:"key"`
			Value string `json:"value"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON")
			return
		}
		req.Key = strings.TrimSpace(req.Key)
		if !relayAllowedKeys[req.Key] {
			writeError(w, http.StatusBadRequest, fmt.Sprintf("key not editable: %s", req.Key))
			return
		}
		// Reject obviously dangerous chars.
		if strings.ContainsAny(req.Value, "\n\r") {
			writeError(w, http.StatusBadRequest, "value contains newline")
			return
		}
		out, err := runCommand("postconf", "-e", req.Key+"="+req.Value)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("postconf failed: %s — %s", err, out))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"status":  "ok",
			"key":     req.Key,
			"value":   postconfGet(req.Key),
			"warning": "Postfix reload required for change to take effect.",
		})
	}
}

func postconfGet(key string) string {
	out, err := runCommand("postconf", "-h", key)
	if err != nil {
		return ""
	}
	return strings.TrimSpace(out)
}

// ── Spam / Rspamd ──────────────────────────────────────────────────────────

func handleSpamStat() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		if _, err := exec.LookPath("rspamc"); err != nil {
			writeError(w, http.StatusServiceUnavailable, "rspamc not installed")
			return
		}
		// `rspamc stat` queries the running rspamd controller and prints key/value lines.
		out, err := runCommand("rspamc", "stat")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("rspamc stat: %s — %s", err, out))
			return
		}
		stats := map[string]any{}
		for _, line := range strings.Split(out, "\n") {
			line = strings.TrimSpace(line)
			if line == "" || strings.HasPrefix(line, "#") || strings.HasPrefix(line, "Results for") {
				continue
			}
			if idx := strings.Index(line, ":"); idx > 0 {
				k := strings.TrimSpace(line[:idx])
				v := strings.TrimSpace(line[idx+1:])
				stats[k] = v
				// Pull common fields out for the stat cards.
				switch k {
				case "Messages scanned":
					stats["scanned"] = v
				case "Messages with action reject":
					stats["rejected"] = v
				}
			}
		}
		stats["raw"] = strings.TrimSpace(out)
		writeJSON(w, http.StatusOK, stats)
	}
}

func handleSpamHistory() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Rspamd controller exposes /history JSON via HTTP on 127.0.0.1:11334.
		client := &http.Client{Timeout: 5 * time.Second}
		resp, err := client.Get("http://127.0.0.1:11334/history")
		if err != nil {
			writeError(w, http.StatusServiceUnavailable, fmt.Sprintf("rspamd controller unreachable on 11334: %s", err))
			return
		}
		defer resp.Body.Close()
		if resp.StatusCode != 200 {
			writeError(w, resp.StatusCode, fmt.Sprintf("rspamd controller returned HTTP %d (auth password may be required)", resp.StatusCode))
			return
		}
		var parsed any
		if err := json.NewDecoder(resp.Body).Decode(&parsed); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("decode history: %s", err))
			return
		}
		// rspamd returns either {"rows":[...]} or [...] depending on version.
		if obj, ok := parsed.(map[string]any); ok {
			writeJSON(w, http.StatusOK, obj)
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"rows": parsed})
	}
}

// ── Mailbox password reset ─────────────────────────────────────────────────

func handleMailboxPassword() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req struct {
			Email    string `json:"email"`
			Password string `json:"password"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON")
			return
		}
		req.Email = strings.TrimSpace(req.Email)
		if req.Email == "" || req.Password == "" {
			writeError(w, http.StatusBadRequest, "email and password required")
			return
		}
		emailRe := regexp.MustCompile(`^[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}$`)
		if !emailRe.MatchString(req.Email) {
			writeError(w, http.StatusBadRequest, "invalid email format")
			return
		}

		hashOut, err := runCommand("doveadm", "pw", "-s", "ARGON2ID", "-p", req.Password)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("doveadm pw: %s", err))
			return
		}
		newHash := strings.TrimSpace(hashOut)

		data, err := os.ReadFile(dovecotUsersPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("read users: %s", err))
			return
		}
		updated := false
		var buf strings.Builder
		scanner := bufio.NewScanner(strings.NewReader(string(data)))
		for scanner.Scan() {
			line := scanner.Text()
			parts := strings.SplitN(strings.TrimSpace(line), ":", 2)
			if len(parts) >= 1 && strings.TrimSpace(parts[0]) == req.Email {
				buf.WriteString(req.Email + ":" + newHash + "::::\n")
				updated = true
				continue
			}
			buf.WriteString(line + "\n")
		}
		if !updated {
			writeError(w, http.StatusNotFound, "mailbox not found in dovecot users file")
			return
		}
		tmp := dovecotUsersPath + ".tmp"
		if err := os.WriteFile(tmp, []byte(buf.String()), 0640); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("write users: %s", err))
			return
		}
		if err := os.Rename(tmp, dovecotUsersPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("rename users: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"status": "ok", "email": req.Email, "ts": time.Now().UTC().Format(time.RFC3339)})
	}
}

// runCommandIn runs a command in a specific working directory.
func runCommandIn(dir, name string, args ...string) (string, error) {
	cmd := exec.Command(name, args...)
	cmd.Dir = dir
	out, err := cmd.CombinedOutput()
	return string(out), err
}
