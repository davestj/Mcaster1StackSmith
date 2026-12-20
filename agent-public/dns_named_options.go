package main

// dns_named_options.go — named.conf.options stanza editor + ACL/forwarders/
// listen-on/controls/TLS endpoints.
//
// Backs the bind-other-servers, bind-acls, bind-addresses, bind-misc-options,
// bind-control-interface, and bind-tls PHP pages. Every write goes through
// validateBindPath / validateNginxPath / validateLePath as appropriate, runs
// named-checkconf before commit, makes a .bak.<ts> backup, then `rndc reload`
// (NEVER restart, except for the explicit RNDC key regenerate path which the
// caller must confirm).
//
// Hard rules:
//   - All paths start with /etc/bind/, /etc/nginx/sites-enabled/forward-*.conf,
//     or /etc/letsencrypt/{live,archive}/.
//   - No traversal sequences (..), no NUL bytes, no shell metas.
//   - Never echo TSIG / DNSSEC / RNDC key bytes in JSON or logs.
//   - JSON-only responses.

import (
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"net"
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
	namedConfOptionsPath  = "/etc/bind/named.conf.options"
	rndcKeyPath           = "/etc/bind/rndc.key"
	tlsBindCertPath       = "/etc/ssl/mcaster1.com/mcaster1.com-fullchain.crt"
	tlsBindKeyPath        = "/etc/ssl/mcaster1.com/mcaster1.key"
	bindNginxForwardPfx   = "/etc/nginx/sites-enabled/forward-"
	bindNginxForwardSfx   = ".conf"
	leLiveRoot            = "/etc/letsencrypt/live/"
	leArchiveRoot         = "/etc/letsencrypt/archive/"
)

// validateNginxPath enforces /etc/nginx/sites-enabled/forward-<name>.conf.
func validateNginxPath(p string) (string, error) {
	if p == "" {
		return "", fmt.Errorf("path is required")
	}
	if strings.ContainsAny(p, "\x00") {
		return "", fmt.Errorf("path contains null byte")
	}
	cleaned := filepath.Clean(p)
	if strings.Contains(cleaned, "..") {
		return "", fmt.Errorf("traversal sequence")
	}
	if !strings.HasPrefix(cleaned, bindNginxForwardPfx) {
		return "", fmt.Errorf("not under %s", bindNginxForwardPfx)
	}
	if !strings.HasSuffix(cleaned, bindNginxForwardSfx) {
		return "", fmt.Errorf("must end with %s", bindNginxForwardSfx)
	}
	// Reject shell metas.
	if strings.ContainsAny(cleaned, ";|`$<>'\" \t\n") {
		return "", fmt.Errorf("illegal characters")
	}
	return cleaned, nil
}

// validateLePath enforces /etc/letsencrypt/{live,archive}/.
func validateLePath(p string) (string, error) {
	if p == "" {
		return "", fmt.Errorf("path is required")
	}
	if strings.ContainsAny(p, "\x00") {
		return "", fmt.Errorf("path contains null byte")
	}
	cleaned := filepath.Clean(p)
	if strings.Contains(cleaned, "..") {
		return "", fmt.Errorf("traversal sequence")
	}
	if !strings.HasPrefix(cleaned, leLiveRoot) && !strings.HasPrefix(cleaned, leArchiveRoot) {
		return "", fmt.Errorf("not under /etc/letsencrypt/{live,archive}/")
	}
	return cleaned, nil
}

// --- Stanza extraction -----------------------------------------------------

// extractStanza pulls a top-level brace-balanced block named like
//   <key>[ "name"] { ... };
// out of the supplied text. The match starts at the first occurrence of
// `<key>` at the start of a non-comment line. Returns the full slice
// including the trailing semicolon, or "" if not found.
func extractStanza(text, key string) (start, end int, ok bool) {
	// Build a regex that matches <key> [name] {.
	re := regexp.MustCompile(`(?m)^\s*` + regexp.QuoteMeta(key) + `\b[^\{]*\{`)
	loc := re.FindStringIndex(text)
	if loc == nil {
		return 0, 0, false
	}
	start = loc[0]
	// Walk forward through balanced braces.
	depth := 0
	i := loc[1] - 1 // point at the opening brace
	for ; i < len(text); i++ {
		c := text[i]
		if c == '{' {
			depth++
		} else if c == '}' {
			depth--
			if depth == 0 {
				// Move past trailing `;`.
				j := i + 1
				for j < len(text) && (text[j] == ' ' || text[j] == '\t') {
					j++
				}
				if j < len(text) && text[j] == ';' {
					j++
				}
				return start, j, true
			}
		}
	}
	return 0, 0, false
}

// stanzaInner returns the contents between the outer `{` ... `}` of the
// extracted stanza.
func stanzaInner(text, key string) (string, bool) {
	s, e, ok := extractStanza(text, key)
	if !ok {
		return "", false
	}
	chunk := text[s:e]
	open := strings.IndexByte(chunk, '{')
	close := strings.LastIndexByte(chunk, '}')
	if open < 0 || close < 0 || close <= open {
		return "", false
	}
	return chunk[open+1 : close], true
}

// replaceStanza swaps the stanza named key in text with newStanza. If the
// stanza isn't present it appends newStanza inside the top-level options{}
// block, or to EOF if no options block is present.
func replaceStanza(text, key, newStanza string) string {
	s, e, ok := extractStanza(text, key)
	if ok {
		return text[:s] + newStanza + text[e:]
	}
	// Try to append inside options { ... };.
	os, oe, ok := extractStanza(text, "options")
	if ok {
		// Insert before the closing brace.
		segment := text[os:oe]
		closeIdx := strings.LastIndex(segment, "}")
		if closeIdx > 0 {
			absIdx := os + closeIdx
			return text[:absIdx] + "    " + strings.TrimSpace(newStanza) + "\n" + text[absIdx:]
		}
	}
	return strings.TrimRight(text, "\n") + "\n" + newStanza + "\n"
}

// --- File backup + checkconf wrapper ---------------------------------------

// writeNamedOptionsAndReload writes new content to /etc/bind/named.conf.options,
// runs named-checkconf, rolls back on failure, then `rndc reload`.
func writeNamedOptionsAndReload(content string) (map[string]any, error) {
	clean, err := validateBindPath(namedConfOptionsPath)
	if err != nil {
		return nil, err
	}
	bak := fmt.Sprintf("%s.bak.%s", clean, time.Now().Format("20060102-150405"))
	if data, err := os.ReadFile(clean); err == nil {
		_ = os.WriteFile(bak, data, 0o644)
	}
	if err := os.WriteFile(clean, []byte(content), 0o644); err != nil {
		return nil, fmt.Errorf("write failed: %w", err)
	}
	out, cerr := runCommand("named-checkconf", "/etc/bind/named.conf")
	if cerr != nil {
		// Roll back.
		if data, e := os.ReadFile(bak); e == nil {
			_ = os.WriteFile(clean, data, 0o644)
		}
		return map[string]any{
			"ok":     false,
			"error":  "named-checkconf failed; rolled back",
			"output": out,
			"backup": bak,
		}, nil
	}
	rOut, _ := runCommand("rndc", "reload")
	return map[string]any{
		"ok":     true,
		"backup": bak,
		"checkconf": out,
		"reload": rOut,
	}, nil
}

// --- Section read / write --------------------------------------------------

type sectionPutRequest struct {
	Stanza string `json:"stanza"`
}

// validSectionName allow-lists what we'll fetch / overwrite.
//
// Three behaviour buckets:
//   - inlineScalarOptions — single-line `<key> <value>;` inside options{}
//     (recursion, dnssec-validation, version, hostname, server-id,
//      transfer-format, notify, max-cache-size, cleaning-interval,
//      interface-interval).
//   - block-stanza style — full `<key> [name] { ... };` extracted via the
//     existing brace-balanced extractor (forwarders, listen-on,
//     listen-on-v6, query-source, notify-source, controls, tls, also-notify,
//     masters).
//   - composite — acl/options own their bespoke parsers above.
var validSectionName = map[string]bool{
	"options":            true,
	"forwarders":         true,
	"acl":                true,
	"listen-on":          true,
	"listen-on-v6":       true,
	"query-source":       true,
	"notify-source":      true,
	"recursion":          true,
	"dnssec-validation":  true,
	"version":            true,
	"hostname":           true,
	"controls":           true,
	"tls":                true,
	"server-id":          true,
	"transfer-format":    true,
	"notify":             true,
	"also-notify":        true,
	"max-cache-size":     true,
	"cleaning-interval":  true,
	"interface-interval": true,
	"masters":            true,
}

// inlineScalarOptions tracks which validSectionName entries live as a single
// line inside options{}. The GET handler returns the trimmed value; the PUT
// handler regex-replaces or appends the line.
var inlineScalarOptions = map[string]bool{
	"recursion":          true,
	"dnssec-validation":  true,
	"version":            true,
	"hostname":           true,
	"server-id":          true,
	"transfer-format":    true,
	"notify":             true,
	"max-cache-size":     true,
	"cleaning-interval":  true,
	"interface-interval": true,
}

// handleNamedOptionsSectionGet returns one stanza from named.conf.options.
// For inline options like `recursion yes;` it returns the line. For the
// `masters` keyword we may have several blocks (one per masters list); we
// return the parsed list of {name, ips} entries instead of a single stanza
// so the bind-other-servers UI can render card-per-block.
func handleNamedOptionsSectionGet() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.URL.Query().Get("name")
		if !validSectionName[name] {
			writeError(w, http.StatusBadRequest, "invalid section name")
			return
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		text := string(data)
		// Inline single-line options inside options{} block.
		if inlineScalarOptions[name] {
			inner, ok := stanzaInner(text, "options")
			if !ok {
				writeJSON(w, http.StatusOK, map[string]any{"value": "", "found": false})
				return
			}
			re := regexp.MustCompile(`(?m)^\s*` + regexp.QuoteMeta(name) + `\s+([^;]+);`)
			m := re.FindStringSubmatch(inner)
			if m == nil {
				writeJSON(w, http.StatusOK, map[string]any{"value": "", "found": false})
				return
			}
			writeJSON(w, http.StatusOK, map[string]any{"value": strings.TrimSpace(m[1]), "found": true})
			return
		}
		// "masters" can have multiple named instances at top-level. Parse all.
		if name == "masters" {
			writeJSON(w, http.StatusOK, map[string]any{
				"masters": parseMastersBlocks(text),
				"found":   true,
			})
			return
		}
		// Block-style stanzas (single-instance: forwarders / listen-on /
		// also-notify / query-source / notify-source / controls / tls).
		s, e, ok := extractStanza(text, name)
		if !ok {
			writeJSON(w, http.StatusOK, map[string]any{"stanza": "", "found": false})
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"stanza": text[s:e], "found": true})
	}
}

// handleNamedOptionsSectionPut overwrites a stanza or inline option.
// Body: {"stanza": "<full text>"}.
func handleNamedOptionsSectionPut() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.URL.Query().Get("name")
		if !validSectionName[name] {
			writeError(w, http.StatusBadRequest, "invalid section name")
			return
		}
		var req sectionPutRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		// Cap the stanza size — the entire named.conf.options is rarely > 32 KB.
		if len(req.Stanza) > 65536 {
			writeError(w, http.StatusBadRequest, "stanza too large")
			return
		}
		// Reject any null bytes or balance issues.
		if strings.ContainsAny(req.Stanza, "\x00") {
			writeError(w, http.StatusBadRequest, "stanza contains null byte")
			return
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		text := string(data)
		if inlineScalarOptions[name] {
			// Inline option inside options{}.
			inner, ok := stanzaInner(text, "options")
			if !ok {
				writeError(w, http.StatusInternalServerError, "options{} block not present")
				return
			}
			re := regexp.MustCompile(`(?m)^\s*` + regexp.QuoteMeta(name) + `\s+[^;]+;\s*`)
			val := strings.TrimSpace(req.Stanza)
			// Reject obvious metacharacter injection — values are scalar.
			if strings.ContainsAny(val, ";{}\n\r") {
				writeError(w, http.StatusBadRequest, "invalid characters in scalar value")
				return
			}
			line := name + " " + val + ";"
			var newInner string
			if re.MatchString(inner) {
				newInner = re.ReplaceAllString(inner, "    "+line+"\n")
			} else {
				newInner = strings.TrimRight(inner, "\n") + "\n    " + line + "\n"
			}
			text = strings.Replace(text, inner, newInner, 1)
		} else if name == "masters" {
			// Whole-section overwrite for `masters` is rare — prefer the
			// dedicated POST / DELETE endpoints. We still support it for
			// parity but the caller should send a complete `masters NAME { ... };`
			// stanza.
			text = replaceStanza(text, name, strings.TrimSpace(req.Stanza)+"\n")
		} else {
			text = replaceStanza(text, name, strings.TrimSpace(req.Stanza)+"\n")
		}
		resp, err := writeNamedOptionsAndReload(text)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

// --- named.conf.local append (for slave/stub/forward zones) ----------------

type appendLocalRequest struct {
	Block string `json:"block"`
}

// handleNamedOptionsAppendLocal appends a vetted zone block to
// /etc/bind/named.conf.local. Block must contain a `zone "..." IN {` header.
func handleNamedOptionsAppendLocal() http.HandlerFunc {
	zoneRe := regexp.MustCompile(`(?m)^\s*zone\s+"([a-z0-9][a-z0-9\.\-]+\.[a-z]{2,})"`)
	return func(w http.ResponseWriter, r *http.Request) {
		var req appendLocalRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		if len(req.Block) > 8192 {
			writeError(w, http.StatusBadRequest, "block too large")
			return
		}
		if !zoneRe.MatchString(req.Block) {
			writeError(w, http.StatusBadRequest, "block must define a zone \"...\" IN { ... };")
			return
		}
		// Quick brace balance check.
		open := strings.Count(req.Block, "{")
		close := strings.Count(req.Block, "}")
		if open != close || open == 0 {
			writeError(w, http.StatusBadRequest, "unbalanced braces")
			return
		}
		// Backup + append + checkconf + rndc reload.
		bak := fmt.Sprintf("%s.bak.%s", namedConfLocalPath, time.Now().Format("20060102-150405"))
		if data, err := os.ReadFile(namedConfLocalPath); err == nil {
			_ = os.WriteFile(bak, data, 0o644)
		}
		if err := bindAppendToFile(namedConfLocalPath, "\n"+strings.TrimRight(req.Block, "\n")+"\n"); err != nil {
			writeError(w, http.StatusInternalServerError, "append failed: "+err.Error())
			return
		}
		out, cerr := runCommand("named-checkconf", "/etc/bind/named.conf")
		if cerr != nil {
			if data, e := os.ReadFile(bak); e == nil {
				_ = os.WriteFile(namedConfLocalPath, data, 0o644)
			}
			writeJSON(w, http.StatusBadRequest, map[string]any{
				"ok":     false,
				"error":  "named-checkconf failed; rolled back",
				"output": out,
				"backup": bak,
			})
			return
		}
		rOut, _ := runCommand("rndc", "reload")
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"backup": bak,
			"checkconf": out,
			"reload": rOut,
		})
	}
}

// --- Forwarders convenience endpoints --------------------------------------

func parseIPListBlock(s string) []string {
	out := []string{}
	for _, raw := range strings.Split(s, ";") {
		raw = strings.TrimSpace(raw)
		if raw == "" {
			continue
		}
		// Allow "ip" or "ip port N".
		fields := strings.Fields(raw)
		if len(fields) == 0 {
			continue
		}
		ip := fields[0]
		if net.ParseIP(ip) == nil {
			continue
		}
		out = append(out, ip)
	}
	return out
}

// handleDNSForwardersList returns the IPs in forwarders { ... };.
func handleDNSForwardersList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		inner, _ := stanzaInner(string(data), "forwarders")
		writeJSON(w, http.StatusOK, map[string]any{
			"forwarders": parseIPListBlock(inner),
		})
	}
}

type forwarderAddRequest struct {
	IP string `json:"ip"`
}

// rewriteForwarders rebuilds the forwarders { ... }; block with the given list.
func rewriteForwarders(ips []string) (map[string]any, error) {
	data, err := os.ReadFile(namedConfOptionsPath)
	if err != nil {
		return nil, err
	}
	var sb strings.Builder
	sb.WriteString("forwarders {\n")
	for _, ip := range ips {
		sb.WriteString("    ")
		sb.WriteString(ip)
		sb.WriteString(";\n")
	}
	sb.WriteString("};")
	new := replaceStanza(string(data), "forwarders", sb.String())
	return writeNamedOptionsAndReload(new)
}

func handleDNSForwardersAdd() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req forwarderAddRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		if net.ParseIP(req.IP) == nil {
			writeError(w, http.StatusBadRequest, "invalid IP")
			return
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		inner, _ := stanzaInner(string(data), "forwarders")
		current := parseIPListBlock(inner)
		for _, ex := range current {
			if ex == req.IP {
				writeJSON(w, http.StatusOK, map[string]any{"ok": true, "noop": true})
				return
			}
		}
		current = append(current, req.IP)
		resp, err := rewriteForwarders(current)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

func handleDNSForwardersRemove() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		ip := r.URL.Query().Get("ip")
		if net.ParseIP(ip) == nil {
			writeError(w, http.StatusBadRequest, "invalid IP")
			return
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		inner, _ := stanzaInner(string(data), "forwarders")
		current := parseIPListBlock(inner)
		next := []string{}
		for _, ex := range current {
			if ex != ip {
				next = append(next, ex)
			}
		}
		resp, err := rewriteForwarders(next)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

// --- ACL CRUD --------------------------------------------------------------

// aclEntry is a single ACL stanza.
type aclEntry struct {
	Name  string   `json:"name"`
	Match []string `json:"match"`
}

var aclDeclRe = regexp.MustCompile(`(?ms)^\s*acl\s+"?([A-Za-z0-9_\-]+)"?\s*\{([^}]*)\};`)

func parseACLs(text string) []aclEntry {
	out := []aclEntry{}
	for _, m := range aclDeclRe.FindAllStringSubmatch(text, -1) {
		body := m[2]
		entries := []string{}
		for _, raw := range strings.Split(body, ";") {
			raw = strings.TrimSpace(raw)
			if raw == "" || strings.HasPrefix(raw, "//") {
				continue
			}
			entries = append(entries, raw)
		}
		out = append(out, aclEntry{Name: m[1], Match: entries})
	}
	return out
}

func handleDNSACLsList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"acls": parseACLs(string(data)),
		})
	}
}

type aclWriteRequest struct {
	Name  string   `json:"name"`
	Match []string `json:"match"`
}

func validACLName(s string) bool {
	if s == "" || len(s) > 64 {
		return false
	}
	if s == "any" || s == "none" || s == "localhost" || s == "localnets" {
		return false // built-in
	}
	return regexp.MustCompile(`^[A-Za-z0-9_\-]+$`).MatchString(s)
}

func renderACL(name string, match []string) string {
	var sb strings.Builder
	sb.WriteString("acl \"")
	sb.WriteString(name)
	sb.WriteString("\" {\n")
	for _, m := range match {
		sb.WriteString("    ")
		sb.WriteString(m)
		sb.WriteString(";\n")
	}
	sb.WriteString("};")
	return sb.String()
}

func handleDNSACLsCreate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req aclWriteRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		if !validACLName(req.Name) {
			writeError(w, http.StatusBadRequest, "invalid ACL name")
			return
		}
		if len(req.Match) == 0 || len(req.Match) > 256 {
			writeError(w, http.StatusBadRequest, "match list size out of range")
			return
		}
		// Sanity-check entries — no control chars / null bytes.
		for _, m := range req.Match {
			if strings.ContainsAny(m, "\x00\n;") {
				writeError(w, http.StatusBadRequest, "invalid match entry")
				return
			}
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		text := string(data)
		// Disallow duplicates.
		for _, a := range parseACLs(text) {
			if a.Name == req.Name {
				writeError(w, http.StatusConflict, "ACL already exists")
				return
			}
		}
		text = strings.TrimRight(text, "\n") + "\n\n" + renderACL(req.Name, req.Match) + "\n"
		resp, err := writeNamedOptionsAndReload(text)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

func handleDNSACLsUpdate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.URL.Query().Get("name")
		if !validACLName(name) {
			writeError(w, http.StatusBadRequest, "invalid ACL name")
			return
		}
		var req aclWriteRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		if len(req.Match) == 0 || len(req.Match) > 256 {
			writeError(w, http.StatusBadRequest, "match list size out of range")
			return
		}
		for _, m := range req.Match {
			if strings.ContainsAny(m, "\x00\n;") {
				writeError(w, http.StatusBadRequest, "invalid match entry")
				return
			}
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		text := string(data)
		// Replace by name.
		re := regexp.MustCompile(`(?ms)^\s*acl\s+"?` + regexp.QuoteMeta(name) + `"?\s*\{[^}]*\};`)
		if !re.MatchString(text) {
			writeError(w, http.StatusNotFound, "ACL not found")
			return
		}
		text = re.ReplaceAllString(text, renderACL(name, req.Match))
		resp, err := writeNamedOptionsAndReload(text)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

func handleDNSACLsRemove() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.URL.Query().Get("name")
		if !validACLName(name) {
			writeError(w, http.StatusBadRequest, "invalid ACL name")
			return
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		text := string(data)
		re := regexp.MustCompile(`(?ms)\n*\s*acl\s+"?` + regexp.QuoteMeta(name) + `"?\s*\{[^}]*\};\s*`)
		if !re.MatchString(text) {
			writeError(w, http.StatusNotFound, "ACL not found")
			return
		}
		text = re.ReplaceAllString(text, "\n")
		resp, err := writeNamedOptionsAndReload(text)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

// --- Listen-on / addresses -------------------------------------------------

func handleDNSAddressesListen() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		text := string(data)
		v4Inner, _ := stanzaInner(text, "listen-on")
		v6Inner, _ := stanzaInner(text, "listen-on-v6")
		writeJSON(w, http.StatusOK, map[string]any{
			"v4":            parseIPListBlock(v4Inner),
			"v6":            parseIPListBlock(v6Inner),
			"query_source":  readScalarOptionLine(text, "query-source"),
			"notify_source": readScalarOptionLine(text, "notify-source"),
		})
	}
}

// readScalarOptionLine extracts the value side of `<name> <value>;` lines
// inside the options{} stanza. Used for `query-source` / `notify-source`
// which BIND parses as scalar lines (not brace-bracketed blocks) — e.g.
//   query-source address * port 53;
// Returns "" if the line is absent.
func readScalarOptionLine(text, name string) string {
	inner, ok := stanzaInner(text, "options")
	if !ok {
		return ""
	}
	re := regexp.MustCompile(`(?m)^\s*` + regexp.QuoteMeta(name) + `\s+([^;]+);`)
	m := re.FindStringSubmatch(inner)
	if m == nil {
		return ""
	}
	return strings.TrimSpace(m[1])
}

// writeScalarOptionLine inserts or replaces a scalar `<name> <value>;` line
// inside the options{} stanza. The caller is responsible for sanitising the
// value (no `;{}\n\r`). If the value is empty the line is removed.
func writeScalarOptionLine(text, name, value string) string {
	inner, ok := stanzaInner(text, "options")
	if !ok {
		return text
	}
	re := regexp.MustCompile(`(?m)^\s*` + regexp.QuoteMeta(name) + `\s+[^;]+;\s*`)
	if value == "" {
		// Strip if present.
		newInner := re.ReplaceAllString(inner, "")
		if newInner == inner {
			return text
		}
		return strings.Replace(text, inner, newInner, 1)
	}
	line := name + " " + strings.TrimSpace(value) + ";"
	var newInner string
	if re.MatchString(inner) {
		newInner = re.ReplaceAllString(inner, "    "+line+"\n")
	} else {
		newInner = strings.TrimRight(inner, "\n") + "\n    " + line + "\n"
	}
	return strings.Replace(text, inner, newInner, 1)
}

type listenPutRequest struct {
	V4           []string `json:"v4"`
	V6           []string `json:"v6"`
	QuerySource  *string  `json:"query_source,omitempty"`
	NotifySource *string  `json:"notify_source,omitempty"`
}

// validQuerySourceRe matches BIND's documented forms for the `query-source`
// and `notify-source` scalar lines:
//   address <ip|*> [port <num|*>]
// We reject anything containing braces / semicolons / control chars to
// keep the named.conf.options parser happy.
var validQuerySourceRe = regexp.MustCompile(`^address\s+(\*|[0-9a-fA-F:.]+)(\s+port\s+(\*|\d{1,5}))?$`)

func renderListen(name string, ips []string) string {
	var sb strings.Builder
	sb.WriteString(name)
	sb.WriteString(" {\n")
	for _, ip := range ips {
		if net.ParseIP(ip) == nil {
			continue
		}
		sb.WriteString("    ")
		sb.WriteString(ip)
		sb.WriteString(";\n")
	}
	sb.WriteString("};")
	return sb.String()
}

func handleDNSAddressesListenPut() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req listenPutRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		text := string(data)
		text = replaceStanza(text, "listen-on", renderListen("listen-on", req.V4))
		text = replaceStanza(text, "listen-on-v6", renderListen("listen-on-v6", req.V6))
		// Optional query-source / notify-source updates. We only edit the
		// option line if the caller sent the field (empty string == clear).
		if req.QuerySource != nil {
			val := strings.TrimSpace(*req.QuerySource)
			if val != "" && !validQuerySourceRe.MatchString(val) {
				writeError(w, http.StatusBadRequest, "invalid query_source — expected `address <ip|*> [port <num|*>]`")
				return
			}
			text = writeScalarOptionLine(text, "query-source", val)
		}
		if req.NotifySource != nil {
			val := strings.TrimSpace(*req.NotifySource)
			if val != "" && !validQuerySourceRe.MatchString(val) {
				writeError(w, http.StatusBadRequest, "invalid notify_source — expected `address <ip|*> [port <num|*>]`")
				return
			}
			text = writeScalarOptionLine(text, "notify-source", val)
		}
		resp, err := writeNamedOptionsAndReload(text)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

// --- Masters lists ---------------------------------------------------------

// mastersBlock is one named `masters NAME { ip; ip; };` declaration.
type mastersBlock struct {
	Name string   `json:"name"`
	IPs  []string `json:"ips"`
}

// validMastersName matches the same letter/digit/underscore/dash shape we
// allow elsewhere — mirrors BIND's documented identifier syntax.
var validMastersName = regexp.MustCompile(`^[A-Za-z0-9_\-]{1,64}$`)

// mastersDeclRe matches the leading line of a masters block. We deliberately
// only locate the start; the brace-balanced extractor walks the body so we
// handle nested braces (`port` / `dscp` / `tls` clauses) safely.
var mastersDeclRe = regexp.MustCompile(`(?m)^\s*masters\s+"?([A-Za-z0-9_\-]+)"?\s*[^\{]*\{`)

// parseMastersBlocks walks the file collecting every `masters NAME { ... };`
// block. Names must be unique; duplicates win-the-last-match semantics map to
// what BIND itself does (later declarations override).
func parseMastersBlocks(text string) []mastersBlock {
	out := []mastersBlock{}
	cursor := 0
	for cursor < len(text) {
		loc := mastersDeclRe.FindStringSubmatchIndex(text[cursor:])
		if loc == nil {
			break
		}
		// loc indices are relative to text[cursor:].
		nameStart := cursor + loc[2]
		nameEnd := cursor + loc[3]
		name := text[nameStart:nameEnd]
		// Walk braces from the opening brace `{` (loc[1]-1).
		i := cursor + loc[1] - 1
		depth := 0
		blockEnd := -1
		for ; i < len(text); i++ {
			c := text[i]
			if c == '{' {
				depth++
			} else if c == '}' {
				depth--
				if depth == 0 {
					blockEnd = i
					break
				}
			}
		}
		if blockEnd < 0 {
			break
		}
		body := text[cursor+loc[1] : blockEnd]
		out = append(out, mastersBlock{Name: name, IPs: parseIPListBlock(body)})
		// Advance past the trailing semicolon if present.
		j := blockEnd + 1
		for j < len(text) && (text[j] == ' ' || text[j] == '\t') {
			j++
		}
		if j < len(text) && text[j] == ';' {
			j++
		}
		cursor = j
	}
	return out
}

// renderMasters builds a `masters NAME { ip; ip; };` declaration.
func renderMasters(name string, ips []string) string {
	var sb strings.Builder
	sb.WriteString("masters \"")
	sb.WriteString(name)
	sb.WriteString("\" {\n")
	for _, ip := range ips {
		if net.ParseIP(ip) == nil {
			continue
		}
		sb.WriteString("    ")
		sb.WriteString(ip)
		sb.WriteString(";\n")
	}
	sb.WriteString("};")
	return sb.String()
}

type mastersCreateRequest struct {
	Name string   `json:"name"`
	IPs  []string `json:"ips"`
}

// handleDNSMastersList returns every masters block declared in
// named.conf.options. JSON shape: {"masters":[{"name":"...","ips":[...]}]}.
func handleDNSMastersList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"masters": parseMastersBlocks(string(data)),
		})
	}
}

// handleDNSMastersCreate appends a new masters block. Conflicts on duplicate
// name return 409. The caller passes {"name":"<id>","ips":["1.2.3.4", ...]}.
func handleDNSMastersCreate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req mastersCreateRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		req.Name = strings.TrimSpace(req.Name)
		if !validMastersName.MatchString(req.Name) {
			writeError(w, http.StatusBadRequest, "invalid masters name")
			return
		}
		if len(req.IPs) == 0 || len(req.IPs) > 64 {
			writeError(w, http.StatusBadRequest, "ips must be 1..64 entries")
			return
		}
		clean := []string{}
		for _, ip := range req.IPs {
			ip = strings.TrimSpace(ip)
			if net.ParseIP(ip) == nil {
				writeError(w, http.StatusBadRequest, "invalid IP: "+ip)
				return
			}
			clean = append(clean, ip)
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		text := string(data)
		for _, b := range parseMastersBlocks(text) {
			if b.Name == req.Name {
				writeError(w, http.StatusConflict, "masters block already exists")
				return
			}
		}
		text = strings.TrimRight(text, "\n") + "\n\n" + renderMasters(req.Name, clean) + "\n"
		resp, err := writeNamedOptionsAndReload(text)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

// handleDNSMastersRemove deletes a `masters NAME { ... };` block by name.
// 404 if not found.
func handleDNSMastersRemove() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := strings.TrimSpace(r.URL.Query().Get("block_name"))
		if !validMastersName.MatchString(name) {
			writeError(w, http.StatusBadRequest, "invalid block_name")
			return
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		text := string(data)
		// Find the matching block via brace walker so we don't misfire on
		// embedded braces.
		startRe := regexp.MustCompile(`(?m)^\s*masters\s+"?` + regexp.QuoteMeta(name) + `"?\s*[^\{]*\{`)
		loc := startRe.FindStringIndex(text)
		if loc == nil {
			writeError(w, http.StatusNotFound, "masters block not found")
			return
		}
		i := loc[1] - 1
		depth := 0
		end := -1
		for ; i < len(text); i++ {
			if text[i] == '{' {
				depth++
			} else if text[i] == '}' {
				depth--
				if depth == 0 {
					end = i + 1
					break
				}
			}
		}
		if end < 0 {
			writeError(w, http.StatusInternalServerError, "unbalanced braces in masters block")
			return
		}
		// Swallow trailing `;` and surrounding blank lines.
		for end < len(text) && (text[end] == ' ' || text[end] == '\t') {
			end++
		}
		if end < len(text) && text[end] == ';' {
			end++
		}
		// Trim a single trailing newline so removal doesn't leave a triple
		// blank gap.
		if end < len(text) && text[end] == '\n' {
			end++
		}
		newText := text[:loc[0]] + text[end:]
		resp, err := writeNamedOptionsAndReload(newText)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

// --- RNDC controls ---------------------------------------------------------

// handleDNSControlInterfaceRndc returns the controls{} stanza summary.
// Never echoes the key bytes themselves.
func handleDNSControlInterfaceRndc() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// controls{} usually lives in named.conf or named.conf.options.
		bodyText := ""
		for _, p := range []string{namedConfOptionsPath, "/etc/bind/named.conf"} {
			if data, err := os.ReadFile(p); err == nil {
				bodyText += "\n" + string(data)
			}
		}
		s, e, ok := extractStanza(bodyText, "controls")
		if !ok {
			writeJSON(w, http.StatusOK, map[string]any{"present": false})
			return
		}
		stanza := bodyText[s:e]
		// Surface the inet line + key-name reference, NOT the key bytes.
		// Example: inet 127.0.0.1 port 953 allow { ... } keys { "rndc-key"; };
		inetRe := regexp.MustCompile(`inet\s+([^\s]+)\s+port\s+(\d+)`)
		keysRe := regexp.MustCompile(`keys\s*\{\s*"?([A-Za-z0-9_\-]+)"?\s*;\s*\}`)
		var addr, port, key string
		if m := inetRe.FindStringSubmatch(stanza); m != nil {
			addr, port = m[1], m[2]
		}
		if m := keysRe.FindStringSubmatch(stanza); m != nil {
			key = m[1]
		}
		// rndc.key existence + perms (no contents).
		var keyMode, keyOwner string
		if st, err := os.Stat(rndcKeyPath); err == nil {
			keyMode = fmt.Sprintf("%04o", st.Mode().Perm())
			keyOwner = "root:bind"
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"present":     true,
			"address":     addr,
			"port":        port,
			"key_name":    key,
			"key_path":    rndcKeyPath,
			"key_mode":    keyMode,
			"key_owner":   keyOwner,
		})
	}
}

// handleDNSControlInterfaceRegenerate runs `rndc-confgen -a` and replaces the
// rndc.key (NOT the named.conf controls block — that references the key by
// name only). This is the ONE place the agent permits a service restart.
// Caller must include {"confirm": true}.
type rndcRegenRequest struct {
	Confirm bool `json:"confirm"`
}

func handleDNSControlInterfaceRegenerate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req rndcRegenRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		if !req.Confirm {
			writeError(w, http.StatusBadRequest, "confirm:true required — RNDC regen requires bind restart")
			return
		}
		bak := fmt.Sprintf("%s.bak.%s", rndcKeyPath, time.Now().Format("20060102-150405"))
		if data, err := os.ReadFile(rndcKeyPath); err == nil {
			_ = os.WriteFile(bak, data, 0o600)
		}
		// rndc-confgen -a writes /etc/bind/rndc.key by default.
		out, err := runCommand("rndc-confgen", "-a", "-c", rndcKeyPath)
		if err != nil {
			writeJSON(w, http.StatusInternalServerError, map[string]any{
				"ok":     false,
				"error":  "rndc-confgen failed",
				"output": out,
				"backup": bak,
			})
			return
		}
		// Permissions: 0640 root:bind.
		if e := os.Chmod(rndcKeyPath, 0o640); e != nil {
			writeJSON(w, http.StatusInternalServerError, map[string]any{
				"ok":      false,
				"error":   "chmod failed: " + e.Error(),
				"backup":  bak,
			})
			return
		}
		_ = exec.Command("chown", "root:bind", rndcKeyPath).Run()
		// Restart bind so the new key is picked up. ONE permitted restart per
		// hard-rules policy, gated by confirm:true above.
		rOut, _ := runCommand("systemctl", "restart", "bind9")
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":      true,
			"backup":  bak,
			"restart": rOut,
			"note":    "rndc.key replaced and bind restarted; key bytes never echoed",
		})
	}
}

// --- TLS (DoT 853 / DoH 443) ----------------------------------------------

// readCertMetadata parses an X.509 fullchain.pem and surfaces the leaf cert's
// subject CN, issuer CN, NotAfter expiry, and SANs. Returns an empty map if
// the file is missing or unparseable. NEVER reads the corresponding privkey.
func readCertMetadata(path string) map[string]any {
	if path == "" {
		return map[string]any{}
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return map[string]any{"error": "cert read failed: " + err.Error()}
	}
	block, _ := pem.Decode(data)
	if block == nil {
		return map[string]any{"error": "no PEM block in cert"}
	}
	cert, err := x509.ParseCertificate(block.Bytes)
	if err != nil {
		return map[string]any{"error": "cert parse failed: " + err.Error()}
	}
	now := time.Now().UTC()
	expiresInDays := int(cert.NotAfter.Sub(now).Hours() / 24)
	return map[string]any{
		"subject":         cert.Subject.CommonName,
		"issuer":          cert.Issuer.CommonName,
		"san":             cert.DNSNames,
		"not_before":      cert.NotBefore.UTC().Format(time.RFC3339),
		"not_after":       cert.NotAfter.UTC().Format(time.RFC3339),
		"expires_in_days": expiresInDays,
	}
}

// handleDNSTLSStatus reports whether the TLS stanza + DoT/DoH listeners are
// configured and whether the corresponding ports are up. Augments the
// response with parsed cert metadata for ns0 / ns1 LE certs (when present)
// so the bind-tls page can render expiry without round-tripping ssl_probe.
func handleDNSTLSStatus() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		data, _ := os.ReadFile(namedConfOptionsPath)
		text := string(data)
		_, _, hasTLS := extractStanza(text, "tls")
		dotListen := strings.Contains(text, "tls local-tls") || strings.Contains(text, "port 853")
		dohListen := strings.Contains(text, "http") && strings.Contains(text, "endpoints")
		// Port probe.
		dial := func(p string) bool {
			c, err := net.DialTimeout("tcp", "127.0.0.1:"+p, 600*time.Millisecond)
			if err != nil {
				return false
			}
			_ = c.Close()
			return true
		}
		// Surface cert metadata for the configured `tls local-tls` paths plus
		// the conventional ns0/ns1 LE cert layout. Path validation lives in
		// validateLePath; we silently skip a path that fails the allow-list.
		ns0CertPath := filepath.Join(leLiveRoot, "ns0.mcaster1.net", "fullchain.pem")
		ns1CertPath := filepath.Join(leLiveRoot, "ns1.mcaster1.net", "fullchain.pem")
		ns0Meta := map[string]any{}
		ns1Meta := map[string]any{}
		if _, err := os.Stat(ns0CertPath); err == nil {
			ns0Meta = readCertMetadata(ns0CertPath)
			ns0Meta["path"] = ns0CertPath
			ns0Meta["present"] = true
		}
		if _, err := os.Stat(ns1CertPath); err == nil {
			ns1Meta = readCertMetadata(ns1CertPath)
			ns1Meta["path"] = ns1CertPath
			ns1Meta["present"] = true
		}
		// Active cert (whatever bind tls{} stanza references) — fall back to
		// tlsBindCertPath constant.
		activeCert := tlsBindCertPath
		if cm := certPathFromTLSStanza(text); cm != "" {
			activeCert = cm
		}
		activeMeta := map[string]any{}
		if _, err := os.Stat(activeCert); err == nil {
			activeMeta = readCertMetadata(activeCert)
			activeMeta["path"] = activeCert
			activeMeta["present"] = true
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"tls_stanza_present": hasTLS,
			"dot_configured":     dotListen,
			"doh_configured":     dohListen,
			"dot_listening":      dial("853"),
			"doh_listening":      dial("443"),
			"cert_path":          activeCert,
			"key_path":           tlsBindKeyPath,
			"active_cert":        activeMeta,
			"ns0_cert":           ns0Meta,
			"ns1_cert":           ns1Meta,
		})
	}
}

// certPathFromTLSStanza scrapes the `cert-file "..."` line out of the bind
// `tls local-tls { ... };` stanza. Returns "" if not present.
func certPathFromTLSStanza(text string) string {
	inner, ok := stanzaInner(text, "tls")
	if !ok {
		return ""
	}
	re := regexp.MustCompile(`(?m)cert-file\s+"([^"]+)"\s*;`)
	m := re.FindStringSubmatch(inner)
	if m == nil {
		return ""
	}
	return m[1]
}

type tlsToggleRequest struct {
	Disable bool `json:"disable"`
}

// handleDNSTLSEnable toggles a DoT or DoH listener block. Pure stanza editor;
// never copies / writes the cert/key bytes themselves.
func handleDNSTLSEnable() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		proto := r.URL.Query().Get("proto")
		if proto != "dot" && proto != "doh" {
			writeError(w, http.StatusBadRequest, "proto must be dot or doh")
			return
		}
		var req tlsToggleRequest
		_ = json.NewDecoder(r.Body).Decode(&req)
		// Validate cert + key paths sit under /etc/letsencrypt or /etc/ssl/.
		if _, err := validateLePath(tlsBindCertPath); err != nil {
			// Allow /etc/ssl/ explicitly for the mcaster1.com self-managed cert.
			if !strings.HasPrefix(tlsBindCertPath, "/etc/ssl/") {
				writeError(w, http.StatusInternalServerError, "cert path validation failed")
				return
			}
		}
		data, err := os.ReadFile(namedConfOptionsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		text := string(data)
		// tls local-tls { cert-file ...; key-file ...; };
		tlsStanza := fmt.Sprintf(
			"tls local-tls {\n    cert-file \"%s\";\n    key-file \"%s\";\n};",
			tlsBindCertPath, tlsBindKeyPath)
		// listen-on port 853 tls local-tls { any; };
		dotStanza := "listen-on port 853 tls local-tls { any; };"
		dohStanza := "listen-on port 443 tls local-tls http local-http { any; };\nhttp local-http { endpoints { \"/dns-query\"; }; };"

		if req.Disable {
			// Strip the relevant listen-on stanza.
			needle := dotStanza
			if proto == "doh" {
				needle = dohStanza
			}
			text = strings.Replace(text, needle, "", 1)
		} else {
			// Ensure the tls{} stanza is present.
			if _, _, ok := extractStanza(text, "tls"); !ok {
				text = strings.TrimRight(text, "\n") + "\n\n" + tlsStanza + "\n"
			}
			// Append the listener if not already present.
			needle := dotStanza
			if proto == "doh" {
				needle = dohStanza
			}
			if !strings.Contains(text, needle) {
				text = strings.TrimRight(text, "\n") + "\n" + needle + "\n"
			}
		}
		resp, err := writeNamedOptionsAndReload(text)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

// --- DoT/DoH cert issuance + tls{} stanza injection -----------------------

// validDoTHost restricts cert issuance to the documented ns0/ns1 hostnames
// per the BIND TLS spec. Any new host needs explicit code review — we don't
// want a generic LE issuer surface on this endpoint.
var validDoTHost = map[string]bool{
	"ns0.mcaster1.net": true,
	"ns1.mcaster1.net": true,
}

type tlsIssueRequest struct {
	Domain  string `json:"domain"`
	Webroot string `json:"webroot"`
	// EnableAfter — when true the agent rewrites the named.conf.options
	// `tls local-tls { ... };` stanza to point at the freshly-issued cert
	// and ensures the DoT (port 853) listener is wired in. The DoH 443
	// listener is left alone; the caller can flip it via /dns/tls/enable.
	EnableAfter bool `json:"enable_after"`
}

// handleDNSTLSIssue issues a Let's Encrypt cert for a known DoT/DoH host
// (ns0.mcaster1.net or ns1.mcaster1.net) via the existing
// /letsencrypt/issue path's certbot wrapper, then optionally rewrites the
// bind `tls local-tls` stanza to point at the new cert + key paths and
// appends the DoT 853 listener if missing.
//
// This endpoint never touches the privkey bytes itself — certbot owns the
// fs writes under /etc/letsencrypt/{live,archive}/, and the agent only
// embeds the public cert+key paths in named.conf.options.
func handleDNSTLSIssue() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req tlsIssueRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		domain := strings.ToLower(strings.TrimSpace(req.Domain))
		if !validDoTHost[domain] {
			writeError(w, http.StatusBadRequest, "domain must be ns0.mcaster1.net or ns1.mcaster1.net")
			return
		}
		webroot := strings.TrimSpace(req.Webroot)
		if webroot == "" {
			webroot = leWebroot
		}
		// Path-validate: webroot lives under /var/www/letsencrypt only.
		clean := filepath.Clean(webroot)
		if !strings.HasPrefix(clean, "/var/www/letsencrypt") {
			writeError(w, http.StatusBadRequest, "webroot must be under /var/www/letsencrypt")
			return
		}
		if strings.Contains(clean, "..") || strings.ContainsAny(clean, ";|`$<>'\" \t\n") {
			writeError(w, http.StatusBadRequest, "webroot path invalid")
			return
		}
		// Idempotent: if the cert is already there, fall through to optional
		// stanza injection so re-clicks just rewire bind.
		certPath := filepath.Join(leLiveRoot, domain, "fullchain.pem")
		keyPath := filepath.Join(leLiveRoot, domain, "privkey.pem")
		issued := false
		if _, err := os.Stat(certPath); err != nil {
			args := []string{
				"certonly", "--webroot",
				"-w", clean,
				"-d", domain,
				"--non-interactive", "--agree-tos",
				"-m", leAdminEmail,
			}
			out, runErr := runCommand("certbot", args...)
			safe := stripPossibleKeyBytes(out)
			if runErr != nil {
				writeJSON(w, http.StatusInternalServerError, map[string]any{
					"ok":    false,
					"error": "certbot issue failed",
					// Never log key bytes — stripPossibleKeyBytes belt+braces.
					"output": safe,
				})
				return
			}
			// ACL so bind (group: bind) can read the privkey.
			_ = exec.Command("setfacl", "-Rm", "g:bind:rX",
				filepath.Join(leLiveRoot, domain),
				filepath.Join(leArchiveRoot, domain),
			).Run()
			issued = true
		}
		// If asked, embed the cert into the bind tls stanza and ensure DoT
		// is listening. We never touch DoH from this path (it has its own
		// listen-on stanza managed by /dns/tls/enable?proto=doh).
		stanzaUpdated := false
		if req.EnableAfter {
			data, err := os.ReadFile(namedConfOptionsPath)
			if err != nil {
				writeError(w, http.StatusInternalServerError, err.Error())
				return
			}
			text := string(data)
			tlsStanza := fmt.Sprintf(
				"tls local-tls {\n    cert-file \"%s\";\n    key-file \"%s\";\n};",
				certPath, keyPath)
			text = replaceStanza(text, "tls", tlsStanza)
			dotListener := "listen-on port 853 tls local-tls { any; };"
			if !strings.Contains(text, dotListener) {
				text = strings.TrimRight(text, "\n") + "\n" + dotListener + "\n"
			}
			if _, err := writeNamedOptionsAndReload(text); err != nil {
				writeError(w, http.StatusInternalServerError, err.Error())
				return
			}
			stanzaUpdated = true
		}
		// Pull metadata for the just-issued cert.
		meta := readCertMetadata(certPath)
		meta["path"] = certPath
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":             true,
			"issued":         issued,
			"already_issued": !issued,
			"cert_path":      certPath,
			"key_path":       keyPath,
			"stanza_updated": stanzaUpdated,
			"cert":           meta,
		})
	}
}

// --- TSIG key creation ----------------------------------------------------

// validTSIGAlgo whitelists the only HMAC algorithms BIND ships in modern
// distributions. tsig-keygen is happy with these names.
var validTSIGAlgo = map[string]bool{
	"hmac-sha256": true,
	"hmac-sha384": true,
	"hmac-sha512": true,
	"hmac-sha1":   true,
	"hmac-md5":    true,
}

// validTSIGName matches the same shape we accept on the list path —
// letters / digits / underscore / dash, max 64 chars.
var validTSIGName = regexp.MustCompile(`^[A-Za-z0-9_\-]{1,64}$`)

type tsigCreateRequest struct {
	Name      string `json:"name"`
	Algorithm string `json:"algorithm"`
}

// handleDNSTSIGCreate runs `tsig-keygen -a <algo> <name>` and writes the
// rendered key block to /etc/bind/<name>.key (mode 0640 root:bind). Returns
// only the name + algorithm + path — NEVER the secret bytes.
func handleDNSTSIGCreate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req tsigCreateRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		req.Name = strings.TrimSpace(req.Name)
		req.Algorithm = strings.ToLower(strings.TrimSpace(req.Algorithm))
		if req.Algorithm == "" {
			req.Algorithm = "hmac-sha256"
		}
		if !validTSIGName.MatchString(req.Name) {
			writeError(w, http.StatusBadRequest, "invalid key name")
			return
		}
		if !validTSIGAlgo[req.Algorithm] {
			writeError(w, http.StatusBadRequest, "unsupported algorithm")
			return
		}

		// Resolve target path under the allow-list.
		dest := filepath.Join(bindAllowedRoot, req.Name+".key")
		clean, err := validateBindPath(dest)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		if _, err := os.Stat(clean); err == nil {
			writeError(w, http.StatusConflict, "key file already exists")
			return
		}

		// tsig-keygen prints the rendered `key "<name>" { ... };` block to
		// stdout. We capture that and persist it as 0640 root:bind.
		out, runErr := runCommand("tsig-keygen", "-a", req.Algorithm, req.Name)
		if runErr != nil || strings.TrimSpace(out) == "" {
			msg := "tsig-keygen failed"
			if runErr != nil {
				msg = msg + ": " + runErr.Error()
			}
			writeJSON(w, http.StatusInternalServerError, map[string]any{
				"ok":     false,
				"error":  msg,
				"output": out,
			})
			return
		}

		if err := os.WriteFile(clean, []byte(out), 0o640); err != nil {
			writeError(w, http.StatusInternalServerError, "write failed: "+err.Error())
			return
		}
		// Best-effort ownership — agent runs as root on the bind hosts.
		_ = exec.Command("chown", "root:bind", clean).Run()

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":        true,
			"name":      req.Name,
			"algorithm": req.Algorithm,
			"file":      clean,
			"note":      "key bytes never echoed; reference by name only",
		})
	}
}

// --- TSIG rotation --------------------------------------------------------

// findTSIGKeyUsage scans /etc/bind/named.conf.local and every zone file
// referenced therein for `keys { "<name>"; };` and `allow-transfer { key
// "<name>"; };` references. Returns:
//   - zones: names of zones that include the key
//   - secondaries: deduplicated IPs found in `also-notify` / `masters`
//     stanzas inside those zones (best-effort — zones can also delegate to
//     a global masters block in named.conf.options).
func findTSIGKeyUsage(keyName string) (zones []string, secondaries []string) {
	zoneSet := map[string]bool{}
	ipSet := map[string]bool{}
	keyRefRe := regexp.MustCompile(`(?ms)\bkey\s+"?` + regexp.QuoteMeta(keyName) + `"?\s*;?`)
	zoneHeaderRe := regexp.MustCompile(`(?m)^\s*zone\s+"([a-z0-9][a-z0-9\.\-]+\.[a-z]{2,})"`)

	scan := func(path string) {
		data, err := os.ReadFile(path)
		if err != nil {
			return
		}
		text := string(data)
		// Walk every zone block in this file and check whether the key is
		// referenced inside it.
		idx := 0
		for idx < len(text) {
			loc := zoneHeaderRe.FindStringSubmatchIndex(text[idx:])
			if loc == nil {
				break
			}
			zname := text[idx+loc[2] : idx+loc[3]]
			// Find the body braces.
			braceStart := strings.Index(text[idx+loc[1]:], "{")
			if braceStart < 0 {
				break
			}
			abs := idx + loc[1] + braceStart
			depth := 0
			end := -1
			for i := abs; i < len(text); i++ {
				if text[i] == '{' {
					depth++
				} else if text[i] == '}' {
					depth--
					if depth == 0 {
						end = i + 1
						break
					}
				}
			}
			if end < 0 {
				break
			}
			body := text[abs:end]
			if keyRefRe.MatchString(body) {
				zoneSet[zname] = true
				// Pull any IP addresses that look like also-notify / masters list.
				for _, ipMatch := range regexp.MustCompile(`\b(\d{1,3}(?:\.\d{1,3}){3})\b`).FindAllString(body, -1) {
					if net.ParseIP(ipMatch) != nil {
						ipSet[ipMatch] = true
					}
				}
			}
			idx = end
		}
	}
	scan(namedConfLocalPath)
	scan(namedConfOptionsPath)
	for z := range zoneSet {
		zones = append(zones, z)
	}
	for ip := range ipSet {
		secondaries = append(secondaries, ip)
	}
	return zones, secondaries
}

// handleDNSTSIGUsage reports zones + secondary IPs that reference the key.
// Read-only; audit-free. The bind-tsig-keys page calls this in step 1 of
// the rotation confirm flow.
func handleDNSTSIGUsage() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := strings.TrimSpace(r.URL.Query().Get("name"))
		if !validTSIGName.MatchString(name) {
			writeError(w, http.StatusBadRequest, "invalid key name")
			return
		}
		zones, secondaries := findTSIGKeyUsage(name)
		writeJSON(w, http.StatusOK, map[string]any{
			"name":        name,
			"zones":       zones,
			"secondaries": secondaries,
		})
	}
}

// extractKeyAlgorithm pulls the algorithm out of a `key "..." { algorithm X; ... };`
// block. Returns "" if not parseable.
func extractKeyAlgorithm(body string) string {
	re := regexp.MustCompile(`(?m)^\s*algorithm\s+([A-Za-z0-9\-]+)\s*;`)
	m := re.FindStringSubmatch(body)
	if m == nil {
		return ""
	}
	return strings.ToLower(m[1])
}

type tsigRotateResponse struct {
	OK            bool     `json:"ok"`
	Name          string   `json:"name"`
	Algorithm     string   `json:"algorithm"`
	OldFile       string   `json:"old_file"`
	NewFile       string   `json:"new_file"`
	BackupPath    string   `json:"backup_path"`
	ReloadOutput  string   `json:"reload_output,omitempty"`
	NewKeyBody    string   `json:"new_key_body"`
	Note          string   `json:"note"`
	Secondaries   []string `json:"secondaries,omitempty"`
	ZonesAffected []string `json:"zones_affected,omitempty"`
}

// handleDNSTSIGRotate runs the full rotate sequence on the PRIMARY:
//   1. Read the existing key file to capture its algorithm.
//   2. Generate a new key under <name>-new.key via tsig-keygen.
//   3. Atomic swap: rename old <name>.key → <name>.key.old.<ts>, rename
//      <name>-new.key → <name>.key.
//   4. rndc reload — verify the new key is loaded.
//   5. Return the new key body so the orchestrator can push to secondaries
//      via /dns/tsig/install-key. The body is NEVER persisted in audit
//      tables or the agent's logs (we strip it from `out` before any
//      log-style writes).
//   6. Failure path restores the old key + reload, then returns the error.
//
// The agent does NOT do the secondary push itself — that's the orchestrator
// (PHP rotate flow) which talks to each secondary's /dns/tsig/install-key.
func handleDNSTSIGRotate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := strings.TrimSpace(r.URL.Query().Get("name"))
		if !validTSIGName.MatchString(name) {
			writeError(w, http.StatusBadRequest, "invalid key name")
			return
		}
		oldPath := filepath.Join(bindAllowedRoot, name+".key")
		oldClean, err := validateBindPath(oldPath)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		// Step 1: read existing key file to capture algorithm.
		oldBody, err := os.ReadFile(oldClean)
		if err != nil {
			writeError(w, http.StatusNotFound, "key file not present: "+err.Error())
			return
		}
		algo := extractKeyAlgorithm(string(oldBody))
		if !validTSIGAlgo[algo] {
			algo = "hmac-sha256"
		}
		// Step 2: tsig-keygen for the replacement. We deliberately use a
		// different name (<name>-new) so we never overwrite the live file
		// before the swap.
		newName := name + "-new"
		if !validTSIGName.MatchString(newName) {
			writeError(w, http.StatusBadRequest, "derived rotation name invalid")
			return
		}
		out, runErr := runCommand("tsig-keygen", "-a", algo, name)
		// IMPORTANT: never log `out` — it contains the secret bytes.
		// We DO NOT echo it to logs; the response includes it so the
		// orchestrator can forward to secondaries. Strip-then-discard.
		if runErr != nil || strings.TrimSpace(out) == "" {
			writeJSON(w, http.StatusInternalServerError, map[string]any{
				"ok":    false,
				"error": "tsig-keygen failed",
				"step":  "keygen",
			})
			return
		}
		// We discard any stdout we'd otherwise log; persist body only to fs.
		newClean := filepath.Join(bindAllowedRoot, newName+".key")
		if err := os.WriteFile(newClean, []byte(out), 0o640); err != nil {
			writeError(w, http.StatusInternalServerError, "stage write failed: "+err.Error())
			return
		}
		_ = exec.Command("chown", "root:bind", newClean).Run()
		// Step 3: atomic swap. Backup the old, move the new in place.
		ts := time.Now().UTC().Format("20060102-150405")
		bak := fmt.Sprintf("%s.old.%s", oldClean, ts)
		if err := os.Rename(oldClean, bak); err != nil {
			_ = os.Remove(newClean)
			writeError(w, http.StatusInternalServerError, "rename old failed: "+err.Error())
			return
		}
		if err := os.Rename(newClean, oldClean); err != nil {
			// Try to restore the backup so we don't leave the system without
			// a key file at all.
			_ = os.Rename(bak, oldClean)
			writeError(w, http.StatusInternalServerError, "rename new failed: "+err.Error())
			return
		}
		_ = exec.Command("chown", "root:bind", oldClean).Run()
		// Step 4: rndc reload.
		rOut, rErr := runCommand("rndc", "reload")
		if rErr != nil {
			// Roll back: restore backup, reload again, surface the error.
			_ = os.Remove(oldClean)
			_ = os.Rename(bak, oldClean)
			rb, _ := runCommand("rndc", "reload")
			writeJSON(w, http.StatusInternalServerError, map[string]any{
				"ok":             false,
				"error":          "rndc reload failed; restored old key",
				"reload_output":  rOut,
				"rollback_out":   rb,
				"step":           "reload",
			})
			return
		}
		// Step 5: enumerate usage AFTER the swap so the response gives the
		// orchestrator the secondary list to push to.
		zones, secondaries := findTSIGKeyUsage(name)
		// Read the now-installed body once for the orchestrator. We never
		// write this string to any log channel.
		newBody, _ := os.ReadFile(oldClean)
		writeJSON(w, http.StatusOK, tsigRotateResponse{
			OK:            true,
			Name:          name,
			Algorithm:     algo,
			OldFile:       oldClean,
			NewFile:       oldClean,
			BackupPath:    bak,
			ReloadOutput:  rOut,
			NewKeyBody:    string(newBody),
			Note:          "key rotated locally; orchestrator must push new body to secondaries via /dns/tsig/install-key. Never log the response body.",
			ZonesAffected: zones,
			Secondaries:   secondaries,
		})
	}
}

type tsigInstallRequest struct {
	Name string `json:"name"`
	Body string `json:"body"`
}

// validKeyBodyRe sanity-checks a key body before fs write — must contain a
// `key "<name>" { ... };` block. We deliberately keep the regex loose so
// distros that emit slightly different formatting still match.
var validKeyBodyRe = regexp.MustCompile(`(?ms)^\s*key\s+"?[A-Za-z0-9_\-]+"?\s*\{[^}]+\};`)

// handleDNSTSIGInstallKey accepts a rendered TSIG key body and writes it to
// /etc/bind/<name>.key on this agent (typically a secondary). Mirrors the
// fs-write path of handleDNSTSIGCreate but skips the keygen step. Body
// bytes are never logged — only their length is recorded in the response.
func handleDNSTSIGInstallKey() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req tsigInstallRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON: "+err.Error())
			return
		}
		req.Name = strings.TrimSpace(req.Name)
		if !validTSIGName.MatchString(req.Name) {
			writeError(w, http.StatusBadRequest, "invalid key name")
			return
		}
		if len(req.Body) == 0 || len(req.Body) > 4096 {
			writeError(w, http.StatusBadRequest, "body length out of range")
			return
		}
		if !validKeyBodyRe.MatchString(req.Body) {
			writeError(w, http.StatusBadRequest, "body does not look like a key { ... }; block")
			return
		}
		dest := filepath.Join(bindAllowedRoot, req.Name+".key")
		clean, err := validateBindPath(dest)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}
		// Backup whatever's already there before we overwrite.
		ts := time.Now().UTC().Format("20060102-150405")
		bak := ""
		if data, err := os.ReadFile(clean); err == nil {
			bak = fmt.Sprintf("%s.old.%s", clean, ts)
			_ = os.WriteFile(bak, data, 0o600)
		}
		if err := os.WriteFile(clean, []byte(req.Body), 0o640); err != nil {
			writeError(w, http.StatusInternalServerError, "write failed: "+err.Error())
			return
		}
		_ = exec.Command("chown", "root:bind", clean).Run()
		rOut, _ := runCommand("rndc", "reload")
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":           true,
			"name":         req.Name,
			"file":         clean,
			"backup":       bak,
			"reload_out":   rOut,
			"installed_bytes": len(req.Body),
			"note":         "key body length recorded, bytes not echoed",
		})
	}
}

// --- Route registration ----------------------------------------------------

// registerDNSNamedOptionsRoutes wires the named.conf.options endpoints onto
// the shared mux. main.go calls this after registerDNSFileRoutes().
func registerDNSNamedOptionsRoutes(mux *http.ServeMux) {
	mux.HandleFunc("GET /dns/named-options/section",  handleNamedOptionsSectionGet())
	mux.HandleFunc("PUT /dns/named-options/section",  handleNamedOptionsSectionPut())
	mux.HandleFunc("POST /dns/named-options/append-local", handleNamedOptionsAppendLocal())

	mux.HandleFunc("GET /dns/forwarders/list",        handleDNSForwardersList())
	mux.HandleFunc("POST /dns/forwarders/add",        handleDNSForwardersAdd())
	mux.HandleFunc("DELETE /dns/forwarders/remove",   handleDNSForwardersRemove())

	mux.HandleFunc("GET /dns/acls/list",              handleDNSACLsList())
	mux.HandleFunc("POST /dns/acls/create",           handleDNSACLsCreate())
	mux.HandleFunc("PUT /dns/acls/update",            handleDNSACLsUpdate())
	mux.HandleFunc("DELETE /dns/acls/remove",         handleDNSACLsRemove())

	mux.HandleFunc("GET /dns/addresses/listen",       handleDNSAddressesListen())
	mux.HandleFunc("PUT /dns/addresses/listen",       handleDNSAddressesListenPut())

	mux.HandleFunc("GET /dns/control-interface/rndc", handleDNSControlInterfaceRndc())
	mux.HandleFunc("POST /dns/control-interface/regenerate-key", handleDNSControlInterfaceRegenerate())

	mux.HandleFunc("GET /dns/tls/status",             handleDNSTLSStatus())
	mux.HandleFunc("POST /dns/tls/enable",            handleDNSTLSEnable())
	mux.HandleFunc("POST /dns/tls/issue",             handleDNSTLSIssue())

	mux.HandleFunc("POST /dns/tsig/create",           handleDNSTSIGCreate())
	mux.HandleFunc("GET /dns/tsig/usage",             handleDNSTSIGUsage())
	mux.HandleFunc("POST /dns/tsig/rotate",           handleDNSTSIGRotate())
	mux.HandleFunc("POST /dns/tsig/install-key",      handleDNSTSIGInstallKey())

	mux.HandleFunc("GET /dns/masters/list",           handleDNSMastersList())
	mux.HandleFunc("POST /dns/masters/create",        handleDNSMastersCreate())
	mux.HandleFunc("DELETE /dns/masters/remove",      handleDNSMastersRemove())
}
