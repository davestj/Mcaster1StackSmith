package main

import (
	"bufio"
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// --- DNS Types ---

// DNSZone holds metadata about a BIND9 zone.
type DNSZone struct {
	Domain      string `json:"domain"`
	File        string `json:"file"`
	Serial      string `json:"serial"`
	RecordCount int    `json:"record_count"`
	Type        string `json:"type"` // master, slave, forward
}

// DNSRecord holds a single parsed DNS resource record.
type DNSRecord struct {
	Name     string `json:"name"`
	TTL      string `json:"ttl,omitempty"`
	Class    string `json:"class"`
	Type     string `json:"type"`
	Value    string `json:"value"`
	Priority int    `json:"priority,omitempty"` // MX, SRV
}

// DNSRecordAddRequest is the JSON body for adding a DNS record.
type DNSRecordAddRequest struct {
	Domain   string `json:"domain"`
	Name     string `json:"name"`
	TTL      string `json:"ttl"`
	Type     string `json:"type"`
	Value    string `json:"value"`
	Priority int    `json:"priority,omitempty"`
}

// DNSRecordDeleteRequest is the JSON body for deleting a DNS record.
type DNSRecordDeleteRequest struct {
	Domain string `json:"domain"`
	Name   string `json:"name"`
	Type   string `json:"type"`
	Value  string `json:"value"`
}

// DNSRecordEditRequest is the JSON body for editing a DNS record.
type DNSRecordEditRequest struct {
	Domain      string `json:"domain"`
	OldName     string `json:"old_name"`
	OldType     string `json:"old_type"`
	OldValue    string `json:"old_value"`
	NewName     string `json:"new_name"`
	NewTTL      string `json:"new_ttl"`
	NewType     string `json:"new_type"`
	NewValue    string `json:"new_value"`
	NewPriority int    `json:"new_priority,omitempty"`
}

// DNSZoneCreateRequest is the JSON body for creating a zone.
type DNSZoneCreateRequest struct {
	Domain     string `json:"domain"`
	AdminEmail string `json:"admin_email"`
}

// DNSZoneActionRequest is the JSON body for zone reload/transfer/delete.
type DNSZoneActionRequest struct {
	Domain string `json:"domain"`
}

// DNSQueryLogToggleRequest is the JSON body for toggling query logging.
type DNSQueryLogToggleRequest struct {
	Enabled bool `json:"enabled"`
}

// DNSQueryLogEntry holds a parsed query log entry.
type DNSQueryLogEntry struct {
	Timestamp string `json:"timestamp"`
	Client    string `json:"client"`
	Query     string `json:"query"`
	Type      string `json:"type"`
	Class     string `json:"class"`
}

// DNSSerialCheck holds serial comparison between nameservers.
type DNSSerialCheck struct {
	Domain    string `json:"domain"`
	NS0Serial string `json:"ns0_serial"`
	NS1Serial string `json:"ns1_serial"`
	InSync    bool   `json:"in_sync"`
}

// --- Config ---

const (
	bindZonesDir       = "/etc/bind/zones"
	namedConfLocalPath = "/etc/bind/named.conf.local"
	ns0Address         = "15.204.91.208"
	ns1Address         = "135.148.27.174"
)

// --- Domain validation ---

// validateDomainName checks a domain name for path traversal, injection, and format.
// Uses domainNameRe declared in mail.go.
func validateDomainName(domain string) error {
	if domain == "" {
		return fmt.Errorf("domain name is required")
	}
	// Reject path traversal and injection characters.
	if strings.ContainsAny(domain, "/\\ \t;|`\x00'\"$(){}[]") {
		return fmt.Errorf("domain contains forbidden characters")
	}
	if strings.Contains(domain, "..") {
		return fmt.Errorf("domain contains path traversal sequence")
	}
	if !domainNameRe.MatchString(domain) {
		return fmt.Errorf("invalid domain name format: %s", domain)
	}
	if len(domain) > 253 {
		return fmt.Errorf("domain name exceeds maximum length")
	}
	return nil
}

// zoneFilePath returns the absolute path for a zone file, validating it stays within bindZonesDir.
func zoneFilePath(domain string) (string, error) {
	if err := validateDomainName(domain); err != nil {
		return "", err
	}
	path := filepath.Join(bindZonesDir, "db."+domain)
	cleaned := filepath.Clean(path)
	if !strings.HasPrefix(cleaned, bindZonesDir+"/") {
		return "", fmt.Errorf("zone file path escapes zones directory")
	}
	return cleaned, nil
}

// --- SOA serial helpers ---

// incrementSOASerial reads the current serial and returns the next one.
// If the serial is in YYYYMMDDNN format and today matches, increment NN.
// Otherwise, set to today's date + "01".
func incrementSOASerial(currentSerial string) string {
	today := time.Now().Format("20060102")
	currentSerial = strings.TrimSpace(currentSerial)

	if len(currentSerial) == 10 {
		datePrefix := currentSerial[:8]
		nnStr := currentSerial[8:10]
		nn, err := strconv.Atoi(nnStr)
		if err == nil && datePrefix == today {
			return fmt.Sprintf("%s%02d", today, nn+1)
		}
	}
	return today + "01"
}

// updateSOASerial reads a zone file, finds and increments the SOA serial, and writes it back.
// Returns the new serial.
func updateSOASerial(zonePath string) (string, error) {
	data, err := os.ReadFile(zonePath)
	if err != nil {
		return "", fmt.Errorf("failed to read zone file: %w", err)
	}

	lines := strings.Split(string(data), "\n")
	serialRe := regexp.MustCompile(`^\s*(\d{8,10})\s*;\s*[Ss]erial`)
	newSerial := ""

	for i, line := range lines {
		if m := serialRe.FindStringSubmatch(line); len(m) >= 2 {
			oldSerial := m[1]
			newSerial = incrementSOASerial(oldSerial)
			lines[i] = strings.Replace(line, oldSerial, newSerial, 1)
			break
		}
	}

	if newSerial == "" {
		return "", fmt.Errorf("SOA serial not found in zone file")
	}

	if err := os.WriteFile(zonePath, []byte(strings.Join(lines, "\n")), 0644); err != nil {
		return "", fmt.Errorf("failed to write zone file: %w", err)
	}
	return newSerial, nil
}

// extractSOASerial reads a zone file and extracts the SOA serial number.
func extractSOASerial(zonePath string) string {
	data, err := os.ReadFile(zonePath)
	if err != nil {
		return ""
	}
	serialRe := regexp.MustCompile(`^\s*(\d{8,10})\s*;\s*[Ss]erial`)
	for _, line := range strings.Split(string(data), "\n") {
		if m := serialRe.FindStringSubmatch(line); len(m) >= 2 {
			return m[1]
		}
	}
	return ""
}

// --- Zone file parsing ---

// parseZoneRecords reads a zone file and extracts all DNS records.
func parseZoneRecords(zonePath string) ([]DNSRecord, error) {
	data, err := os.ReadFile(zonePath)
	if err != nil {
		return nil, fmt.Errorf("failed to read zone file: %w", err)
	}

	var records []DNSRecord
	lines := strings.Split(string(data), "\n")

	// Track multi-line records (parenthesized).
	inParens := false
	var multiLineRecord string

	recordRe := regexp.MustCompile(`^\s*(\S+)\s+(?:(\d+)\s+)?(?:(IN|CH|HS|ANY)\s+)?(A|AAAA|CNAME|MX|NS|TXT|SRV|PTR|SOA|CAA|DKIM|SPF|DNSKEY|NAPTR|TLSA|SSHFP)\s+(.+)$`)

	for _, line := range lines {
		trimmed := strings.TrimSpace(line)

		// Skip empty lines and comments.
		if trimmed == "" || strings.HasPrefix(trimmed, ";") {
			continue
		}

		// Handle multi-line records (SOA in parentheses).
		if inParens {
			multiLineRecord += " " + trimmed
			if strings.Contains(trimmed, ")") {
				inParens = false
				// Process the accumulated multi-line record.
				rec := parseRecordLine(multiLineRecord, recordRe)
				if rec != nil {
					records = append(records, *rec)
				}
				multiLineRecord = ""
			}
			continue
		}

		if strings.Contains(trimmed, "(") && !strings.Contains(trimmed, ")") {
			inParens = true
			multiLineRecord = trimmed
			continue
		}

		// Skip $ORIGIN, $TTL directives.
		if strings.HasPrefix(trimmed, "$") {
			continue
		}

		rec := parseRecordLine(trimmed, recordRe)
		if rec != nil {
			records = append(records, *rec)
		}
	}

	return records, nil
}

// parseRecordLine parses a single DNS record line.
func parseRecordLine(line string, re *regexp.Regexp) *DNSRecord {
	m := re.FindStringSubmatch(line)
	if m == nil {
		return nil
	}

	rec := &DNSRecord{
		Name:  m[1],
		TTL:   m[2],
		Class: m[3],
		Type:  m[4],
		Value: strings.TrimSpace(m[5]),
	}

	if rec.Class == "" {
		rec.Class = "IN"
	}

	// Parse priority for MX and SRV records.
	if rec.Type == "MX" || rec.Type == "SRV" {
		parts := strings.Fields(rec.Value)
		if len(parts) >= 2 {
			if pri, err := strconv.Atoi(parts[0]); err == nil {
				rec.Priority = pri
				rec.Value = strings.Join(parts[1:], " ")
			}
		}
	}

	return rec
}

// countZoneRecords counts meaningful (non-comment, non-empty) lines in a zone file.
func countZoneRecords(zonePath string) int {
	data, err := os.ReadFile(zonePath)
	if err != nil {
		return 0
	}
	count := 0
	for _, line := range strings.Split(string(data), "\n") {
		trimmed := strings.TrimSpace(line)
		if trimmed == "" || strings.HasPrefix(trimmed, ";") || strings.HasPrefix(trimmed, "$") {
			continue
		}
		count++
	}
	return count
}

// --- Zone template ---

// generateZoneFile creates a new zone file from a SOA template.
func generateZoneFile(domain, adminEmail string) string {
	serial := time.Now().Format("20060102") + "01"
	// Convert admin email: replace first @ with .
	admin := strings.Replace(adminEmail, "@", ".", 1)
	if !strings.HasSuffix(admin, ".") {
		admin += "."
	}

	return fmt.Sprintf(`$TTL 86400
@    IN    SOA    ns0.mcaster1.com. %s (
                  %s ; Serial
                  3600       ; Refresh
                  1800       ; Retry
                  604800     ; Expire
                  86400 )    ; Minimum TTL

; Name servers
@    IN    NS     ns0.mcaster1.com.
@    IN    NS     ns1.mcaster1.com.

; A records
@    IN    A      %s
www  IN    CNAME  %s.
`, admin, serial, ns0Address, domain)
}

// --- Route registration ---

// registerDNSRoutes registers all DNS management endpoints on the given mux.
func registerDNSRoutes(mux *http.ServeMux) {
	mux.HandleFunc("GET /dns/zones", handleDNSZones())
	mux.HandleFunc("GET /dns/zone/{name}", handleDNSZoneDetail())
	mux.HandleFunc("POST /dns/zone/create", handleDNSZoneCreate())
	mux.HandleFunc("POST /dns/zone/delete", handleDNSZoneDelete())
	mux.HandleFunc("POST /dns/record/add", handleDNSRecordAdd())
	mux.HandleFunc("POST /dns/record/delete", handleDNSRecordDelete())
	mux.HandleFunc("POST /dns/record/edit", handleDNSRecordEdit())
	mux.HandleFunc("POST /dns/zone/reload", handleDNSZoneReload())
	mux.HandleFunc("POST /dns/zone/transfer", handleDNSZoneTransfer())
	mux.HandleFunc("GET /dns/stats", handleDNSStats())
	mux.HandleFunc("GET /dns/querylog", handleDNSQueryLog())
	mux.HandleFunc("POST /dns/querylog/toggle", handleDNSQueryLogToggle())
	mux.HandleFunc("GET /dns/health", handleDNSHealth())
	mux.HandleFunc("GET /dns/serial-check", handleDNSSerialCheck())
}

// --- Handlers ---

// handleDNSZones lists all BIND9 zones with metadata.
func handleDNSZones() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		zones := make([]DNSZone, 0)

		// Try named-checkconf -l first for authoritative zone listing.
		out, err := runCommand("named-checkconf", "-l")
		if err == nil && strings.TrimSpace(out) != "" {
			for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
				line = strings.TrimSpace(line)
				if line == "" {
					continue
				}
				// Format: zone_name class type [options]
				fields := strings.Fields(line)
				if len(fields) < 3 {
					continue
				}
				domain := strings.TrimSuffix(fields[0], ".")
				zoneType := fields[2]

				zonePath := filepath.Join(bindZonesDir, "db."+domain)
				serial := extractSOASerial(zonePath)
				recCount := countZoneRecords(zonePath)

				zones = append(zones, DNSZone{
					Domain:      domain,
					File:        zonePath,
					Serial:      serial,
					RecordCount: recCount,
					Type:        zoneType,
				})
			}
		} else {
			// Fallback: list zone files from /etc/bind/zones/.
			entries, err := os.ReadDir(bindZonesDir)
			if err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to list zone directory: %s", err))
				return
			}

			for _, e := range entries {
				name := e.Name()
				if !strings.HasPrefix(name, "db.") || e.IsDir() {
					continue
				}
				domain := strings.TrimPrefix(name, "db.")
				zonePath := filepath.Join(bindZonesDir, name)
				serial := extractSOASerial(zonePath)
				recCount := countZoneRecords(zonePath)

				zones = append(zones, DNSZone{
					Domain:      domain,
					File:        zonePath,
					Serial:      serial,
					RecordCount: recCount,
					Type:        "master",
				})
			}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"zones": zones,
			"total": len(zones),
		})
	}
}

// handleDNSZoneDetail reads and parses all records from a zone file.
func handleDNSZoneDetail() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		domain := r.PathValue("name")
		zonePath, err := zoneFilePath(domain)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}

		if _, err := os.Stat(zonePath); os.IsNotExist(err) {
			writeError(w, http.StatusNotFound, fmt.Sprintf("zone file not found: %s", zonePath))
			return
		}

		records, err := parseZoneRecords(zonePath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, err.Error())
			return
		}
		if records == nil {
			records = []DNSRecord{}
		}

		serial := extractSOASerial(zonePath)

		writeJSON(w, http.StatusOK, map[string]any{
			"domain":       domain,
			"file":         zonePath,
			"serial":       serial,
			"records":      records,
			"record_count": len(records),
		})
	}
}

// handleDNSZoneCreate creates a new zone file and adds it to named.conf.local.
func handleDNSZoneCreate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req DNSZoneCreateRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if req.AdminEmail == "" {
			writeError(w, http.StatusBadRequest, "admin_email is required")
			return
		}

		zonePath, err := zoneFilePath(req.Domain)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}

		// Check if zone file already exists.
		if _, err := os.Stat(zonePath); err == nil {
			writeError(w, http.StatusConflict, fmt.Sprintf("zone file already exists: %s", zonePath))
			return
		}

		// Ensure the zones directory exists.
		if err := os.MkdirAll(bindZonesDir, 0755); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to create zones directory: %s", err))
			return
		}

		// Write the zone file from template.
		content := generateZoneFile(req.Domain, req.AdminEmail)
		if err := os.WriteFile(zonePath, []byte(content), 0644); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to write zone file: %s", err))
			return
		}

		// Add zone declaration to named.conf.local.
		zoneDecl := fmt.Sprintf(`
zone "%s" {
    type master;
    file "%s";
    allow-transfer { %s; };
};
`, req.Domain, zonePath, ns1Address)

		if err := appendToFile(namedConfLocalPath, zoneDecl); err != nil {
			// Clean up the zone file on failure.
			os.Remove(zonePath)
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to update named.conf.local: %s", err))
			return
		}

		// Validate the zone file.
		if _, err := runCommand("named-checkzone", req.Domain, zonePath); err != nil {
			// Revert: remove zone file and the conf entry.
			os.Remove(zonePath)
			removeZoneFromConf(req.Domain)
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("zone validation failed: %s", err))
			return
		}

		// Validate overall BIND config.
		if _, err := runCommand("named-checkconf"); err != nil {
			os.Remove(zonePath)
			removeZoneFromConf(req.Domain)
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("named-checkconf failed after adding zone: %s", err))
			return
		}

		// Reload BIND.
		if _, err := runCommand("rndc", "reload"); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("zone created but rndc reload failed: %s", err))
			return
		}

		writeJSON(w, http.StatusCreated, map[string]string{
			"status": "ok",
			"domain": req.Domain,
			"file":   zonePath,
		})
	}
}

// handleDNSZoneDelete removes a zone file (with backup) and its named.conf.local entry.
func handleDNSZoneDelete() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req DNSZoneActionRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		zonePath, err := zoneFilePath(req.Domain)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}

		// Backup the zone file before removing.
		if _, err := os.Stat(zonePath); err == nil {
			bakPath := zonePath + ".bak"
			data, readErr := os.ReadFile(zonePath)
			if readErr == nil {
				os.WriteFile(bakPath, data, 0644)
			}
			if err := os.Remove(zonePath); err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to remove zone file: %s", err))
				return
			}
		} else if !os.IsNotExist(err) {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to stat zone file: %s", err))
			return
		}

		// Remove zone from named.conf.local.
		if err := removeZoneFromConf(req.Domain); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to update named.conf.local: %s", err))
			return
		}

		// Reload BIND.
		if _, err := runCommand("rndc", "reload"); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("zone removed but rndc reload failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]string{
			"status": "ok",
			"domain": req.Domain,
		})
	}
}

// handleDNSRecordAdd appends a record to a zone file, increments the serial, validates, and reloads.
func handleDNSRecordAdd() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req DNSRecordAddRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if req.Name == "" || req.Type == "" || req.Value == "" {
			writeError(w, http.StatusBadRequest, "name, type, and value are required")
			return
		}

		zonePath, err := zoneFilePath(req.Domain)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}

		if _, err := os.Stat(zonePath); os.IsNotExist(err) {
			writeError(w, http.StatusNotFound, fmt.Sprintf("zone file not found: %s", zonePath))
			return
		}

		// Read current zone for revert on validation failure.
		originalData, err := os.ReadFile(zonePath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to read zone file: %s", err))
			return
		}

		// Build the record line.
		ttl := req.TTL
		if ttl == "" {
			ttl = "3600"
		}
		var recordLine string
		if req.Type == "MX" || req.Type == "SRV" {
			recordLine = fmt.Sprintf("%s    %s    IN    %s    %d %s\n", req.Name, ttl, req.Type, req.Priority, req.Value)
		} else {
			recordLine = fmt.Sprintf("%s    %s    IN    %s    %s\n", req.Name, ttl, req.Type, req.Value)
		}

		// Append record to zone file.
		if err := appendToFile(zonePath, recordLine); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to append record: %s", err))
			return
		}

		// Increment SOA serial.
		newSerial, err := updateSOASerial(zonePath)
		if err != nil {
			// Revert zone file.
			os.WriteFile(zonePath, originalData, 0644)
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to update serial: %s", err))
			return
		}

		// Validate with named-checkzone.
		if _, err := runCommand("named-checkzone", req.Domain, zonePath); err != nil {
			// Revert zone file.
			os.WriteFile(zonePath, originalData, 0644)
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("zone validation failed — changes reverted: %s", err))
			return
		}

		// Reload zone.
		if _, err := runCommand("rndc", "reload", req.Domain); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("record added but rndc reload failed: %s", err))
			return
		}

		writeJSON(w, http.StatusCreated, map[string]any{
			"status": "ok",
			"serial": newSerial,
			"record": map[string]any{
				"name":     req.Name,
				"ttl":      ttl,
				"class":    "IN",
				"type":     req.Type,
				"value":    req.Value,
				"priority": req.Priority,
			},
		})
	}
}

// handleDNSRecordDelete removes a matching record from a zone file, increments serial, validates, and reloads.
func handleDNSRecordDelete() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req DNSRecordDeleteRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if req.Name == "" || req.Type == "" || req.Value == "" {
			writeError(w, http.StatusBadRequest, "name, type, and value are required")
			return
		}

		zonePath, err := zoneFilePath(req.Domain)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}

		if _, err := os.Stat(zonePath); os.IsNotExist(err) {
			writeError(w, http.StatusNotFound, fmt.Sprintf("zone file not found: %s", zonePath))
			return
		}

		// Read current zone for revert.
		originalData, err := os.ReadFile(zonePath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to read zone file: %s", err))
			return
		}

		// Remove matching record line(s).
		lines := strings.Split(string(originalData), "\n")
		var kept []string
		removed := 0
		for _, line := range lines {
			trimmed := strings.TrimSpace(line)
			if matchesRecord(trimmed, req.Name, req.Type, req.Value) {
				removed++
				continue
			}
			kept = append(kept, line)
		}

		if removed == 0 {
			writeError(w, http.StatusNotFound, "no matching record found")
			return
		}

		if err := os.WriteFile(zonePath, []byte(strings.Join(kept, "\n")), 0644); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to write zone file: %s", err))
			return
		}

		// Increment SOA serial.
		if _, err := updateSOASerial(zonePath); err != nil {
			os.WriteFile(zonePath, originalData, 0644)
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to update serial: %s", err))
			return
		}

		// Validate.
		if _, err := runCommand("named-checkzone", req.Domain, zonePath); err != nil {
			os.WriteFile(zonePath, originalData, 0644)
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("zone validation failed — changes reverted: %s", err))
			return
		}

		// Reload.
		if _, err := runCommand("rndc", "reload", req.Domain); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("record deleted but rndc reload failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"status":  "ok",
			"removed": removed,
		})
	}
}

// handleDNSRecordEdit finds and replaces a record in a zone file, increments serial, validates, and reloads.
func handleDNSRecordEdit() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req DNSRecordEditRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if req.OldName == "" || req.OldType == "" || req.OldValue == "" {
			writeError(w, http.StatusBadRequest, "old_name, old_type, and old_value are required")
			return
		}
		if req.NewName == "" || req.NewType == "" || req.NewValue == "" {
			writeError(w, http.StatusBadRequest, "new_name, new_type, and new_value are required")
			return
		}

		zonePath, err := zoneFilePath(req.Domain)
		if err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}

		if _, err := os.Stat(zonePath); os.IsNotExist(err) {
			writeError(w, http.StatusNotFound, fmt.Sprintf("zone file not found: %s", zonePath))
			return
		}

		// Read current zone for revert.
		originalData, err := os.ReadFile(zonePath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to read zone file: %s", err))
			return
		}

		// Find and replace the matching record.
		lines := strings.Split(string(originalData), "\n")
		var updated []string
		replaced := false
		newTTL := req.NewTTL
		if newTTL == "" {
			newTTL = "3600"
		}

		for _, line := range lines {
			trimmed := strings.TrimSpace(line)
			if !replaced && matchesRecord(trimmed, req.OldName, req.OldType, req.OldValue) {
				// Build replacement line.
				var newLine string
				if req.NewType == "MX" || req.NewType == "SRV" {
					newLine = fmt.Sprintf("%s    %s    IN    %s    %d %s", req.NewName, newTTL, req.NewType, req.NewPriority, req.NewValue)
				} else {
					newLine = fmt.Sprintf("%s    %s    IN    %s    %s", req.NewName, newTTL, req.NewType, req.NewValue)
				}
				updated = append(updated, newLine)
				replaced = true
				continue
			}
			updated = append(updated, line)
		}

		if !replaced {
			writeError(w, http.StatusNotFound, "no matching record found to edit")
			return
		}

		if err := os.WriteFile(zonePath, []byte(strings.Join(updated, "\n")), 0644); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to write zone file: %s", err))
			return
		}

		// Increment SOA serial.
		newSerial, err := updateSOASerial(zonePath)
		if err != nil {
			os.WriteFile(zonePath, originalData, 0644)
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to update serial: %s", err))
			return
		}

		// Validate.
		if _, err := runCommand("named-checkzone", req.Domain, zonePath); err != nil {
			os.WriteFile(zonePath, originalData, 0644)
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("zone validation failed — changes reverted: %s", err))
			return
		}

		// Reload.
		if _, err := runCommand("rndc", "reload", req.Domain); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("record edited but rndc reload failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"status": "ok",
			"serial": newSerial,
		})
	}
}

// handleDNSZoneReload reloads a specific zone via rndc.
func handleDNSZoneReload() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req DNSZoneActionRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if err := validateDomainName(req.Domain); err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}

		out, err := runCommand("rndc", "reload", req.Domain)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("rndc reload failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]string{
			"status": "ok",
			"output": strings.TrimSpace(out),
		})
	}
}

// handleDNSZoneTransfer triggers a zone transfer via rndc retransfer.
func handleDNSZoneTransfer() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req DNSZoneActionRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if err := validateDomainName(req.Domain); err != nil {
			writeError(w, http.StatusBadRequest, err.Error())
			return
		}

		out, err := runCommand("rndc", "retransfer", req.Domain)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("rndc retransfer failed: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]string{
			"status": "ok",
			"output": strings.TrimSpace(out),
		})
	}
}

// handleDNSStats returns BIND9 server statistics.
func handleDNSStats() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Trigger stats dump.
		if _, err := runCommand("rndc", "stats"); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("rndc stats failed: %s", err))
			return
		}

		// Try common stats file locations.
		statsPath := ""
		for _, path := range []string{
			"/var/cache/bind/named.stats",
			"/var/named/data/named_stats.txt",
			"/var/cache/bind/named_stats.txt",
		} {
			if _, err := os.Stat(path); err == nil {
				statsPath = path
				break
			}
		}

		if statsPath == "" {
			writeError(w, http.StatusInternalServerError, "stats file not found after rndc stats")
			return
		}

		data, err := os.ReadFile(statsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to read stats file: %s", err))
			return
		}

		rawText := string(data)
		stats := parseBindStats(rawText)

		writeJSON(w, http.StatusOK, map[string]any{
			"stats": stats,
			"raw":   rawText,
		})
	}
}

// handleDNSQueryLog returns recent query log entries.
func handleDNSQueryLog() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Try common query log locations.
		logPath := ""
		for _, path := range []string{
			"/var/log/named/queries.log",
			"/var/log/named/query.log",
			"/var/log/bind/queries.log",
		} {
			if _, err := os.Stat(path); err == nil {
				logPath = path
				break
			}
		}

		var entries []DNSQueryLogEntry

		if logPath != "" {
			// Read the log file and take last 200 lines.
			lines, err := tailFile(logPath, 200)
			if err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to read query log: %s", err))
				return
			}
			entries = parseQueryLogLines(lines)
		} else {
			// Fallback: try journalctl or syslog for named queries.
			out, err := runCommand("journalctl", "-u", "named", "-n", "200", "--no-pager", "-o", "short-iso")
			if err != nil {
				// Last resort: grep syslog.
				out, err = runCommand("tail", "-n", "200", "/var/log/syslog")
				if err != nil {
					writeError(w, http.StatusInternalServerError, "no query log source found")
					return
				}
			}
			// Filter for query entries only.
			var queryLines []string
			for _, line := range strings.Split(out, "\n") {
				if strings.Contains(line, "query:") || strings.Contains(line, "queries:") {
					queryLines = append(queryLines, line)
				}
			}
			entries = parseQueryLogLines(queryLines)
		}

		if entries == nil {
			entries = []DNSQueryLogEntry{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"entries": entries,
			"count":   len(entries),
		})
	}
}

// handleDNSQueryLogToggle enables or disables BIND9 query logging.
func handleDNSQueryLogToggle() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req DNSQueryLogToggleRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		arg := "off"
		if req.Enabled {
			arg = "on"
		}

		out, err := runCommand("rndc", "querylog", arg)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("rndc querylog %s failed: %s", arg, err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"status":  "ok",
			"enabled": req.Enabled,
			"output":  strings.TrimSpace(out),
		})
	}
}

// handleDNSHealth returns BIND9 server health and configuration status.
func handleDNSHealth() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		result := map[string]any{}

		// Check config validity.
		_, confErr := runCommand("named-checkconf")
		result["config_ok"] = confErr == nil

		// Get rndc status for version, uptime, workers, memory, zones.
		out, err := runCommand("rndc", "status")
		if err != nil {
			result["rndc_error"] = err.Error()
			writeJSON(w, http.StatusOK, result)
			return
		}

		for _, line := range strings.Split(out, "\n") {
			line = strings.TrimSpace(line)
			if line == "" {
				continue
			}

			if strings.HasPrefix(line, "version:") {
				result["version"] = strings.TrimSpace(strings.TrimPrefix(line, "version:"))
			} else if strings.HasPrefix(line, "server is up and running") {
				result["running"] = true
			} else if strings.HasPrefix(line, "number of zones:") {
				val := strings.TrimSpace(strings.TrimPrefix(line, "number of zones:"))
				// May contain detail like "123 (96 automatic)"
				parts := strings.Fields(val)
				if len(parts) >= 1 {
					if n, err := strconv.Atoi(parts[0]); err == nil {
						result["zones_loaded"] = n
					}
				}
			} else if strings.HasPrefix(line, "CPUs found:") {
				val := strings.TrimSpace(strings.TrimPrefix(line, "CPUs found:"))
				if n, err := strconv.Atoi(val); err == nil {
					result["workers"] = n
				}
			} else if strings.HasPrefix(line, "worker threads:") {
				val := strings.TrimSpace(strings.TrimPrefix(line, "worker threads:"))
				if n, err := strconv.Atoi(val); err == nil {
					result["workers"] = n
				}
			} else if strings.Contains(line, "boot time:") || strings.Contains(line, "server boot time:") {
				// Parse boot time to calculate uptime.
				parts := strings.SplitN(line, ":", 2)
				if len(parts) == 2 {
					bootStr := strings.TrimSpace(parts[1])
					// BIND uses format like "Mon, 21 Apr 2025 10:30:00 GMT"
					for _, layout := range []string{
						time.RFC1123,
						time.RFC1123Z,
						"Mon, 02 Jan 2006 15:04:05 MST",
						time.RFC3339,
					} {
						if t, err := time.Parse(layout, bootStr); err == nil {
							result["uptime"] = time.Since(t).Round(time.Second).String()
							break
						}
					}
				}
			}
		}

		writeJSON(w, http.StatusOK, result)
	}
}

// handleDNSSerialCheck compares SOA serials between ns0 and ns1 for all zones.
func handleDNSSerialCheck() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Get zone list from directory.
		entries, err := os.ReadDir(bindZonesDir)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to list zone directory: %s", err))
			return
		}

		checks := make([]DNSSerialCheck, 0)
		for _, e := range entries {
			name := e.Name()
			if !strings.HasPrefix(name, "db.") || e.IsDir() {
				continue
			}
			// Skip backup files (db.<zone>.bak.<ts>, *.bak, *.old) — they're
			// not active zones and pollute the serial-check / health view.
			if strings.Contains(name, ".bak") || strings.HasSuffix(name, ".old") || strings.HasSuffix(name, "~") {
				continue
			}
			domain := strings.TrimPrefix(name, "db.")
			if err := validateDomainName(domain); err != nil {
				continue
			}

			check := DNSSerialCheck{Domain: domain}

			// Query SOA serial from ns0.
			check.NS0Serial = querySOASerial(domain, ns0Address)

			// Query SOA serial from ns1.
			check.NS1Serial = querySOASerial(domain, ns1Address)

			check.InSync = check.NS0Serial != "" && check.NS0Serial == check.NS1Serial

			checks = append(checks, check)
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"zones": checks,
			"total": len(checks),
		})
	}
}

// --- Helper functions ---

// matchesRecord checks if a zone file line matches the given name, type, and value.
func matchesRecord(line, name, recType, value string) bool {
	if line == "" || strings.HasPrefix(line, ";") || strings.HasPrefix(line, "$") {
		return false
	}
	fields := strings.Fields(line)
	if len(fields) < 4 {
		return false
	}

	// DNS record fields can be in several orders:
	// name [ttl] [class] type value
	// We need to find the record type and match.
	lineName := fields[0]
	if lineName != name {
		return false
	}

	// Scan remaining fields for the record type.
	for i := 1; i < len(fields); i++ {
		if strings.EqualFold(fields[i], recType) {
			// The value should be everything after the type field.
			remaining := strings.Join(fields[i+1:], " ")
			// For MX/SRV, value might include the priority — compare the actual target.
			if strings.EqualFold(recType, "MX") || strings.EqualFold(recType, "SRV") {
				// Strip leading priority number for comparison.
				valFields := strings.Fields(remaining)
				if len(valFields) >= 2 {
					if _, err := strconv.Atoi(valFields[0]); err == nil {
						remaining = strings.Join(valFields[1:], " ")
					}
				}
			}
			return strings.EqualFold(strings.TrimSpace(remaining), strings.TrimSpace(value))
		}
	}

	return false
}

// removeZoneFromConf removes a zone declaration block from named.conf.local.
func removeZoneFromConf(domain string) error {
	data, err := os.ReadFile(namedConfLocalPath)
	if err != nil {
		return err
	}

	lines := strings.Split(string(data), "\n")
	var kept []string
	inZoneBlock := false
	braceDepth := 0

	// Match zone "domain" { ... };
	zoneRe := regexp.MustCompile(`^\s*zone\s+"` + regexp.QuoteMeta(domain) + `"\s*\{`)

	for _, line := range lines {
		if !inZoneBlock {
			if zoneRe.MatchString(line) {
				inZoneBlock = true
				braceDepth = strings.Count(line, "{") - strings.Count(line, "}")
				if braceDepth <= 0 {
					inZoneBlock = false
				}
				continue
			}
			kept = append(kept, line)
		} else {
			braceDepth += strings.Count(line, "{") - strings.Count(line, "}")
			if braceDepth <= 0 {
				inZoneBlock = false
			}
			// Skip this line (inside the zone block).
		}
	}

	tmpPath := namedConfLocalPath + ".tmp"
	if err := os.WriteFile(tmpPath, []byte(strings.Join(kept, "\n")), 0644); err != nil {
		return err
	}
	return os.Rename(tmpPath, namedConfLocalPath)
}

// parseBindStats parses key metrics from BIND9 stats output.
func parseBindStats(raw string) map[string]any {
	stats := map[string]any{}

	// Common stat patterns in BIND stats output.
	patterns := map[string]*regexp.Regexp{
		"queries_received":  regexp.MustCompile(`(\d+)\s+queries resulted in successful answer`),
		"queries_total":     regexp.MustCompile(`(\d+)\s+queries received`),
		"responses_sent":    regexp.MustCompile(`(\d+)\s+responses sent`),
		"queries_success":   regexp.MustCompile(`(\d+)\s+queries resulted in successful answer`),
		"queries_nxdomain":  regexp.MustCompile(`(\d+)\s+queries resulted in NXDOMAIN`),
		"queries_servfail":  regexp.MustCompile(`(\d+)\s+queries resulted in SERVFAIL`),
		"queries_recursive": regexp.MustCompile(`(\d+)\s+queries caused recursion`),
		"cache_hits":        regexp.MustCompile(`(\d+)\s+cache hits`),
		"cache_misses":      regexp.MustCompile(`(\d+)\s+cache misses`),
	}

	for key, re := range patterns {
		if m := re.FindStringSubmatch(raw); len(m) >= 2 {
			if n, err := strconv.ParseInt(m[1], 10, 64); err == nil {
				stats[key] = n
			}
		}
	}

	return stats
}

// querySOASerial queries a nameserver for a domain's SOA serial via dig.
func querySOASerial(domain, server string) string {
	out, err := runCommand("dig", "+short", "SOA", domain, "@"+server)
	if err != nil {
		return ""
	}
	// dig +short SOA output: ns0.example.com. admin.example.com. 2025042301 3600 1800 604800 86400
	fields := strings.Fields(strings.TrimSpace(out))
	if len(fields) >= 3 {
		return fields[2]
	}
	return ""
}

// tailFile reads the last n lines from a file.
func tailFile(path string, n int) ([]string, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()

	var allLines []string
	scanner := bufio.NewScanner(f)
	// Increase buffer size for potentially long log lines.
	scanner.Buffer(make([]byte, 0, 64*1024), 1024*1024)
	for scanner.Scan() {
		allLines = append(allLines, scanner.Text())
	}
	if err := scanner.Err(); err != nil {
		return nil, err
	}

	if len(allLines) <= n {
		return allLines, nil
	}
	return allLines[len(allLines)-n:], nil
}

// parseQueryLogLines parses BIND9 query log lines into structured entries.
func parseQueryLogLines(lines []string) []DNSQueryLogEntry {
	entries := make([]DNSQueryLogEntry, 0, len(lines))

	// BIND query log format:
	// 21-Apr-2025 10:30:00.123 queries: info: client @0x... 10.0.0.1#12345 (example.com): query: example.com IN A +E(0)K (10.3.3.30)
	// Or simpler: timestamp client#port (domain): query: domain class type flags
	queryRe := regexp.MustCompile(`([\d\-]+\s+[\d:\.]+)\s+.*client\s+(?:@\S+\s+)?(\S+)#\d+.*query:\s+(\S+)\s+(IN|CH|HS)\s+(\S+)`)

	for _, line := range lines {
		m := queryRe.FindStringSubmatch(line)
		if m == nil {
			// Try a simpler pattern for syslog/journalctl format.
			simpleRe := regexp.MustCompile(`(\S+\s+\S+\s+\S+)\s+.*client\s+(\S+)#\d+.*query:\s+(\S+)\s+(IN|CH|HS)\s+(\S+)`)
			m = simpleRe.FindStringSubmatch(line)
		}
		if m != nil && len(m) >= 6 {
			entries = append(entries, DNSQueryLogEntry{
				Timestamp: m[1],
				Client:    m[2],
				Query:     m[3],
				Class:     m[4],
				Type:      m[5],
			})
		}
	}

	return entries
}
