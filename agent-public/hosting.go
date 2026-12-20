package main

import (
	"bufio"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"math"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"text/template"
	"time"
)

// =========================================================================
// 1. Nginx Management
// =========================================================================

// NginxSiteInfo holds parsed configuration for one nginx site file.
type NginxSiteInfo struct {
	File        string   `json:"file"`
	ServerNames []string `json:"server_names"`
	Listen      []string `json:"listen"`
	SSL         string   `json:"ssl,omitempty"`
	Root        string   `json:"root,omitempty"`
	ProxyPass   []string `json:"proxy_pass,omitempty"`
	Locations   []string `json:"locations,omitempty"`
}

// handleNginxSites — GET /nginx/sites
// Parses all files in /etc/nginx/sites-enabled/ and extracts key directives.
func handleNginxSites() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		sitesDir := "/etc/nginx/sites-enabled"
		entries, err := os.ReadDir(sitesDir)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("cannot read %s: %s", sitesDir, err))
			return
		}

		var sites []NginxSiteInfo
		reServerName := regexp.MustCompile(`(?m)^\s*server_name\s+(.+);`)
		reListen := regexp.MustCompile(`(?m)^\s*listen\s+(.+);`)
		reSSLCert := regexp.MustCompile(`(?m)^\s*ssl_certificate\s+(.+);`)
		reRoot := regexp.MustCompile(`(?m)^\s*root\s+(.+);`)
		reProxyPass := regexp.MustCompile(`(?m)^\s*proxy_pass\s+(.+);`)
		reLocation := regexp.MustCompile(`(?m)^\s*location\s+(\S+(?:\s+\S+)?)\s*\{`)

		for _, entry := range entries {
			filePath := filepath.Join(sitesDir, entry.Name())
			data, err := os.ReadFile(filePath)
			if err != nil {
				continue
			}
			content := string(data)

			site := NginxSiteInfo{
				File: entry.Name(),
			}

			// server_name
			for _, m := range reServerName.FindAllStringSubmatch(content, -1) {
				names := strings.Fields(m[1])
				site.ServerNames = append(site.ServerNames, names...)
			}

			// listen
			for _, m := range reListen.FindAllStringSubmatch(content, -1) {
				site.Listen = append(site.Listen, strings.TrimSpace(m[1]))
			}

			// ssl_certificate
			if m := reSSLCert.FindStringSubmatch(content); m != nil {
				site.SSL = strings.TrimSpace(m[1])
			}

			// root
			if m := reRoot.FindStringSubmatch(content); m != nil {
				site.Root = strings.TrimSpace(m[1])
			}

			// proxy_pass
			for _, m := range reProxyPass.FindAllStringSubmatch(content, -1) {
				site.ProxyPass = append(site.ProxyPass, strings.TrimSpace(m[1]))
			}

			// location blocks
			for _, m := range reLocation.FindAllStringSubmatch(content, -1) {
				site.Locations = append(site.Locations, strings.TrimSpace(m[1]))
			}

			// Ensure nil slices become empty arrays in JSON.
			if site.ServerNames == nil {
				site.ServerNames = []string{}
			}
			if site.Listen == nil {
				site.Listen = []string{}
			}
			if site.ProxyPass == nil {
				site.ProxyPass = []string{}
			}
			if site.Locations == nil {
				site.Locations = []string{}
			}

			sites = append(sites, site)
		}

		if sites == nil {
			sites = []NginxSiteInfo{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"sites": sites,
			"total": len(sites),
		})
	}
}

// handleNginxStatus — GET /nginx/status
// Runs nginx -t, nginx -V, and ss to collect nginx status information.
func handleNginxStatus() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Config test.
		testOut, testErr := runCommand("nginx", "-t")
		configOK := testErr == nil
		if testOut == "" && testErr != nil {
			testOut = testErr.Error()
		}

		// Version and modules.
		versionOut, _ := runCommand("nginx", "-V")
		version := ""
		var modules []string
		for _, line := range strings.Split(versionOut, "\n") {
			line = strings.TrimSpace(line)
			if strings.HasPrefix(line, "nginx version:") {
				version = strings.TrimPrefix(line, "nginx version:")
				version = strings.TrimSpace(version)
			}
			if strings.HasPrefix(line, "--with-") {
				// nginx -V outputs all configure args on one line; parse them.
				parts := strings.Fields(line)
				for _, p := range parts {
					if strings.HasPrefix(p, "--with-") {
						modules = append(modules, p)
					}
				}
			}
		}
		// nginx -V often puts everything on the "configure arguments" line via stderr.
		// Parse modules from the combined output.
		if len(modules) == 0 {
			for _, part := range strings.Split(versionOut, " ") {
				part = strings.TrimSpace(part)
				if strings.HasPrefix(part, "--with-") {
					modules = append(modules, part)
				}
			}
		}
		if modules == nil {
			modules = []string{}
		}

		// Listening ports.
		listenersOut, _ := runCommand("ss", "-tlnp")
		var listeners []string
		for _, line := range strings.Split(listenersOut, "\n") {
			if strings.Contains(line, "nginx") {
				fields := strings.Fields(line)
				if len(fields) >= 4 {
					listeners = append(listeners, fields[3])
				}
			}
		}
		if listeners == nil {
			listeners = []string{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"version": version,
			"config_test": map[string]any{
				"ok":     configOK,
				"output": strings.TrimSpace(testOut),
			},
			"modules":   modules,
			"listeners": listeners,
		})
	}
}

// handleNginxReload — POST /nginx/reload
// Reloads the nginx service.
func handleNginxReload() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out, err := runCommand("systemctl", "reload", "nginx")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("nginx reload failed: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"output": strings.TrimSpace(out),
		})
	}
}

// =========================================================================
// 2. Service Management
// =========================================================================

// ServiceInfo holds parsed systemctl service data.
type ServiceInfo struct {
	Name        string `json:"name"`
	Loaded      string `json:"loaded"`
	Active      string `json:"active"`
	Sub         string `json:"sub"`
	Description string `json:"description"`
}

// handleListServices — GET /services
// Lists all running services via systemctl.
func handleListServices() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out, err := runCommand("systemctl", "list-units", "--type=service", "--state=running", "--no-pager", "--no-legend")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to list services: %s", err))
			return
		}

		var services []ServiceInfo
		for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
			line = strings.TrimSpace(line)
			if line == "" {
				continue
			}
			// Format: UNIT LOAD ACTIVE SUB DESCRIPTION...
			fields := strings.Fields(line)
			if len(fields) < 5 {
				continue
			}
			svc := ServiceInfo{
				Name:        strings.TrimSuffix(fields[0], ".service"),
				Loaded:      fields[1],
				Active:      fields[2],
				Sub:         fields[3],
				Description: strings.Join(fields[4:], " "),
			}
			services = append(services, svc)
		}

		if services == nil {
			services = []ServiceInfo{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"services": services,
			"total":    len(services),
		})
	}
}

// serviceWhitelist is the set of services allowed for start/stop/restart/reload actions.
var serviceWhitelist = map[string]bool{
	"nginx":        true,
	"named":        true,
	"postfix":      true,
	"dovecot":      true,
	"rspamd":       true,
	"php8.2-fpm":   true,
	"fail2ban":     true,
	"redis-server": true,
	"mariadb":      true,
	"podman":       true,
	"docker":       true,
}

// handleServiceAction — POST /service/{name}/action
// Performs a systemctl action on a whitelisted service.
func handleServiceAction() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("name")
		if name == "" {
			writeError(w, http.StatusBadRequest, "service name required")
			return
		}

		if !serviceWhitelist[name] {
			writeError(w, http.StatusForbidden, fmt.Sprintf("service %q is not in the allowed whitelist", name))
			return
		}

		var body struct {
			Action string `json:"action"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		switch body.Action {
		case "start", "stop", "restart", "reload":
			// valid
		default:
			writeError(w, http.StatusBadRequest, fmt.Sprintf("invalid action %q — must be start, stop, restart, or reload", body.Action))
			return
		}

		out, err := runCommand("systemctl", body.Action, name)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("systemctl %s %s failed: %s", body.Action, name, err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":      true,
			"service": name,
			"action":  body.Action,
			"output":  strings.TrimSpace(out),
		})
	}
}

// =========================================================================
// 3. Firewall
// =========================================================================

// handleFirewallStatus — GET /firewall/status
// Returns UFW status, subnets from /root/.env, and firewall script content.
func handleFirewallStatus() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		ufwOut, err := runCommand("ufw", "status", "verbose")
		if err != nil {
			ufwOut = fmt.Sprintf("error: %s", err)
		}

		// Read SUBNETS from /root/.env.
		subnets := ""
		envData, err := os.ReadFile("/root/.env")
		if err == nil {
			for _, line := range strings.Split(string(envData), "\n") {
				line = strings.TrimSpace(line)
				if strings.HasPrefix(line, "SUBNETS=") {
					subnets = strings.TrimPrefix(line, "SUBNETS=")
					subnets = strings.Trim(subnets, `"'`)
					break
				}
			}
		}

		// Read firewall script content.
		scriptPath := "/root/ufw_firewall.sh"
		scriptContent := ""
		scriptExists := false
		scriptData, err := os.ReadFile(scriptPath)
		if err == nil {
			scriptExists = true
			scriptContent = string(scriptData)
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ufw_status":     strings.TrimSpace(ufwOut),
			"subnets":        subnets,
			"script_content": scriptContent,
			"script_exists":  scriptExists,
		})
	}
}

// handleFirewallReload — POST /firewall/reload
// Executes the UFW firewall script.
func handleFirewallReload() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out, err := runCommand("bash", "/root/ufw_firewall.sh")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("firewall reload failed: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"output": strings.TrimSpace(out),
		})
	}
}

// =========================================================================
// 4. SSL Certificates
// =========================================================================

// SSLCertInfo holds parsed certificate metadata.
type SSLCertInfo struct {
	Domain        string `json:"domain"`
	File          string `json:"file"`
	Subject       string `json:"subject"`
	Issuer        string `json:"issuer"`
	NotAfter      string `json:"not_after"`
	DaysRemaining int    `json:"days_remaining"`
	Source        string `json:"source"`
}

// handleSSLCerts — GET /ssl/certs
// Scans /etc/ssl/ directories and /etc/letsencrypt/live/ for certificates.
func handleSSLCerts() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var certs []SSLCertInfo

		// Scan /etc/ssl/ — skip known non-cert entries.
		skipDirs := map[string]bool{
			"certs":   true,
			"private": true,
		}
		skipFiles := map[string]bool{
			"openssl.cnf": true,
		}

		sslBase := "/etc/ssl"
		sslEntries, err := os.ReadDir(sslBase)
		if err == nil {
			for _, entry := range sslEntries {
				if skipFiles[entry.Name()] {
					continue
				}
				if !entry.IsDir() {
					continue
				}
				if skipDirs[entry.Name()] {
					continue
				}

				dirPath := filepath.Join(sslBase, entry.Name())
				certs = append(certs, scanDirForCerts(dirPath, "ssl")...)
			}
		}

		// Scan /etc/letsencrypt/live/.
		leBase := "/etc/letsencrypt/live"
		leEntries, err := os.ReadDir(leBase)
		if err == nil {
			for _, entry := range leEntries {
				if !entry.IsDir() || entry.Name() == "README" {
					continue
				}
				dirPath := filepath.Join(leBase, entry.Name())
				certs = append(certs, scanDirForCerts(dirPath, "letsencrypt")...)
			}
		}

		if certs == nil {
			certs = []SSLCertInfo{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"certs": certs,
			"total": len(certs),
		})
	}
}

// scanDirForCerts finds .crt and .pem files in a directory and parses their metadata.
func scanDirForCerts(dirPath, source string) []SSLCertInfo {
	var certs []SSLCertInfo

	entries, err := os.ReadDir(dirPath)
	if err != nil {
		return certs
	}

	for _, entry := range entries {
		if entry.IsDir() {
			continue
		}
		name := entry.Name()
		ext := strings.ToLower(filepath.Ext(name))
		if ext != ".crt" && ext != ".pem" {
			continue
		}
		// Skip key files that happen to have .pem extension.
		lower := strings.ToLower(name)
		if strings.Contains(lower, "key") || strings.Contains(lower, "privkey") {
			continue
		}

		filePath := filepath.Join(dirPath, name)
		certInfo := parseCertFile(filePath, source)
		if certInfo != nil {
			certs = append(certs, *certInfo)
		}
	}

	return certs
}

// parseCertFile reads a PEM-encoded certificate and extracts metadata.
func parseCertFile(filePath, source string) *SSLCertInfo {
	data, err := os.ReadFile(filePath)
	if err != nil {
		return nil
	}

	block, _ := pem.Decode(data)
	if block == nil || block.Type != "CERTIFICATE" {
		return nil
	}

	cert, err := x509.ParseCertificate(block.Bytes)
	if err != nil {
		return nil
	}

	now := time.Now()
	daysRemaining := int(math.Floor(cert.NotAfter.Sub(now).Hours() / 24))

	domain := cert.Subject.CommonName
	if domain == "" && len(cert.DNSNames) > 0 {
		domain = cert.DNSNames[0]
	}

	issuerCN := cert.Issuer.CommonName
	if issuerCN == "" && len(cert.Issuer.Organization) > 0 {
		issuerCN = cert.Issuer.Organization[0]
	}

	return &SSLCertInfo{
		Domain:        domain,
		File:          filePath,
		Subject:       cert.Subject.CommonName,
		Issuer:        issuerCN,
		NotAfter:      cert.NotAfter.Format(time.RFC3339),
		DaysRemaining: daysRemaining,
		Source:        source,
	}
}

// handleSSLRenew — POST /ssl/renew
// Renews a Let's Encrypt certificate by domain.
func handleSSLRenew() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Domain string `json:"domain"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.Domain == "" {
			writeError(w, http.StatusBadRequest, "request body must contain {\"domain\":\"example.com\"}")
			return
		}

		// Validate domain format — basic check.
		if strings.ContainsAny(body.Domain, " \t;|&$`\\") {
			writeError(w, http.StatusBadRequest, "invalid domain name")
			return
		}

		out, err := runCommand("certbot", "renew", "--cert-name", body.Domain, "--non-interactive")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("certbot renew failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"output": strings.TrimSpace(out),
		})
	}
}

// =========================================================================
// 5. Database (MariaDB)
// =========================================================================

// handleDBStatus — GET /db/status
// Returns MariaDB version and key global status metrics.
func handleDBStatus() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Get version.
		versionOut, err := runCommand("mariadb", "-e", "SHOW GLOBAL VARIABLES LIKE 'version'", "--batch", "--raw")
		version := ""
		if err == nil {
			for _, line := range strings.Split(versionOut, "\n") {
				fields := strings.Split(line, "\t")
				if len(fields) >= 2 && fields[0] == "version" {
					version = fields[1]
				}
			}
		}

		// Get global status metrics.
		statusOut, err := runCommand("mariadb", "-e", "SHOW GLOBAL STATUS", "--batch", "--raw")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to query MariaDB status: %s", err))
			return
		}

		statusMap := make(map[string]string)
		for _, line := range strings.Split(statusOut, "\n") {
			fields := strings.Split(line, "\t")
			if len(fields) >= 2 {
				statusMap[fields[0]] = fields[1]
			}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"version":      version,
			"uptime":       statusMap["Uptime"],
			"threads":      statusMap["Threads_connected"],
			"queries":      statusMap["Questions"],
			"slow_queries": statusMap["Slow_queries"],
		})
	}
}

// handleDBDatabases — GET /db/databases
// Lists all databases with table count and size.
func handleDBDatabases() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		query := "SELECT table_schema, COUNT(*) as tables_count, ROUND(SUM(data_length+index_length)/1024/1024, 2) as size_mb FROM information_schema.tables GROUP BY table_schema"
		out, err := runCommand("mariadb", "-e", query, "--batch", "--raw")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to query databases: %s", err))
			return
		}

		type DBEntry struct {
			Name   string  `json:"name"`
			Tables int     `json:"tables"`
			SizeMB float64 `json:"size_mb"`
		}

		var databases []DBEntry
		lines := strings.Split(strings.TrimSpace(out), "\n")
		for i, line := range lines {
			if i == 0 {
				continue // skip header row
			}
			fields := strings.Split(line, "\t")
			if len(fields) < 3 {
				continue
			}
			tables, _ := strconv.Atoi(fields[1])
			sizeMB, _ := strconv.ParseFloat(fields[2], 64)
			databases = append(databases, DBEntry{
				Name:   fields[0],
				Tables: tables,
				SizeMB: sizeMB,
			})
		}

		if databases == nil {
			databases = []DBEntry{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"databases": databases,
			"total":     len(databases),
		})
	}
}

// dbDangerousKeywords lists SQL keywords that are forbidden in read-only queries.
var dbDangerousKeywords = []string{
	"INSERT", "UPDATE", "DELETE", "DROP", "ALTER", "TRUNCATE", "GRANT", "CREATE",
}

// handleDBQuery — POST /db/query
// Executes a read-only SQL query against MariaDB.
func handleDBQuery() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Query string `json:"query"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.Query == "" {
			writeError(w, http.StatusBadRequest, "request body must contain {\"query\":\"SELECT ...\"}")
			return
		}

		// Security: reject dangerous keywords (case-insensitive).
		upper := strings.ToUpper(body.Query)
		for _, kw := range dbDangerousKeywords {
			if strings.Contains(upper, kw) {
				writeError(w, http.StatusForbidden, fmt.Sprintf("query contains forbidden keyword: %s", kw))
				return
			}
		}

		out, err := runCommand("mariadb", "-e", body.Query, "--batch", "--raw")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("query failed: %s", err))
			return
		}

		// Parse tab-separated output.
		lines := strings.Split(strings.TrimSpace(out), "\n")
		var columns []string
		var rows [][]string

		for i, line := range lines {
			if line == "" {
				continue
			}
			fields := strings.Split(line, "\t")
			if i == 0 {
				columns = fields
			} else {
				rows = append(rows, fields)
			}
		}

		if columns == nil {
			columns = []string{}
		}
		if rows == nil {
			rows = [][]string{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":        true,
			"columns":   columns,
			"rows":      rows,
			"row_count": len(rows),
		})
	}
}

// =========================================================================
// 6. Apps (BackDraft + DBOPSMan)
// =========================================================================

// AppStatusInfo holds status for a managed application.
type AppStatusInfo struct {
	Name    string `json:"name"`
	Status  string `json:"status"`
	Version string `json:"version,omitempty"`
	PID     string `json:"pid,omitempty"`
}

// mcaster1Apps maps user-facing app names to systemd service names.
var mcaster1Apps = map[string]string{
	"backdraft": "mcaster1-backdraft",
	"dbopsman":  "mcaster1-dbopsman",
	"dnas":      "mcaster1-dnas",
}

// handleAppsStatus — GET /apps/status
// Checks status for all mcaster1-* daemons.
func handleAppsStatus() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var apps []AppStatusInfo

		// Check each known app.
		for appName, svcName := range mcaster1Apps {
			app := AppStatusInfo{
				Name: appName,
			}

			// Check if active.
			statusOut, _ := runCommand("systemctl", "is-active", svcName)
			app.Status = strings.TrimSpace(statusOut)

			// Try to read VERSION file.
			versionPath := fmt.Sprintf("/opt/mcaster1/%s/VERSION", appName)
			versionData, err := os.ReadFile(versionPath)
			if err == nil {
				app.Version = strings.TrimSpace(string(versionData))
			}

			// Get PID if running.
			if app.Status == "active" {
				pidOut, err := runCommand("systemctl", "show", svcName, "--property=MainPID", "--value")
				if err == nil {
					pid := strings.TrimSpace(pidOut)
					if pid != "" && pid != "0" {
						app.PID = pid
					}
				}
			}

			apps = append(apps, app)
		}

		// Also discover any other mcaster1-* services dynamically.
		listOut, err := runCommand("systemctl", "list-units", "--type=service", "--no-pager", "--no-legend")
		if err == nil {
			knownSvcs := make(map[string]bool)
			for _, svc := range mcaster1Apps {
				knownSvcs[svc] = true
			}

			for _, line := range strings.Split(listOut, "\n") {
				line = strings.TrimSpace(line)
				if line == "" {
					continue
				}
				fields := strings.Fields(line)
				if len(fields) < 4 {
					continue
				}
				unitName := strings.TrimSuffix(fields[0], ".service")
				if !strings.HasPrefix(unitName, "mcaster1-") {
					continue
				}
				if knownSvcs[unitName] {
					continue
				}

				app := AppStatusInfo{
					Name:   strings.TrimPrefix(unitName, "mcaster1-"),
					Status: fields[2], // active state
				}
				apps = append(apps, app)
			}
		}

		if apps == nil {
			apps = []AppStatusInfo{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"apps": apps,
		})
	}
}

// handleAppRestart — POST /apps/restart
// Restarts a named mcaster1 application.
func handleAppRestart() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			App string `json:"app"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.App == "" {
			writeError(w, http.StatusBadRequest, "request body must contain {\"app\":\"backdraft|dbopsman|dnas\"}")
			return
		}

		svcName, ok := mcaster1Apps[body.App]
		if !ok {
			writeError(w, http.StatusBadRequest, fmt.Sprintf("unknown app %q — valid: backdraft, dbopsman, dnas", body.App))
			return
		}

		out, err := runCommand("systemctl", "restart", svcName)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("restart %s failed: %s", svcName, err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"app":    body.App,
			"output": strings.TrimSpace(out),
		})
	}
}

// =========================================================================
// 7. Hosting Sites
// =========================================================================

// HostingSiteInfo holds metadata for a hosted site directory.
type HostingSiteInfo struct {
	Domain  string `json:"domain"`
	Path    string `json:"path"`
	Size    string `json:"size"`
	HasHTML bool   `json:"has_html"`
	HasLogs bool   `json:"has_logs"`
}

// handleHostingSites — GET /hosting/sites
// Lists all site directories under /var/www/ that have an html/ subdirectory.
func handleHostingSites() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		wwwBase := "/var/www"
		entries, err := os.ReadDir(wwwBase)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("cannot read %s: %s", wwwBase, err))
			return
		}

		var sites []HostingSiteInfo
		for _, entry := range entries {
			if !entry.IsDir() {
				continue
			}
			dirName := entry.Name()
			dirPath := filepath.Join(wwwBase, dirName)
			htmlPath := filepath.Join(dirPath, "html")

			// Check if html/ subdirectory exists.
			htmlInfo, err := os.Stat(htmlPath)
			hasHTML := err == nil && htmlInfo.IsDir()

			if !hasHTML {
				continue // only list sites with html/ directories
			}

			// Check for logs/ subdirectory.
			logsPath := filepath.Join(dirPath, "logs")
			logsInfo, err := os.Stat(logsPath)
			hasLogs := err == nil && logsInfo.IsDir()

			// Get disk usage of html/.
			size := "unknown"
			sizeOut, err := runCommand("du", "-sh", htmlPath)
			if err == nil {
				fields := strings.Fields(strings.TrimSpace(sizeOut))
				if len(fields) >= 1 {
					size = fields[0]
				}
			}

			sites = append(sites, HostingSiteInfo{
				Domain:  dirName,
				Path:    dirPath,
				Size:    size,
				HasHTML: hasHTML,
				HasLogs: hasLogs,
			})
		}

		if sites == nil {
			sites = []HostingSiteInfo{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"sites": sites,
			"total": len(sites),
		})
	}
}

// =========================================================================
// 8. Users
// =========================================================================

// UserInfo holds parsed user account data.
type UserInfo struct {
	Username  string   `json:"username"`
	UID       int      `json:"uid"`
	GID       int      `json:"gid"`
	Home      string   `json:"home"`
	Shell     string   `json:"shell"`
	Groups    []string `json:"groups"`
	LastLogin string   `json:"last_login"`
}

// =========================================================================
// 9. Nginx Site CRUD
// =========================================================================

// NginxSiteCreateRequest is the JSON body for creating a new nginx site.
type NginxSiteCreateRequest struct {
	Domain          string `json:"domain"`
	Root            string `json:"root"`
	SSL             bool   `json:"ssl"`
	PHP             bool   `json:"php"`
	ProxyPass       string `json:"proxy_pass"`
	SecurityHeaders bool   `json:"security_headers"`
}

// validDomainRe validates domain names — prevents path traversal and shell injection.
var validDomainRe = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9.\-]+[a-zA-Z0-9]$`)

// nginxVhostTemplate is the Go template for generating nginx vhost configurations.
const nginxVhostTemplateStr = `server {
    listen 80;
    listen [::]:80;
    server_name {{.Domain}};
    root {{.Root}};
    index index.html index.php;

    access_log /var/www/{{.Domain}}/logs/access.log;
    error_log /var/www/{{.Domain}}/logs/error.log;
{{if .SecurityHeaders}}
    # Security headers
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-XSS-Protection "1; mode=block" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;
{{end}}{{if .ProxyPass}}
    location / {
        proxy_pass {{.ProxyPass}};
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
{{else}}
    location / {
        try_files $uri $uri/ =404;
    }
{{end}}{{if .PHP}}
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }
{{end}}
    location ~ /\.ht {
        deny all;
    }
}
`

// handleNginxSiteCreate creates a new nginx vhost configuration.
// POST /nginx/site/create
func handleNginxSiteCreate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req NginxSiteCreateRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if req.Domain == "" {
			writeError(w, http.StatusBadRequest, "domain is required")
			return
		}

		// Validate domain name.
		if !validDomainRe.MatchString(req.Domain) || strings.Contains(req.Domain, "..") {
			writeError(w, http.StatusBadRequest, "invalid domain name")
			return
		}

		// Set default root if not provided.
		if req.Root == "" {
			req.Root = fmt.Sprintf("/var/www/%s/html", req.Domain)
		}

		// Validate root path — must be absolute, no traversal.
		if !filepath.IsAbs(req.Root) || strings.Contains(req.Root, "..") {
			writeError(w, http.StatusBadRequest, "root must be an absolute path with no traversal")
			return
		}

		// Validate proxy_pass if provided.
		if req.ProxyPass != "" && !strings.HasPrefix(req.ProxyPass, "http://") && !strings.HasPrefix(req.ProxyPass, "https://") {
			writeError(w, http.StatusBadRequest, "proxy_pass must start with http:// or https://")
			return
		}

		// Check if config already exists.
		configPath := filepath.Join("/etc/nginx/sites-available", req.Domain+".conf")
		if _, err := os.Stat(configPath); err == nil {
			writeError(w, http.StatusConflict, fmt.Sprintf("nginx config already exists: %s", configPath))
			return
		}

		// Generate config from template.
		tmpl, err := template.New("vhost").Parse(nginxVhostTemplateStr)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to parse vhost template: %s", err))
			return
		}

		var configBuf strings.Builder
		if err := tmpl.Execute(&configBuf, req); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to render vhost template: %s", err))
			return
		}

		// Create webroot directory.
		if err := os.MkdirAll(req.Root, 0755); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to create webroot: %s", err))
			return
		}

		// Create logs directory.
		logsDir := fmt.Sprintf("/var/www/%s/logs", req.Domain)
		if err := os.MkdirAll(logsDir, 0755); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to create logs directory: %s", err))
			return
		}

		// Write config file.
		if err := os.WriteFile(configPath, []byte(configBuf.String()), 0644); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to write nginx config: %s", err))
			return
		}

		// Create symlink to sites-enabled.
		enabledPath := filepath.Join("/etc/nginx/sites-enabled", req.Domain+".conf")
		if err := os.Symlink(configPath, enabledPath); err != nil && !os.IsExist(err) {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to create symlink: %s", err))
			return
		}

		// Validate config with nginx -t.
		if _, err := runCommand("nginx", "-t"); err != nil {
			// Config invalid — clean up.
			os.Remove(enabledPath)
			os.Remove(configPath)
			writeError(w, http.StatusBadRequest, fmt.Sprintf("nginx config validation failed — config removed: %s", err))
			return
		}

		// Reload nginx.
		if _, err := runCommand("systemctl", "reload", "nginx"); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("nginx reload failed: %s", err))
			return
		}

		// Optionally run certbot for SSL.
		if req.SSL {
			certOut, certErr := runCommand("certbot", "certonly", "--webroot",
				"-w", req.Root, "-d", req.Domain, "--non-interactive", "--agree-tos",
				"--register-unsafely-without-email")
			if certErr != nil {
				// SSL failed but site is still created — report it.
				writeJSON(w, http.StatusCreated, map[string]any{
					"ok":          true,
					"domain":      req.Domain,
					"config_path": configPath,
					"ssl_error":   fmt.Sprintf("certbot failed: %s — %s", certErr, certOut),
				})
				return
			}
		}

		writeJSON(w, http.StatusCreated, map[string]any{
			"ok":          true,
			"domain":      req.Domain,
			"config_path": configPath,
		})
	}
}

// handleNginxSiteDelete removes an nginx site configuration.
// POST /nginx/site/delete
func handleNginxSiteDelete() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Domain string `json:"domain"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if body.Domain == "" {
			writeError(w, http.StatusBadRequest, "domain is required")
			return
		}

		// Validate domain name.
		if !validDomainRe.MatchString(body.Domain) || strings.Contains(body.Domain, "..") {
			writeError(w, http.StatusBadRequest, "invalid domain name")
			return
		}

		availablePath := filepath.Join("/etc/nginx/sites-available", body.Domain+".conf")
		enabledPath := filepath.Join("/etc/nginx/sites-enabled", body.Domain+".conf")

		// Verify config exists.
		if _, err := os.Stat(availablePath); os.IsNotExist(err) {
			writeError(w, http.StatusNotFound, fmt.Sprintf("nginx config not found: %s", availablePath))
			return
		}

		// Backup config before removing.
		backupPath := availablePath + ".bak"
		data, err := os.ReadFile(availablePath)
		if err == nil {
			_ = os.WriteFile(backupPath, data, 0644)
		}

		// Remove from sites-enabled.
		os.Remove(enabledPath)

		// Remove from sites-available.
		os.Remove(availablePath)

		// Validate and reload nginx.
		if _, err := runCommand("nginx", "-t"); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("nginx config test failed after removal: %s", err))
			return
		}

		if _, err := runCommand("systemctl", "reload", "nginx"); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("nginx reload failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok": true,
		})
	}
}

// handleNginxSiteToggle enables or disables an nginx site by managing the sites-enabled symlink.
// POST /nginx/site/enable and POST /nginx/site/disable
func handleNginxSiteToggle(enable bool) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Domain string `json:"domain"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if body.Domain == "" {
			writeError(w, http.StatusBadRequest, "domain is required")
			return
		}

		// Validate domain name.
		if !validDomainRe.MatchString(body.Domain) || strings.Contains(body.Domain, "..") {
			writeError(w, http.StatusBadRequest, "invalid domain name")
			return
		}

		availablePath := filepath.Join("/etc/nginx/sites-available", body.Domain+".conf")
		enabledPath := filepath.Join("/etc/nginx/sites-enabled", body.Domain+".conf")

		// Verify config exists in sites-available.
		if _, err := os.Stat(availablePath); os.IsNotExist(err) {
			writeError(w, http.StatusNotFound, fmt.Sprintf("nginx config not found: %s", availablePath))
			return
		}

		if enable {
			// Create symlink if it doesn't already exist.
			if _, err := os.Lstat(enabledPath); err == nil {
				writeJSON(w, http.StatusOK, map[string]any{
					"ok":      true,
					"domain":  body.Domain,
					"enabled": true,
					"message": "already enabled",
				})
				return
			}
			if err := os.Symlink(availablePath, enabledPath); err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to create symlink: %s", err))
				return
			}
		} else {
			// Remove symlink.
			if _, err := os.Lstat(enabledPath); os.IsNotExist(err) {
				writeJSON(w, http.StatusOK, map[string]any{
					"ok":      true,
					"domain":  body.Domain,
					"enabled": false,
					"message": "already disabled",
				})
				return
			}
			if err := os.Remove(enabledPath); err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to remove symlink: %s", err))
				return
			}
		}

		// Reload nginx.
		if _, err := runCommand("systemctl", "reload", "nginx"); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("nginx reload failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":      true,
			"domain":  body.Domain,
			"enabled": enable,
		})
	}
}

// handleNginxSiteConfig reads or writes an nginx site config file.
// GET /nginx/site/{name} — read config
// POST /nginx/site/{name} — write config (validates with nginx -t)
func handleNginxSiteConfig() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		name := r.PathValue("name")
		if name == "" {
			writeError(w, http.StatusBadRequest, "site name required")
			return
		}

		// Validate name — no path traversal.
		if !validDomainRe.MatchString(name) || strings.Contains(name, "..") {
			writeError(w, http.StatusBadRequest, "invalid site name")
			return
		}

		configPath := filepath.Join("/etc/nginx/sites-available", name+".conf")

		switch r.Method {
		case http.MethodGet:
			data, err := os.ReadFile(configPath)
			if err != nil {
				if os.IsNotExist(err) {
					writeError(w, http.StatusNotFound, fmt.Sprintf("config not found: %s", configPath))
				} else {
					writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to read config: %s", err))
				}
				return
			}

			writeJSON(w, http.StatusOK, map[string]any{
				"domain": name,
				"config": string(data),
			})

		case http.MethodPost:
			var body struct {
				Config string `json:"config"`
			}
			if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.Config == "" {
				writeError(w, http.StatusBadRequest, "request body must contain {\"config\":\"...\"}")
				return
			}

			// Backup existing config.
			if existingData, err := os.ReadFile(configPath); err == nil {
				backupPath := configPath + ".bak"
				_ = os.WriteFile(backupPath, existingData, 0644)
			}

			// Write new config.
			if err := os.WriteFile(configPath, []byte(body.Config), 0644); err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to write config: %s", err))
				return
			}

			// Validate with nginx -t.
			if _, err := runCommand("nginx", "-t"); err != nil {
				// Restore backup.
				backupPath := configPath + ".bak"
				if backupData, readErr := os.ReadFile(backupPath); readErr == nil {
					_ = os.WriteFile(configPath, backupData, 0644)
				}
				writeError(w, http.StatusBadRequest, fmt.Sprintf("nginx config validation failed — reverted: %s", err))
				return
			}

			// Reload nginx.
			if _, err := runCommand("systemctl", "reload", "nginx"); err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("nginx reload failed: %s", err))
				return
			}

			writeJSON(w, http.StatusOK, map[string]any{
				"ok":     true,
				"domain": name,
			})

		default:
			writeError(w, http.StatusMethodNotAllowed, "GET or POST only")
		}
	}
}

// handleNginxLogs reads the last N lines of an nginx site's access or error log.
// GET /nginx/logs/{site}?type=access|error&lines=100
func handleNginxLogs() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		site := r.PathValue("site")
		if site == "" {
			writeError(w, http.StatusBadRequest, "site path parameter required")
			return
		}

		// Validate site name.
		if !validDomainRe.MatchString(site) || strings.Contains(site, "..") {
			writeError(w, http.StatusBadRequest, "invalid site name")
			return
		}

		logType := r.URL.Query().Get("type")
		if logType == "" {
			logType = "access"
		}
		if logType != "access" && logType != "error" {
			writeError(w, http.StatusBadRequest, "type must be 'access' or 'error'")
			return
		}

		numLines := 100
		if linesParam := r.URL.Query().Get("lines"); linesParam != "" {
			if n, err := strconv.Atoi(linesParam); err == nil && n > 0 {
				if n > 5000 {
					n = 5000
				}
				numLines = n
			}
		}

		logPath := fmt.Sprintf("/var/www/%s/logs/%s.log", site, logType)

		out, err := runCommand("tail", "-n", strconv.Itoa(numLines), logPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to read log: %s", err))
			return
		}

		var logLines []string
		for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
			if line != "" {
				logLines = append(logLines, line)
			}
		}
		if logLines == nil {
			logLines = []string{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"site":  site,
			"type":  logType,
			"lines": logLines,
			"count": len(logLines),
		})
	}
}

// handleNginxCertbot runs certbot for one or more domains.
// POST /nginx/certbot
func handleNginxCertbot() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Domains []string `json:"domains"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if len(body.Domains) == 0 {
			writeError(w, http.StatusBadRequest, "domains array is required and must not be empty")
			return
		}

		// Validate all domains.
		for _, d := range body.Domains {
			if !validDomainRe.MatchString(d) || strings.Contains(d, "..") {
				writeError(w, http.StatusBadRequest, fmt.Sprintf("invalid domain name: %s", d))
				return
			}
		}

		// Determine webroot from the first domain.
		webroot := fmt.Sprintf("/var/www/%s/html", body.Domains[0])

		// Build certbot args.
		args := []string{"certonly", "--webroot", "-w", webroot, "--non-interactive", "--agree-tos", "--register-unsafely-without-email"}
		for _, d := range body.Domains {
			args = append(args, "-d", d)
		}

		out, err := runCommand("certbot", args...)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("certbot failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"output": strings.TrimSpace(out),
		})
	}
}

// =========================================================================
// 10. Database Management (Extended)
// =========================================================================

// sanitizeDBIdentifier validates a database/table/user identifier.
// Only allows alphanumeric, underscore, hyphen, and dot characters.
func sanitizeDBIdentifier(name string) bool {
	re := regexp.MustCompile(`^[a-zA-Z0-9_.\-]+$`)
	return re.MatchString(name) && !strings.Contains(name, "..")
}

// handleDBExecute executes a write SQL query (INSERT/UPDATE/DELETE).
// POST /db/execute
func handleDBExecute() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Query    string `json:"query"`
			Database string `json:"database"`
			Confirm  bool   `json:"confirm"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.Query == "" {
			writeError(w, http.StatusBadRequest, "request body must contain {\"query\":\"...\", \"database\":\"...\"}")
			return
		}

		// Validate database name if provided.
		if body.Database != "" && !sanitizeDBIdentifier(body.Database) {
			writeError(w, http.StatusBadRequest, "invalid database name")
			return
		}

		// Block DROP DATABASE/TABLE unless confirmed.
		upper := strings.ToUpper(body.Query)
		if (strings.Contains(upper, "DROP DATABASE") || strings.Contains(upper, "DROP TABLE")) && !body.Confirm {
			writeError(w, http.StatusForbidden, "DROP operations require {\"confirm\": true}")
			return
		}

		// Build mariadb command.
		args := []string{"-e", body.Query, "--batch", "--raw"}
		if body.Database != "" {
			args = append(args, body.Database)
		}

		out, err := runCommand("mariadb", args...)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("query failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"output": strings.TrimSpace(out),
		})
	}
}

// handleDBCreateDatabase creates a new MariaDB database.
// POST /db/create-database
func handleDBCreateDatabase() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Name      string `json:"name"`
			Charset   string `json:"charset"`
			Collation string `json:"collation"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.Name == "" {
			writeError(w, http.StatusBadRequest, "request body must contain {\"name\":\"dbname\"}")
			return
		}

		if !sanitizeDBIdentifier(body.Name) {
			writeError(w, http.StatusBadRequest, "invalid database name")
			return
		}

		// Build CREATE DATABASE query.
		query := fmt.Sprintf("CREATE DATABASE `%s`", body.Name)
		if body.Charset != "" {
			if !sanitizeDBIdentifier(body.Charset) {
				writeError(w, http.StatusBadRequest, "invalid charset")
				return
			}
			query += fmt.Sprintf(" CHARACTER SET %s", body.Charset)
		}
		if body.Collation != "" {
			if !sanitizeDBIdentifier(body.Collation) {
				writeError(w, http.StatusBadRequest, "invalid collation")
				return
			}
			query += fmt.Sprintf(" COLLATE %s", body.Collation)
		}

		_, err := runCommand("mariadb", "-e", query)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("CREATE DATABASE failed: %s", err))
			return
		}

		writeJSON(w, http.StatusCreated, map[string]any{
			"ok":   true,
			"name": body.Name,
		})
	}
}

// handleDBDropDatabase drops a MariaDB database after name confirmation.
// POST /db/drop-database
func handleDBDropDatabase() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Name        string `json:"name"`
			ConfirmName string `json:"confirm_name"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.Name == "" {
			writeError(w, http.StatusBadRequest, "request body must contain {\"name\":\"dbname\", \"confirm_name\":\"dbname\"}")
			return
		}

		if body.Name != body.ConfirmName {
			writeError(w, http.StatusBadRequest, "confirm_name must match name")
			return
		}

		if !sanitizeDBIdentifier(body.Name) {
			writeError(w, http.StatusBadRequest, "invalid database name")
			return
		}

		// Reject dropping system databases.
		systemDBs := map[string]bool{
			"mysql":              true,
			"information_schema": true,
			"performance_schema": true,
			"sys":                true,
		}
		if systemDBs[strings.ToLower(body.Name)] {
			writeError(w, http.StatusForbidden, "cannot drop system database")
			return
		}

		query := fmt.Sprintf("DROP DATABASE `%s`", body.Name)
		_, err := runCommand("mariadb", "-e", query)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("DROP DATABASE failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok": true,
		})
	}
}

// handleDBTables lists tables in a database with size and row count info.
// GET /db/tables?database=dbname
func handleDBTables() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		database := r.URL.Query().Get("database")
		if database == "" {
			writeError(w, http.StatusBadRequest, "database query parameter required")
			return
		}

		if !sanitizeDBIdentifier(database) {
			writeError(w, http.StatusBadRequest, "invalid database name")
			return
		}

		query := fmt.Sprintf("SELECT TABLE_NAME, TABLE_ROWS, ROUND((DATA_LENGTH + INDEX_LENGTH)/1024/1024, 2) AS size_mb, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = '%s'", database)
		out, err := runCommand("mariadb", "-e", query, "--batch", "--raw")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("query failed: %s", err))
			return
		}

		type TableEntry struct {
			Name      string  `json:"name"`
			Rows      int     `json:"rows"`
			SizeMB    float64 `json:"size_mb"`
			Engine    string  `json:"engine"`
			Collation string  `json:"collation"`
		}

		var tables []TableEntry
		lines := strings.Split(strings.TrimSpace(out), "\n")
		for i, line := range lines {
			if i == 0 {
				continue // skip header
			}
			fields := strings.Split(line, "\t")
			if len(fields) < 5 {
				continue
			}
			rows, _ := strconv.Atoi(fields[1])
			sizeMB, _ := strconv.ParseFloat(fields[2], 64)
			tables = append(tables, TableEntry{
				Name:      fields[0],
				Rows:      rows,
				SizeMB:    sizeMB,
				Engine:    fields[3],
				Collation: fields[4],
			})
		}

		if tables == nil {
			tables = []TableEntry{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"database": database,
			"tables":   tables,
			"total":    len(tables),
		})
	}
}

// handleDBColumns lists columns for a specific table.
// GET /db/columns?database=db&table=tbl
func handleDBColumns() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		database := r.URL.Query().Get("database")
		table := r.URL.Query().Get("table")
		if database == "" || table == "" {
			writeError(w, http.StatusBadRequest, "database and table query parameters required")
			return
		}

		if !sanitizeDBIdentifier(database) || !sanitizeDBIdentifier(table) {
			writeError(w, http.StatusBadRequest, "invalid database or table name")
			return
		}

		query := fmt.Sprintf("SHOW COLUMNS FROM `%s`.`%s`", database, table)
		out, err := runCommand("mariadb", "-e", query, "--batch", "--raw")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("query failed: %s", err))
			return
		}

		type ColumnEntry struct {
			Field   string `json:"field"`
			Type    string `json:"type"`
			Null    string `json:"null"`
			Key     string `json:"key"`
			Default string `json:"default"`
			Extra   string `json:"extra"`
		}

		var columns []ColumnEntry
		lines := strings.Split(strings.TrimSpace(out), "\n")
		for i, line := range lines {
			if i == 0 {
				continue // skip header
			}
			fields := strings.Split(line, "\t")
			if len(fields) < 6 {
				continue
			}
			columns = append(columns, ColumnEntry{
				Field:   fields[0],
				Type:    fields[1],
				Null:    fields[2],
				Key:     fields[3],
				Default: fields[4],
				Extra:   fields[5],
			})
		}

		if columns == nil {
			columns = []ColumnEntry{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"table":   table,
			"columns": columns,
		})
	}
}

// handleDBUsers lists MariaDB user accounts.
// GET /db/users
func handleDBUsers() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		query := "SELECT User, Host, plugin FROM mysql.user ORDER BY User"
		out, err := runCommand("mariadb", "-e", query, "--batch", "--raw")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("query failed: %s", err))
			return
		}

		type DBUserEntry struct {
			User       string `json:"user"`
			Host       string `json:"host"`
			AuthPlugin string `json:"auth_plugin"`
		}

		var users []DBUserEntry
		lines := strings.Split(strings.TrimSpace(out), "\n")
		for i, line := range lines {
			if i == 0 {
				continue // skip header
			}
			fields := strings.Split(line, "\t")
			if len(fields) < 3 {
				continue
			}
			users = append(users, DBUserEntry{
				User:       fields[0],
				Host:       fields[1],
				AuthPlugin: fields[2],
			})
		}

		if users == nil {
			users = []DBUserEntry{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"users": users,
			"total": len(users),
		})
	}
}

// handleDBCreateUser creates a new MariaDB user with optional privileges.
// POST /db/create-user
func handleDBCreateUser() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Username   string `json:"username"`
			Host       string `json:"host"`
			Password   string `json:"password"`
			Privileges string `json:"privileges"`
			Database   string `json:"database"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if body.Username == "" || body.Password == "" {
			writeError(w, http.StatusBadRequest, "username and password are required")
			return
		}

		if !sanitizeDBIdentifier(body.Username) {
			writeError(w, http.StatusBadRequest, "invalid username")
			return
		}

		if body.Host == "" {
			body.Host = "localhost"
		}
		if !sanitizeDBIdentifier(body.Host) && body.Host != "%" {
			writeError(w, http.StatusBadRequest, "invalid host")
			return
		}

		// Reject shell-injection characters in password.
		if strings.ContainsAny(body.Password, "';`\\") {
			writeError(w, http.StatusBadRequest, "password contains invalid characters")
			return
		}

		// Create user.
		createQuery := fmt.Sprintf("CREATE USER '%s'@'%s' IDENTIFIED BY '%s'", body.Username, body.Host, body.Password)
		if _, err := runCommand("mariadb", "-e", createQuery); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("CREATE USER failed: %s", err))
			return
		}

		// Grant privileges if specified.
		if body.Privileges != "" && body.Database != "" {
			if !sanitizeDBIdentifier(body.Database) {
				writeError(w, http.StatusBadRequest, "invalid database name for grants")
				return
			}
			// Validate privileges — allow only known privilege keywords.
			allowedPrivileges := map[string]bool{
				"ALL PRIVILEGES": true, "ALL": true, "SELECT": true, "INSERT": true,
				"UPDATE": true, "DELETE": true, "CREATE": true, "DROP": true,
				"ALTER": true, "INDEX": true, "REFERENCES": true, "EXECUTE": true,
				"CREATE TEMPORARY TABLES": true, "LOCK TABLES": true,
				"CREATE VIEW": true, "SHOW VIEW": true, "CREATE ROUTINE": true,
				"ALTER ROUTINE": true, "EVENT": true, "TRIGGER": true,
			}
			privUpper := strings.ToUpper(strings.TrimSpace(body.Privileges))
			if !allowedPrivileges[privUpper] {
				writeError(w, http.StatusBadRequest, fmt.Sprintf("unsupported privilege: %s", body.Privileges))
				return
			}

			grantQuery := fmt.Sprintf("GRANT %s ON `%s`.* TO '%s'@'%s'", privUpper, body.Database, body.Username, body.Host)
			if _, err := runCommand("mariadb", "-e", grantQuery); err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("GRANT failed: %s", err))
				return
			}

			// Flush privileges.
			if _, err := runCommand("mariadb", "-e", "FLUSH PRIVILEGES"); err != nil {
				_ = err // non-fatal
			}
		}

		writeJSON(w, http.StatusCreated, map[string]any{
			"ok": true,
		})
	}
}

// handleDBDropUser drops a MariaDB user.
// POST /db/drop-user
func handleDBDropUser() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Username string `json:"username"`
			Host     string `json:"host"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if body.Username == "" {
			writeError(w, http.StatusBadRequest, "username is required")
			return
		}

		if !sanitizeDBIdentifier(body.Username) {
			writeError(w, http.StatusBadRequest, "invalid username")
			return
		}

		if body.Host == "" {
			body.Host = "localhost"
		}
		if !sanitizeDBIdentifier(body.Host) && body.Host != "%" {
			writeError(w, http.StatusBadRequest, "invalid host")
			return
		}

		// Reject dropping root.
		if body.Username == "root" {
			writeError(w, http.StatusForbidden, "cannot drop root user")
			return
		}

		query := fmt.Sprintf("DROP USER '%s'@'%s'", body.Username, body.Host)
		if _, err := runCommand("mariadb", "-e", query); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("DROP USER failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok": true,
		})
	}
}

// handleDBReplication returns MariaDB replication status.
// GET /db/replication
func handleDBReplication() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out, err := runCommand("mariadb", "-e", "SHOW SLAVE STATUS\\G")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("SHOW SLAVE STATUS failed: %s", err))
			return
		}

		// Parse key=value pairs from \G format.
		result := map[string]any{
			"io_running":     "",
			"sql_running":    "",
			"seconds_behind": nil,
			"gtid_position":  "",
			"last_error":     "",
		}

		for _, line := range strings.Split(out, "\n") {
			line = strings.TrimSpace(line)
			parts := strings.SplitN(line, ": ", 2)
			if len(parts) != 2 {
				continue
			}
			key := strings.TrimSpace(parts[0])
			val := strings.TrimSpace(parts[1])

			switch key {
			case "Slave_IO_Running":
				result["io_running"] = val
			case "Slave_SQL_Running":
				result["sql_running"] = val
			case "Seconds_Behind_Master":
				if val != "NULL" {
					if n, err := strconv.Atoi(val); err == nil {
						result["seconds_behind"] = n
					}
				}
			case "Gtid_Slave_Pos", "Gtid_IO_Pos":
				if val != "" {
					result["gtid_position"] = val
				}
			case "Last_Error":
				result["last_error"] = val
			}
		}

		writeJSON(w, http.StatusOK, result)
	}
}

// handleDBReplicationAction performs a replication control action.
// POST /db/replication/action
func handleDBReplicationAction() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Action string `json:"action"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		var query string
		switch body.Action {
		case "start":
			query = "START SLAVE"
		case "stop":
			query = "STOP SLAVE"
		case "skip":
			query = "SET GLOBAL sql_slave_skip_counter=1; START SLAVE"
		case "reset":
			query = "RESET SLAVE"
		default:
			writeError(w, http.StatusBadRequest, fmt.Sprintf("unsupported action: %s (valid: start, stop, skip, reset)", body.Action))
			return
		}

		out, err := runCommand("mariadb", "-e", query)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("replication action %q failed: %s", body.Action, err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"action": body.Action,
			"output": strings.TrimSpace(out),
		})
	}
}

// handleDBBackup dumps a database to a SQL file.
// POST /db/backup
func handleDBBackup() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Database string `json:"database"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.Database == "" {
			writeError(w, http.StatusBadRequest, "request body must contain {\"database\":\"dbname\"}")
			return
		}

		if !sanitizeDBIdentifier(body.Database) {
			writeError(w, http.StatusBadRequest, "invalid database name")
			return
		}

		timestamp := time.Now().Format("20060102-150405")
		dumpFile := fmt.Sprintf("/tmp/%s-%s.sql", body.Database, timestamp)

		// Run mariadb-dump with --single-transaction for consistent backups.
		_, err := runCommand("bash", "-c",
			fmt.Sprintf("mariadb-dump --single-transaction %s > %s", body.Database, dumpFile))
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("backup failed: %s", err))
			return
		}

		// Get file size.
		fileInfo, err := os.Stat(dumpFile)
		size := ""
		if err == nil {
			sizeMB := float64(fileInfo.Size()) / 1024 / 1024
			size = fmt.Sprintf("%.2f MB", sizeMB)
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":   true,
			"file": dumpFile,
			"size": size,
		})
	}
}

// handleDBProcesslist returns the current MariaDB process list.
// GET /db/processlist
func handleDBProcesslist() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out, err := runCommand("mariadb", "-e", "SHOW PROCESSLIST", "--batch", "--raw")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("SHOW PROCESSLIST failed: %s", err))
			return
		}

		type ProcessEntry struct {
			ID      string `json:"id"`
			User    string `json:"user"`
			Host    string `json:"host"`
			DB      string `json:"db"`
			Command string `json:"command"`
			Time    string `json:"time"`
			State   string `json:"state"`
			Info    string `json:"info"`
		}

		var processes []ProcessEntry
		lines := strings.Split(strings.TrimSpace(out), "\n")
		for i, line := range lines {
			if i == 0 {
				continue // skip header
			}
			fields := strings.Split(line, "\t")
			if len(fields) < 8 {
				continue
			}
			processes = append(processes, ProcessEntry{
				ID:      fields[0],
				User:    fields[1],
				Host:    fields[2],
				DB:      fields[3],
				Command: fields[4],
				Time:    fields[5],
				State:   fields[6],
				Info:    fields[7],
			})
		}

		if processes == nil {
			processes = []ProcessEntry{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"processes": processes,
			"total":     len(processes),
		})
	}
}

// =========================================================================
// Users
// =========================================================================

// handleUsers — GET /users
// Lists real users (UID >= 1000) with group memberships and last login.
func handleUsers() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Read /etc/passwd.
		passwdFile, err := os.Open("/etc/passwd")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("cannot read /etc/passwd: %s", err))
			return
		}
		defer passwdFile.Close()

		var users []UserInfo
		scanner := bufio.NewScanner(passwdFile)
		for scanner.Scan() {
			line := scanner.Text()
			if strings.HasPrefix(line, "#") || line == "" {
				continue
			}

			// Format: username:password:uid:gid:gecos:home:shell
			fields := strings.Split(line, ":")
			if len(fields) < 7 {
				continue
			}

			uid, _ := strconv.Atoi(fields[2])
			if uid < 1000 {
				continue // skip system accounts
			}

			gid, _ := strconv.Atoi(fields[3])
			username := fields[0]
			home := fields[5]
			shell := fields[6]

			// Get groups.
			var groups []string
			groupsOut, err := runCommand("id", "-nG", username)
			if err == nil {
				groups = strings.Fields(strings.TrimSpace(groupsOut))
			}
			if groups == nil {
				groups = []string{}
			}

			// Get last login.
			lastLogin := "never"
			lastlogOut, err := runCommand("lastlog", "-u", username)
			if err == nil {
				// lastlog output has a header line then data line.
				lines := strings.Split(strings.TrimSpace(lastlogOut), "\n")
				if len(lines) >= 2 {
					dataLine := strings.TrimSpace(lines[1])
					if strings.Contains(dataLine, "**Never logged in**") {
						lastLogin = "never"
					} else {
						// Format: Username  Port  From  Latest
						// The "Latest" field is the rest after the third column.
						parts := strings.Fields(dataLine)
						if len(parts) >= 4 {
							// Rejoin everything after the first 3 fields (user, port, from) as the date.
							lastLogin = strings.Join(parts[3:], " ")
						}
					}
				}
			}

			users = append(users, UserInfo{
				Username:  username,
				UID:       uid,
				GID:       gid,
				Home:      home,
				Shell:     shell,
				Groups:    groups,
				LastLogin: lastLogin,
			})
		}

		if users == nil {
			users = []UserInfo{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"users": users,
			"total": len(users),
		})
	}
}
