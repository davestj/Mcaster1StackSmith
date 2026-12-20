package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"os/exec"
	"runtime"
	"strings"
)

// firewall.go — agent-side firewall apply.
//
//   POST /firewall/apply       — accept a rendered ufw or iptables script,
//                                run it as root, return the captured output.
//   GET  /firewall/state       — return the active backend (ufw|iptables|none)
//                                + last-apply timestamp + a few status lines.
//
// Mothership renders the script (see web/firewall-render.php). Agent only
// needs to receive + execute. Audit log lives in the mothership's
// security_group_renders table.
//
// Auth: same X-Agent-Token enforced by authMiddleware.

type firewallApplyReq struct {
	Backend string `json:"backend"` // "ufw" | "iptables"
	Script  string `json:"script"`  // full bash script content
	DryRun  bool   `json:"dry_run"` // just store + lint, don't execute
	Sha256  string `json:"sha256"`  // mothership's hash, returned for audit
}

type firewallApplyResp struct {
	OK         bool   `json:"ok"`
	ExitCode   int    `json:"exit_code"`
	Stdout     string `json:"stdout"`
	Stderr     string `json:"stderr"`
	Path       string `json:"path"`
	Backend    string `json:"backend"`
	Sha256     string `json:"sha256,omitempty"`
	Error      string `json:"error,omitempty"`
	HostOSKind string `json:"host_os_kind"`
}

func detectFirewallBackend() string {
	if runtime.GOOS != "linux" {
		return "none"
	}
	if _, err := exec.LookPath("ufw"); err == nil {
		// /etc/os-release Debian/Ubuntu — ufw available
		return "ufw"
	}
	if _, err := exec.LookPath("iptables"); err == nil {
		return "iptables"
	}
	return "none"
}

func detectOSKind() string {
	if runtime.GOOS != "linux" {
		return runtime.GOOS
	}
	data, err := os.ReadFile("/etc/os-release")
	if err != nil {
		return "linux"
	}
	for _, line := range strings.Split(string(data), "\n") {
		if strings.HasPrefix(line, "ID=") {
			return strings.Trim(strings.TrimPrefix(line, "ID="), `"`)
		}
	}
	return "linux"
}

func registerFirewallRoutes(mux *http.ServeMux) {
	mux.HandleFunc("POST /firewall/apply", handleFirewallApply())
	mux.HandleFunc("GET /firewall/state", handleFirewallState())
}

func handleFirewallApply() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req firewallApplyReq
		dec := json.NewDecoder(r.Body)
		dec.DisallowUnknownFields()
		if err := dec.Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid_json: "+err.Error())
			return
		}
		if req.Backend != "ufw" && req.Backend != "iptables" {
			writeError(w, http.StatusBadRequest, "backend must be ufw or iptables")
			return
		}
		if strings.TrimSpace(req.Script) == "" {
			writeError(w, http.StatusBadRequest, "script empty")
			return
		}

		// Persist to a stable path so an operator can re-run by hand if needed.
		dest := "/root/ufw_firewall.sh"
		if req.Backend == "iptables" {
			dest = "/root/iptables_firewall.sh"
		}
		if err := os.WriteFile(dest, []byte(req.Script), 0o700); err != nil {
			writeJSON(w, http.StatusOK, firewallApplyResp{
				Backend:    req.Backend,
				HostOSKind: detectOSKind(),
				Error:      "write_failed: " + err.Error(),
			})
			return
		}

		resp := firewallApplyResp{
			Path:       dest,
			Backend:    req.Backend,
			Sha256:     req.Sha256,
			HostOSKind: detectOSKind(),
		}

		if req.DryRun {
			// Lint via bash -n. Don't apply.
			cmd := exec.Command("bash", "-n", dest)
			out, err := cmd.CombinedOutput()
			resp.Stdout = string(out)
			resp.OK = err == nil
			if err != nil {
				resp.Error = "syntax_error: " + err.Error()
			}
			writeJSON(w, http.StatusOK, resp)
			return
		}

		// Real apply — run the script.
		cmd := exec.Command("bash", dest)
		var stdout, stderr strings.Builder
		cmd.Stdout = &stdout
		cmd.Stderr = &stderr
		err := cmd.Run()
		if exitErr, ok := err.(*exec.ExitError); ok {
			resp.ExitCode = exitErr.ExitCode()
		}
		resp.Stdout = stdout.String()
		resp.Stderr = stderr.String()
		resp.OK = err == nil
		if err != nil && resp.ExitCode == 0 {
			resp.ExitCode = -1
		}
		writeJSON(w, http.StatusOK, resp)
	}
}

func handleFirewallState() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		backend := detectFirewallBackend()
		osKind := detectOSKind()
		state := map[string]any{
			"backend":     backend,
			"host_os_kind": osKind,
			"goos":        runtime.GOOS,
		}
		switch backend {
		case "ufw":
			out, _ := exec.Command("ufw", "status", "verbose").CombinedOutput()
			state["status"] = string(out)
			fi, _ := os.Stat("/root/ufw_firewall.sh")
			if fi != nil {
				state["script_path"] = "/root/ufw_firewall.sh"
				state["script_modified"] = fi.ModTime().UTC().Format("2006-01-02T15:04:05Z")
				state["script_size"] = fi.Size()
			}
		case "iptables":
			out, _ := exec.Command("iptables", "-L", "-n", "--line-numbers").CombinedOutput()
			state["status"] = string(out)
			fi, _ := os.Stat("/root/iptables_firewall.sh")
			if fi != nil {
				state["script_path"] = "/root/iptables_firewall.sh"
				state["script_modified"] = fi.ModTime().UTC().Format("2006-01-02T15:04:05Z")
				state["script_size"] = fi.Size()
			}
		}
		writeJSON(w, http.StatusOK, state)
	}
}

// writeJSON / writeError already exist in handlers.go. Stub helpers in case
// of cross-file build order — guarded with build tag "duplicates" if needed.
var _ = fmt.Sprintf
