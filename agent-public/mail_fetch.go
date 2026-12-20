package main

// External IMAP fetch / one-way sync via mbsync (isync).
// Each "account" defines a remote IMAPS source and a local Maildir target.
// Sync direction is PULL ONLY (Sync Pull). Local Maildir is never uploaded.

import (
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strings"
	"time"
)

const (
	fetchDir         = "/etc/stacksmith/mail-fetch"
	fetchAccountsDB  = fetchDir + "/accounts.json"
	fetchLogsDir     = fetchDir + "/logs"
	fetchVmailRoot   = "/var/vmail"
	fetchVmailUser   = "vmail"
	fetchRunTimeout  = 5 * time.Minute
)

// FetchAccount is the on-disk record (no plaintext password — that lives in <id>.pass).
type FetchAccount struct {
	ID            string `json:"id"`
	Name          string `json:"name"`
	IMAPHost      string `json:"imap_host"`
	IMAPPort      int    `json:"imap_port"`
	IMAPSSL       bool   `json:"imap_ssl"`
	Username      string `json:"username"`
	LocalMailbox  string `json:"local_mailbox"`
	Subfolder     string `json:"subfolder"`
	Patterns      string `json:"patterns"`
	ScheduleMin   int    `json:"schedule_min"`
	LastRun       string `json:"last_run,omitempty"`
	LastStatus    string `json:"last_status,omitempty"`
	LastError     string `json:"last_error,omitempty"`
	CreatedAt     string `json:"created_at"`
}

// FetchAccountInput is the wire format from the UI (includes password on write).
type FetchAccountInput struct {
	ID            string `json:"id"`
	Name          string `json:"name"`
	IMAPHost      string `json:"imap_host"`
	IMAPPort      int    `json:"imap_port"`
	IMAPSSL       bool   `json:"imap_ssl"`
	Username      string `json:"username"`
	Password      string `json:"password"`
	LocalMailbox  string `json:"local_mailbox"`
	Subfolder     string `json:"subfolder"`
	Patterns      string `json:"patterns"`
	ScheduleMin   int    `json:"schedule_min"`
}

func registerMailFetchRoutes(mux *http.ServeMux) {
	mux.HandleFunc("GET /mail/fetch", handleFetchList())
	mux.HandleFunc("POST /mail/fetch", handleFetchAdd())
	mux.HandleFunc("POST /mail/fetch/edit", handleFetchEdit())
	mux.HandleFunc("DELETE /mail/fetch", handleFetchDelete())
	mux.HandleFunc("POST /mail/fetch/run", handleFetchRun())
	mux.HandleFunc("GET /mail/fetch/log", handleFetchLog())
}

func handleFetchList() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		accs, _ := loadFetchAccounts()
		_, mbsyncErr := exec.LookPath("mbsync")
		writeJSON(w, http.StatusOK, map[string]any{
			"accounts":         accs,
			"count":            len(accs),
			"mbsync_installed": mbsyncErr == nil,
			"path":             fetchAccountsDB,
		})
	}
}

func handleFetchAdd() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var in FetchAccountInput
		if err := json.NewDecoder(r.Body).Decode(&in); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON")
			return
		}
		if in.Name == "" || in.IMAPHost == "" || in.Username == "" || in.Password == "" || in.LocalMailbox == "" {
			writeError(w, http.StatusBadRequest, "name, imap_host, username, password, local_mailbox required")
			return
		}
		if in.IMAPPort == 0 {
			in.IMAPPort = 993
		}
		if in.Patterns == "" {
			in.Patterns = "*"
		}

		acc := FetchAccount{
			ID:           genFetchID(),
			Name:         in.Name,
			IMAPHost:     in.IMAPHost,
			IMAPPort:     in.IMAPPort,
			IMAPSSL:      in.IMAPSSL,
			Username:     in.Username,
			LocalMailbox: in.LocalMailbox,
			Subfolder:    sanitizeSubfolder(in.Subfolder, in.Name),
			Patterns:     in.Patterns,
			ScheduleMin:  in.ScheduleMin,
			CreatedAt:    time.Now().UTC().Format(time.RFC3339),
		}

		if err := saveFetchPassword(acc.ID, in.Password); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("save password: %s", err))
			return
		}
		if err := writeMbsyncrc(acc); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("write mbsyncrc: %s", err))
			return
		}

		all, _ := loadFetchAccounts()
		// Disallow duplicate names.
		for _, a := range all {
			if a.Name == acc.Name {
				writeError(w, http.StatusConflict, "name already in use")
				return
			}
		}
		all = append(all, acc)
		if err := saveFetchAccounts(all); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("save accounts: %s", err))
			return
		}

		writeJSON(w, http.StatusCreated, map[string]any{"status": "ok", "account": acc})
	}
}

func handleFetchEdit() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var in FetchAccountInput
		if err := json.NewDecoder(r.Body).Decode(&in); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON")
			return
		}
		if in.ID == "" {
			writeError(w, http.StatusBadRequest, "id required")
			return
		}
		all, err := loadFetchAccounts()
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("load accounts: %s", err))
			return
		}
		idx := -1
		for i, a := range all {
			if a.ID == in.ID {
				idx = i
				break
			}
		}
		if idx < 0 {
			writeError(w, http.StatusNotFound, "account not found")
			return
		}
		acc := all[idx]
		if in.Name != "" {
			acc.Name = in.Name
		}
		if in.IMAPHost != "" {
			acc.IMAPHost = in.IMAPHost
		}
		if in.IMAPPort > 0 {
			acc.IMAPPort = in.IMAPPort
		}
		acc.IMAPSSL = in.IMAPSSL
		if in.Username != "" {
			acc.Username = in.Username
		}
		if in.LocalMailbox != "" {
			acc.LocalMailbox = in.LocalMailbox
		}
		if in.Subfolder != "" {
			acc.Subfolder = sanitizeSubfolder(in.Subfolder, acc.Name)
		}
		if in.Patterns != "" {
			acc.Patterns = in.Patterns
		}
		acc.ScheduleMin = in.ScheduleMin

		if in.Password != "" {
			if err := saveFetchPassword(acc.ID, in.Password); err != nil {
				writeError(w, http.StatusInternalServerError, fmt.Sprintf("save password: %s", err))
				return
			}
		}

		if err := writeMbsyncrc(acc); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("write mbsyncrc: %s", err))
			return
		}

		all[idx] = acc
		if err := saveFetchAccounts(all); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("save accounts: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"status": "ok", "account": acc})
	}
}

func handleFetchDelete() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		id := r.URL.Query().Get("id")
		if id == "" {
			writeError(w, http.StatusBadRequest, "id required")
			return
		}
		all, err := loadFetchAccounts()
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("load accounts: %s", err))
			return
		}
		kept := make([]FetchAccount, 0, len(all))
		removed := false
		for _, a := range all {
			if a.ID == id {
				removed = true
				// Best-effort cleanup of per-account artifacts.
				os.Remove(filepath.Join(fetchDir, a.ID+".pass"))
				os.Remove(filepath.Join(fetchDir, a.ID+".mbsyncrc"))
				continue
			}
			kept = append(kept, a)
		}
		if !removed {
			writeError(w, http.StatusNotFound, "account not found")
			return
		}
		if err := saveFetchAccounts(kept); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("save accounts: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"status": "ok"})
	}
}

func handleFetchRun() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req struct {
			ID string `json:"id"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON")
			return
		}
		if req.ID == "" {
			writeError(w, http.StatusBadRequest, "id required")
			return
		}
		if _, err := exec.LookPath("mbsync"); err != nil {
			writeError(w, http.StatusServiceUnavailable, "mbsync (isync) is not installed on this host")
			return
		}
		all, err := loadFetchAccounts()
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("load accounts: %s", err))
			return
		}
		var acc *FetchAccount
		idx := -1
		for i := range all {
			if all[i].ID == req.ID {
				acc = &all[i]
				idx = i
				break
			}
		}
		if acc == nil {
			writeError(w, http.StatusNotFound, "account not found")
			return
		}

		// Ensure local Maildir target exists.
		if err := ensureFetchLocalMaildir(acc); err != nil {
			markFetchResult(all, idx, "error", err.Error())
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("local maildir: %s", err))
			return
		}

		rcPath := filepath.Join(fetchDir, acc.ID+".mbsyncrc")
		if _, err := os.Stat(rcPath); err != nil {
			markFetchResult(all, idx, "error", "mbsyncrc missing")
			writeError(w, http.StatusInternalServerError, "mbsyncrc missing — re-edit to regenerate")
			return
		}

		ctx, cancel := contextWithTimeout(fetchRunTimeout)
		defer cancel()
		cmd := exec.CommandContext(ctx, "mbsync", "-c", rcPath, "ch-"+acc.ID)
		out, runErr := cmd.CombinedOutput()
		logTxt := string(out)

		os.MkdirAll(fetchLogsDir, 0750)
		os.WriteFile(filepath.Join(fetchLogsDir, acc.ID+".log"), []byte(time.Now().UTC().Format(time.RFC3339)+"\n"+logTxt), 0640)

		status := "ok"
		errMsg := ""
		if runErr != nil {
			status = "error"
			errMsg = runErr.Error()
		}
		markFetchResult(all, idx, status, errMsg)

		writeJSON(w, http.StatusOK, map[string]any{
			"status":    status,
			"id":        acc.ID,
			"output":    logTxt,
			"exit_err":  errMsg,
			"timestamp": time.Now().UTC().Format(time.RFC3339),
		})
	}
}

func handleFetchLog() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		id := r.URL.Query().Get("id")
		if id == "" {
			writeError(w, http.StatusBadRequest, "id required")
			return
		}
		path := filepath.Join(fetchLogsDir, id+".log")
		data, err := os.ReadFile(path)
		if err != nil {
			if os.IsNotExist(err) {
				writeJSON(w, http.StatusOK, map[string]any{"log": "(no run yet)"})
				return
			}
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("read log: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"log": string(data), "path": path})
	}
}

// ── persistence + rendering ────────────────────────────────────────────────

func loadFetchAccounts() ([]FetchAccount, error) {
	data, err := os.ReadFile(fetchAccountsDB)
	if err != nil {
		if os.IsNotExist(err) {
			return []FetchAccount{}, nil
		}
		return nil, err
	}
	var out []FetchAccount
	if err := json.Unmarshal(data, &out); err != nil {
		return nil, err
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Name < out[j].Name })
	return out, nil
}

func saveFetchAccounts(all []FetchAccount) error {
	if err := os.MkdirAll(fetchDir, 0750); err != nil {
		return err
	}
	data, err := json.MarshalIndent(all, "", "  ")
	if err != nil {
		return err
	}
	tmp := fetchAccountsDB + ".tmp"
	if err := os.WriteFile(tmp, data, 0640); err != nil {
		return err
	}
	return os.Rename(tmp, fetchAccountsDB)
}

func markFetchResult(all []FetchAccount, idx int, status, errMsg string) {
	all[idx].LastRun = time.Now().UTC().Format(time.RFC3339)
	all[idx].LastStatus = status
	all[idx].LastError = errMsg
	saveFetchAccounts(all)
}

func saveFetchPassword(id, pw string) error {
	if err := os.MkdirAll(fetchDir, 0750); err != nil {
		return err
	}
	path := filepath.Join(fetchDir, id+".pass")
	if err := os.WriteFile(path, []byte(pw+"\n"), 0600); err != nil {
		return err
	}
	return os.Chmod(path, 0600)
}

func writeMbsyncrc(acc FetchAccount) error {
	if err := os.MkdirAll(fetchDir, 0750); err != nil {
		return err
	}
	tlsLine := "TLSType IMAPS"
	if !acc.IMAPSSL {
		tlsLine = "TLSType None"
	}
	maildir, err := resolveLocalMaildir(acc.LocalMailbox, acc.Subfolder)
	if err != nil {
		return err
	}
	rc := fmt.Sprintf(`# Generated by stacksmith-agent for fetch account %s
# Pull-only: no upload to remote, no expunge propagation.

IMAPAccount account-%s
Host %s
Port %d
User %s
PassCmd "cat /etc/stacksmith/mail-fetch/%s.pass"
%s
CertificateFile /etc/ssl/certs/ca-certificates.crt

IMAPStore account-%s-remote
Account account-%s

MaildirStore account-%s-local
Path %s/
Inbox %s
SubFolders Verbatim

Channel ch-%s
Far :account-%s-remote:
Near :account-%s-local:
Patterns %s
Sync Pull
Create Near
Expunge None
SyncState *
`,
		acc.Name,
		acc.ID,
		acc.IMAPHost,
		acc.IMAPPort,
		acc.Username,
		acc.ID,
		tlsLine,
		acc.ID,
		acc.ID,
		acc.ID,
		maildir,
		maildir,
		acc.ID,
		acc.ID,
		acc.ID,
		acc.Patterns,
	)
	path := filepath.Join(fetchDir, acc.ID+".mbsyncrc")
	if err := os.WriteFile(path, []byte(rc), 0640); err != nil {
		return err
	}
	return os.Chmod(path, 0640)
}

// resolveLocalMaildir maps a local mailbox like "user@domain" + subfolder
// to the on-disk Maildir path used by Postfix/Dovecot virtual users.
func resolveLocalMaildir(mailbox, subfolder string) (string, error) {
	at := strings.Index(mailbox, "@")
	if at < 0 {
		return "", fmt.Errorf("invalid local mailbox: %s", mailbox)
	}
	user := mailbox[:at]
	domain := mailbox[at+1:]
	if user == "" || domain == "" {
		return "", fmt.Errorf("invalid local mailbox: %s", mailbox)
	}
	if subfolder == "" {
		return "", fmt.Errorf("subfolder required")
	}
	// e.g. /var/vmail/bthlcorp.local/dstjohn/Maildir/.Fetched-Personal-Cloud
	return filepath.Join(fetchVmailRoot, domain, user, "Maildir", ".Fetched-"+subfolder), nil
}

func ensureFetchLocalMaildir(acc *FetchAccount) error {
	dir, err := resolveLocalMaildir(acc.LocalMailbox, acc.Subfolder)
	if err != nil {
		return err
	}
	for _, sub := range []string{"", "cur", "new", "tmp"} {
		p := filepath.Join(dir, sub)
		if err := os.MkdirAll(p, 0700); err != nil {
			return err
		}
	}
	// Best-effort chown to vmail:vmail so Dovecot can read.
	runCommand("chown", "-R", fetchVmailUser+":"+fetchVmailUser, dir)
	return nil
}

func sanitizeSubfolder(sub, fallbackName string) string {
	if sub == "" {
		sub = fallbackName
	}
	// Replace whitespace and unsafe chars with hyphens.
	out := make([]rune, 0, len(sub))
	for _, c := range sub {
		switch {
		case c >= 'a' && c <= 'z', c >= 'A' && c <= 'Z', c >= '0' && c <= '9', c == '-', c == '_':
			out = append(out, c)
		case c == ' ', c == '.':
			out = append(out, '-')
		}
	}
	if len(out) == 0 {
		return "fetch"
	}
	return string(out)
}

func genFetchID() string {
	b := make([]byte, 6)
	if _, err := rand.Read(b); err != nil {
		return fmt.Sprintf("%d", time.Now().UnixNano())
	}
	return hex.EncodeToString(b)
}
