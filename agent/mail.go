package main

import (
	"bufio"
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"time"
)

// --- Types ---

// MailStatus holds the overall mail system status.
type MailStatus struct {
	Services     map[string]string `json:"services"`
	QueueActive  int               `json:"queue_active"`
	QueueDeferred int              `json:"queue_deferred"`
	QueueHold    int               `json:"queue_hold"`
	DomainCount  int               `json:"domain_count"`
	MailboxCount int               `json:"mailbox_count"`
}

// MailDomain holds a mail domain and its mailbox count + MX record.
type MailDomain struct {
	Domain       string `json:"domain"`
	MailboxCount int    `json:"mailbox_count"`
	MXRecord     string `json:"mx_record"`
}

// Mailbox holds a single virtual mailbox entry.
type Mailbox struct {
	Email  string `json:"email"`
	Domain string `json:"domain"`
	User   string `json:"user"`
	Status string `json:"status"` // active, disabled
}

// MailboxCreateRequest is the JSON body for creating a mailbox.
type MailboxCreateRequest struct {
	Email    string `json:"email"`
	Password string `json:"password"`
	Domain   string `json:"domain"`
}

// QueueEntry holds a single mail queue entry.
type QueueEntry struct {
	QueueID     string   `json:"queue_id"`
	Sender      string   `json:"sender"`
	Recipients  []string `json:"recipients"`
	ArrivalTime string   `json:"arrival_time"`
	MessageSize int64    `json:"message_size"`
	Status      string   `json:"status"`
}

// QueueActionRequest is the JSON body for queue actions.
type QueueActionRequest struct {
	Action  string `json:"action"`   // flush, delete, hold, release
	QueueID string `json:"queue_id"` // optional — omit for "all"
}

// ServiceActionRequest is the JSON body for service control.
type ServiceActionRequest struct {
	Service string `json:"service"` // postfix, dovecot, rspamd
	Action  string `json:"action"`  // start, stop, restart, reload
}

// --- Config paths ---

const (
	virtualDomainsPath    = "/etc/postfix/virtual_domains"
	dovecotUsersPath      = "/etc/dovecot/users"
	virtualMailboxMapsPath = "/etc/postfix/virtual_mailbox_maps"
	vmailBasePath         = "/var/vmail"
)

// --- Route registration ---

// registerMailRoutes registers all mail management endpoints on the given mux.
func registerMailRoutes(mux *http.ServeMux) {
	mux.HandleFunc("GET /mail/status", handleMailStatus())
	mux.HandleFunc("GET /mail/domains", handleMailDomains())
	mux.HandleFunc("POST /mail/domains", handleMailCreateDomain())
	mux.HandleFunc("DELETE /mail/domains", handleMailDeleteDomain())
	mux.HandleFunc("GET /mail/mailboxes", handleMailMailboxes())
	mux.HandleFunc("POST /mail/mailboxes", handleMailCreateMailbox())
	mux.HandleFunc("DELETE /mail/mailboxes", handleMailDeleteMailbox())
	mux.HandleFunc("GET /mail/queue", handleMailQueue())
	mux.HandleFunc("POST /mail/queue/action", handleMailQueueAction())
	mux.HandleFunc("POST /mail/service/action", handleMailServiceAction())
}

// handleMailCreateDomain adds a new virtual mail domain (Postfix hash-map format).
func handleMailCreateDomain() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var body struct {
			Domain string `json:"domain"`
		}
		if err := json.NewDecoder(r.Body).Decode(&body); err != nil || body.Domain == "" {
			writeError(w, http.StatusBadRequest, "domain required")
			return
		}
		dom := strings.TrimSpace(body.Domain)

		existing, _ := readLines(virtualDomainsPath)
		for _, line := range existing {
			fields := strings.Fields(line)
			if len(fields) > 0 && fields[0] == dom {
				writeJSON(w, http.StatusOK, map[string]any{"status": "already exists", "domain": dom})
				return
			}
		}
		if err := appendToFile(virtualDomainsPath, dom+"\tOK\n"); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("append: %s", err))
			return
		}
		if _, err := runCommand("postmap", virtualDomainsPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("postmap: %s", err))
			return
		}
		runCommand("systemctl", "reload", "postfix")
		writeJSON(w, http.StatusCreated, map[string]any{"status": "ok", "domain": dom})
	}
}

// handleMailDeleteDomain removes a virtual mail domain. Mailboxes for the
// domain are NOT touched — caller must clean those up first if desired.
func handleMailDeleteDomain() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		dom := r.URL.Query().Get("domain")
		if dom == "" {
			var body struct {
				Domain string `json:"domain"`
			}
			json.NewDecoder(r.Body).Decode(&body)
			dom = strings.TrimSpace(body.Domain)
		}
		if dom == "" {
			writeError(w, http.StatusBadRequest, "domain required")
			return
		}

		data, err := os.ReadFile(virtualDomainsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("read: %s", err))
			return
		}
		removed := false
		var keep []string
		for _, line := range strings.Split(string(data), "\n") {
			fields := strings.Fields(line)
			if len(fields) > 0 && fields[0] == dom {
				removed = true
				continue
			}
			keep = append(keep, line)
		}
		if !removed {
			writeError(w, http.StatusNotFound, "domain not in virtual_domains")
			return
		}
		tmp := virtualDomainsPath + ".tmp"
		if err := os.WriteFile(tmp, []byte(strings.Join(keep, "\n")), 0644); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("write: %s", err))
			return
		}
		if err := os.Rename(tmp, virtualDomainsPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("rename: %s", err))
			return
		}
		if _, err := runCommand("postmap", virtualDomainsPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("postmap: %s", err))
			return
		}
		runCommand("systemctl", "reload", "postfix")
		writeJSON(w, http.StatusOK, map[string]any{"status": "ok", "domain": dom, "removed": true})
	}
}

// --- Handlers ---

// handleMailStatus returns service status, queue stats, domain/mailbox counts.
func handleMailStatus() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		status := MailStatus{
			Services: map[string]string{},
		}

		// Service status via systemctl.
		for _, svc := range []string{"postfix", "dovecot", "rspamd"} {
			out, err := runCommand("systemctl", "is-active", svc)
			if err != nil {
				status.Services[svc] = "inactive"
			} else {
				status.Services[svc] = strings.TrimSpace(out)
			}
		}

		// Queue counts from postfix spool directories.
		status.QueueActive = countFilesInDir("/var/spool/postfix/active")
		status.QueueDeferred = countFilesInDir("/var/spool/postfix/deferred")
		status.QueueHold = countFilesInDir("/var/spool/postfix/hold")

		// Domain count.
		domains, _ := readLines(virtualDomainsPath)
		status.DomainCount = len(domains)

		// Mailbox count.
		users, _ := readLines(dovecotUsersPath)
		count := 0
		for _, line := range users {
			line = strings.TrimSpace(line)
			if line != "" && !strings.HasPrefix(line, "#") {
				count++
			}
		}
		status.MailboxCount = count

		writeJSON(w, http.StatusOK, status)
	}
}

// handleMailDomains returns all configured mail domains with mailbox counts and MX records.
func handleMailDomains() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		domainLines, err := readLines(virtualDomainsPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to read virtual domains: %s", err))
			return
		}

		// Load dovecot users to count mailboxes per domain.
		userLines, _ := readLines(dovecotUsersPath)

		domains := make([]MailDomain, 0, len(domainLines))
		for _, raw := range domainLines {
			raw = strings.TrimSpace(raw)
			if raw == "" || strings.HasPrefix(raw, "#") {
				continue
			}
			// Postfix hash-map format is "<domain>\tOK" — keep only the domain field.
			fields := strings.Fields(raw)
			d := fields[0]

			// Count mailboxes for this domain.
			mbCount := 0
			for _, u := range userLines {
				u = strings.TrimSpace(u)
				if u == "" || strings.HasPrefix(u, "#") {
					continue
				}
				// Format: user@domain:{SCHEME}hash::::
				if parts := strings.SplitN(u, ":", 2); len(parts) >= 1 {
					email := parts[0]
					if atIdx := strings.Index(email, "@"); atIdx >= 0 {
						if email[atIdx+1:] == d {
							mbCount++
						}
					}
				}
			}

			// Lookup MX record.
			mx := ""
			if out, err := runCommand("dig", "+short", "MX", d); err == nil {
				mx = strings.TrimSpace(out)
			}

			domains = append(domains, MailDomain{
				Domain:       d,
				MailboxCount: mbCount,
				MXRecord:     mx,
			})
		}

		writeJSON(w, http.StatusOK, domains)
	}
}

// handleMailMailboxes returns all virtual mailboxes from the dovecot users file.
func handleMailMailboxes() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		lines, err := readLines(dovecotUsersPath)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to read dovecot users: %s", err))
			return
		}

		mailboxes := make([]Mailbox, 0, len(lines))
		for _, line := range lines {
			raw := line
			line = strings.TrimSpace(line)
			if line == "" {
				continue
			}

			status := "active"
			if strings.HasPrefix(raw, "#") {
				status = "disabled"
				line = strings.TrimSpace(strings.TrimPrefix(line, "#"))
			}

			// Format: user@domain:{SCHEME}hash::::
			parts := strings.SplitN(line, ":", 2)
			if len(parts) < 1 {
				continue
			}
			email := strings.TrimSpace(parts[0])
			if email == "" {
				continue
			}

			domain := ""
			user := email
			if atIdx := strings.Index(email, "@"); atIdx >= 0 {
				user = email[:atIdx]
				domain = email[atIdx+1:]
			}

			mailboxes = append(mailboxes, Mailbox{
				Email:  email,
				Domain: domain,
				User:   user,
				Status: status,
			})
		}

		writeJSON(w, http.StatusOK, mailboxes)
	}
}

// handleMailCreateMailbox creates a new virtual mailbox.
func handleMailCreateMailbox() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req MailboxCreateRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		// Validate required fields.
		if req.Email == "" || req.Password == "" || req.Domain == "" {
			writeError(w, http.StatusBadRequest, "email, password, and domain are required")
			return
		}

		// Validate email format.
		emailRe := regexp.MustCompile(`^[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}$`)
		if !emailRe.MatchString(req.Email) {
			writeError(w, http.StatusBadRequest, fmt.Sprintf("invalid email format: %s", req.Email))
			return
		}

		// Verify the email domain matches the requested domain.
		atIdx := strings.Index(req.Email, "@")
		if atIdx < 0 || req.Email[atIdx+1:] != req.Domain {
			writeError(w, http.StatusBadRequest, "email domain does not match the domain field")
			return
		}
		localPart := req.Email[:atIdx]

		// Check if mailbox already exists.
		existingLines, _ := readLines(dovecotUsersPath)
		for _, line := range existingLines {
			line = strings.TrimSpace(line)
			if strings.HasPrefix(line, "#") {
				continue
			}
			if parts := strings.SplitN(line, ":", 2); len(parts) >= 1 {
				if strings.TrimSpace(parts[0]) == req.Email {
					writeError(w, http.StatusConflict, fmt.Sprintf("mailbox already exists: %s", req.Email))
					return
				}
			}
		}

		// Generate password hash with doveadm.
		hashOut, err := runCommand("doveadm", "pw", "-s", "ARGON2ID", "-p", req.Password)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to generate password hash: %s", err))
			return
		}
		passHash := strings.TrimSpace(hashOut)

		// Append to /etc/dovecot/users.
		userLine := fmt.Sprintf("%s:%s::::\n", req.Email, passHash)
		if err := appendToFile(dovecotUsersPath, userLine); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to write dovecot users: %s", err))
			return
		}

		// Ensure domain is in /etc/postfix/virtual_domains.
		if err := ensureDomainInFile(virtualDomainsPath, req.Domain); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to update virtual domains: %s", err))
			return
		}

		// Add to /etc/postfix/virtual_mailbox_maps.
		mapLine := fmt.Sprintf("%s    %s/%s/\n", req.Email, req.Domain, localPart)
		if err := appendToFile(virtualMailboxMapsPath, mapLine); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to update virtual mailbox maps: %s", err))
			return
		}

		// Rebuild postfix map database.
		if _, err := runCommand("postmap", virtualMailboxMapsPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("postmap failed: %s", err))
			return
		}

		// Create maildir structure.
		maildirPath := filepath.Join(vmailBasePath, req.Domain, localPart)
		if err := os.MkdirAll(maildirPath, 0700); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to create maildir: %s", err))
			return
		}

		// Set ownership to vmail:vmail.
		if _, err := runCommand("chown", "-R", "vmail:vmail", maildirPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to set maildir ownership: %s", err))
			return
		}

		writeJSON(w, http.StatusCreated, map[string]string{
			"status":  "ok",
			"email":   req.Email,
			"domain":  req.Domain,
			"maildir": maildirPath,
		})
	}
}

// handleMailDeleteMailbox removes a virtual mailbox and archives its maildir.
func handleMailDeleteMailbox() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		email := r.URL.Query().Get("email")
		if email == "" {
			writeError(w, http.StatusBadRequest, "email query parameter required")
			return
		}

		// Parse email parts.
		atIdx := strings.Index(email, "@")
		if atIdx < 0 {
			writeError(w, http.StatusBadRequest, fmt.Sprintf("invalid email format: %s", email))
			return
		}
		localPart := email[:atIdx]
		domain := email[atIdx+1:]

		// Remove from /etc/dovecot/users (atomic rewrite).
		if err := removeLineFromFile(dovecotUsersPath, email); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to update dovecot users: %s", err))
			return
		}

		// Remove from /etc/postfix/virtual_mailbox_maps (atomic rewrite).
		if err := removeLineFromFile(virtualMailboxMapsPath, email); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to update virtual mailbox maps: %s", err))
			return
		}

		// Rebuild postfix map database.
		if _, err := runCommand("postmap", virtualMailboxMapsPath); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("postmap failed: %s", err))
			return
		}

		// Archive maildir instead of deleting — move to .archived-<timestamp>.
		maildirPath := filepath.Join(vmailBasePath, domain, localPart)
		archivePath := filepath.Join(vmailBasePath, domain, fmt.Sprintf(".archived-%s-%s", localPart, time.Now().Format("20060102-150405")))
		archived := false
		if _, err := os.Stat(maildirPath); err == nil {
			if err := os.Rename(maildirPath, archivePath); err == nil {
				archived = true
			}
		}

		result := map[string]string{
			"status": "ok",
			"email":  email,
		}
		if archived {
			result["archived_to"] = archivePath
		}

		writeJSON(w, http.StatusOK, result)
	}
}

// handleMailQueue returns the current postfix mail queue in JSON format.
func handleMailQueue() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		// Postfix 3.4+ supports JSON queue listing.
		out, err := runCommand("postqueue", "-j")
		if err != nil {
			// Fallback: if -j not supported or queue empty, try mailq.
			out2, err2 := runCommand("mailq")
			if err2 != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to read mail queue: %s", err))
				return
			}
			// Return raw mailq output as a single entry if we can't parse JSON.
			writeJSON(w, http.StatusOK, map[string]any{
				"entries": []any{},
				"raw":     strings.TrimSpace(out2),
			})
			return
		}

		// postqueue -j outputs one JSON object per line (NDJSON).
		entries := make([]QueueEntry, 0)
		scanner := bufio.NewScanner(strings.NewReader(out))
		for scanner.Scan() {
			line := strings.TrimSpace(scanner.Text())
			if line == "" {
				continue
			}
			var raw struct {
				QueueID     string `json:"queue_id"`
				QueueName   string `json:"queue_name"`
				ArrivalTime int64  `json:"arrival_time"`
				MessageSize int64  `json:"message_size"`
				Sender      string `json:"sender"`
				Recipients  []struct {
					Address       string `json:"address"`
					DelayReason   string `json:"delay_reason"`
				} `json:"recipients"`
			}
			if err := json.Unmarshal([]byte(line), &raw); err != nil {
				continue
			}

			recipients := make([]string, 0, len(raw.Recipients))
			delayReason := ""
			for _, rcpt := range raw.Recipients {
				recipients = append(recipients, rcpt.Address)
				if rcpt.DelayReason != "" {
					delayReason = rcpt.DelayReason
				}
			}

			arrivalStr := time.Unix(raw.ArrivalTime, 0).UTC().Format(time.RFC3339)
			status := raw.QueueName
			if delayReason != "" {
				status = fmt.Sprintf("%s (%s)", raw.QueueName, delayReason)
			}

			entries = append(entries, QueueEntry{
				QueueID:     raw.QueueID,
				Sender:      raw.Sender,
				Recipients:  recipients,
				ArrivalTime: arrivalStr,
				MessageSize: raw.MessageSize,
				Status:      status,
			})
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"entries": entries,
			"count":   len(entries),
		})
	}
}

// handleMailQueueAction performs queue management actions (flush, delete, hold, release).
func handleMailQueueAction() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req QueueActionRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		if req.Action == "" {
			writeError(w, http.StatusBadRequest, "action is required (flush, delete, hold, release)")
			return
		}

		var cmdOut string
		var err error

		switch req.Action {
		case "flush":
			cmdOut, err = runCommand("postqueue", "-f")

		case "delete":
			if req.QueueID != "" {
				cmdOut, err = runCommand("postsuper", "-d", req.QueueID)
			} else {
				cmdOut, err = runCommand("postsuper", "-d", "ALL")
			}

		case "hold":
			if req.QueueID == "" {
				writeError(w, http.StatusBadRequest, "queue_id required for hold action")
				return
			}
			cmdOut, err = runCommand("postsuper", "-h", req.QueueID)

		case "release":
			if req.QueueID == "" {
				writeError(w, http.StatusBadRequest, "queue_id required for release action")
				return
			}
			cmdOut, err = runCommand("postsuper", "-H", req.QueueID)

		default:
			writeError(w, http.StatusBadRequest, fmt.Sprintf("unsupported action: %s (valid: flush, delete, hold, release)", req.Action))
			return
		}

		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("queue action %q failed: %s", req.Action, err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]string{
			"status":   "ok",
			"action":   req.Action,
			"queue_id": req.QueueID,
			"output":   strings.TrimSpace(cmdOut),
		})
	}
}

// handleMailServiceAction starts, stops, restarts, or reloads a mail service.
func handleMailServiceAction() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req ServiceActionRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}

		// Validate service name — only allow known mail services.
		allowedServices := map[string]bool{
			"postfix": true,
			"dovecot": true,
			"rspamd":  true,
		}
		if !allowedServices[req.Service] {
			writeError(w, http.StatusBadRequest, fmt.Sprintf("unsupported service: %s (valid: postfix, dovecot, rspamd)", req.Service))
			return
		}

		// Validate action.
		allowedActions := map[string]bool{
			"start":   true,
			"stop":    true,
			"restart": true,
			"reload":  true,
		}
		if !allowedActions[req.Action] {
			writeError(w, http.StatusBadRequest, fmt.Sprintf("unsupported action: %s (valid: start, stop, restart, reload)", req.Action))
			return
		}

		out, err := runCommand("systemctl", req.Action, req.Service)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("systemctl %s %s failed: %s", req.Action, req.Service, err))
			return
		}

		// Get the new status after the action.
		newStatus := "unknown"
		if statusOut, err := runCommand("systemctl", "is-active", req.Service); err == nil {
			newStatus = strings.TrimSpace(statusOut)
		}

		writeJSON(w, http.StatusOK, map[string]string{
			"status":     "ok",
			"service":    req.Service,
			"action":     req.Action,
			"new_status": newStatus,
			"output":     strings.TrimSpace(out),
		})
	}
}

// --- File helpers ---

// readLines reads a file and returns non-empty lines.
func readLines(path string) ([]string, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	raw := strings.Split(string(data), "\n")
	lines := make([]string, 0, len(raw))
	for _, l := range raw {
		if strings.TrimSpace(l) != "" {
			lines = append(lines, l)
		}
	}
	return lines, nil
}

// appendToFile appends content to a file.
func appendToFile(path, content string) error {
	f, err := os.OpenFile(path, os.O_APPEND|os.O_CREATE|os.O_WRONLY, 0644)
	if err != nil {
		return err
	}
	defer f.Close()
	_, err = f.WriteString(content)
	return err
}

// removeLineFromFile atomically removes lines starting with the given prefix from a file.
// Writes to a temp file first, then renames (atomic on same filesystem).
func removeLineFromFile(path, prefix string) error {
	data, err := os.ReadFile(path)
	if err != nil {
		return err
	}

	lines := strings.Split(string(data), "\n")
	var kept []string
	for _, line := range lines {
		trimmed := strings.TrimSpace(line)
		// Remove lines where the first field (before :) matches the prefix,
		// or where the line starts with the prefix followed by whitespace.
		if parts := strings.SplitN(trimmed, ":", 2); len(parts) >= 1 {
			if strings.TrimSpace(parts[0]) == prefix {
				continue
			}
		}
		if strings.HasPrefix(trimmed, prefix) && len(trimmed) > len(prefix) {
			next := trimmed[len(prefix)]
			if next == ' ' || next == '\t' {
				continue
			}
		}
		kept = append(kept, line)
	}

	tmpPath := path + ".tmp"
	if err := os.WriteFile(tmpPath, []byte(strings.Join(kept, "\n")), 0644); err != nil {
		return err
	}
	return os.Rename(tmpPath, path)
}

// ensureDomainInFile adds a domain to the file if it's not already present.
func ensureDomainInFile(path, domain string) error {
	lines, err := readLines(path)
	if err != nil && !os.IsNotExist(err) {
		return err
	}

	for _, line := range lines {
		if strings.TrimSpace(line) == domain {
			return nil // already present
		}
	}

	return appendToFile(path, domain+"\n")
}

// countFilesInDir counts regular files in a directory (non-recursive).
func countFilesInDir(dir string) int {
	entries, err := os.ReadDir(dir)
	if err != nil {
		return 0
	}
	count := 0
	for _, e := range entries {
		if !e.IsDir() {
			count++
		}
	}
	return count
}
