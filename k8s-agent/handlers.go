package main

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"time"
)

// --- JSON response helpers ---

// writeJSON marshals v to JSON and writes it with the correct Content-Type.
func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	enc := json.NewEncoder(w)
	enc.SetIndent("", "  ")
	if err := enc.Encode(v); err != nil {
		fmt.Fprintf(w, `{"error":"failed to encode response: %s"}`, err)
	}
}

// writeError writes a JSON error response.
func writeError(w http.ResponseWriter, status int, msg string) {
	writeJSON(w, status, map[string]string{"error": msg})
}

// --- Command execution helpers ---

// runCommand executes a command with a 30s timeout and returns stdout as a string.
func runCommand(name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), cmdTimeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, name, args...)
	out, err := cmd.CombinedOutput()
	if err != nil {
		return string(out), fmt.Errorf("command %q failed: %w — output: %s", name, err, strings.TrimSpace(string(out)))
	}
	return string(out), nil
}

// runCommandTimeout executes a command with a custom timeout.
func runCommandTimeout(timeout time.Duration, name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, name, args...)
	out, err := cmd.CombinedOutput()
	if err != nil {
		return string(out), fmt.Errorf("command %q failed: %w — output: %s", name, err, strings.TrimSpace(string(out)))
	}
	return string(out), nil
}

// trimOutput trims whitespace from command output.
func trimOutput(s string) string {
	return strings.TrimSpace(s)
}

// getHostname returns the current hostname.
func getHostname() string {
	h, _ := os.Hostname()
	return h
}

// --- Request/Response types ---

type ExecRequest struct {
	Command string `json:"command"`
	Timeout int    `json:"timeout"` // seconds, default 30
}

type ExecResponse struct {
	OK       bool   `json:"ok"`
	Stdout   string `json:"stdout"`
	Stderr   string `json:"stderr"`
	ExitCode int    `json:"exit_code"`
	Duration int64  `json:"duration_ms"`
}

type UpgradeRequest struct {
	Version string `json:"version"`
}

type CertEntry struct {
	Name          string `json:"name"`
	ExpiryDate    string `json:"expiry_date"`
	DaysRemaining int    `json:"days_remaining"`
	Authority     string `json:"authority"`
}

type MetricsResponse struct {
	CPUCount    int     `json:"cpu_count"`
	CPUUsage    float64 `json:"cpu_usage_percent"`
	TotalRAMMB  int     `json:"total_ram_mb"`
	UsedRAMMB   int     `json:"used_ram_mb"`
	AvailRAMMB  int     `json:"avail_ram_mb"`
	DiskTotalMB int     `json:"disk_total_mb"`
	DiskUsedMB  int     `json:"disk_used_mb"`
	DiskFreeMB  int     `json:"disk_free_mb"`
	PodCount    int     `json:"pod_count"`
	Conditions  []any   `json:"conditions"`
}

// --- Health endpoint (unauthenticated) ---

func handleHealth(startTime time.Time) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		hostname := getHostname()
		uptime := time.Since(startTime).Round(time.Second)

		kubeletStatus := "unknown"
		out, err := runCommand("systemctl", "is-active", "kubelet")
		if err == nil {
			kubeletStatus = trimOutput(out)
		}

		containerdStatus := "unknown"
		out, err = runCommand("systemctl", "is-active", "containerd")
		if err == nil {
			containerdStatus = trimOutput(out)
		}

		k8sVersion := "unknown"
		out, err = runCommand("kubelet", "--version")
		if err == nil {
			k8sVersion = trimOutput(out)
		}

		writeJSON(w, http.StatusOK, map[string]string{
			"status":     "ok",
			"hostname":   hostname,
			"kubelet":    kubeletStatus,
			"containerd": containerdStatus,
			"node_name":  hostname,
			"k8s_version": k8sVersion,
			"uptime":     uptime.String(),
		})
	}
}

// --- Node info endpoint ---

func handleNodeInfo() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		hostname := getHostname()
		out, err := runCommand("kubectl", "get", "node", hostname, "-o", "json")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to get node info: %s", err))
			return
		}

		var nodeData map[string]any
		if err := json.Unmarshal([]byte(out), &nodeData); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to parse node JSON: %s", err))
			return
		}

		// Extract relevant fields.
		result := map[string]any{
			"name": hostname,
		}

		if status, ok := nodeData["status"].(map[string]any); ok {
			if conditions, ok := status["conditions"].([]any); ok {
				result["conditions"] = conditions
			}
			if capacity, ok := status["capacity"].(map[string]any); ok {
				result["capacity"] = capacity
			}
			if allocatable, ok := status["allocatable"].(map[string]any); ok {
				result["allocatable"] = allocatable
			}
		}

		if metadata, ok := nodeData["metadata"].(map[string]any); ok {
			if labels, ok := metadata["labels"].(map[string]any); ok {
				result["labels"] = labels
			}
		}

		if spec, ok := nodeData["spec"].(map[string]any); ok {
			if taints, ok := spec["taints"].([]any); ok {
				result["taints"] = taints
			}
		}

		writeJSON(w, http.StatusOK, result)
	}
}

// --- Node pods endpoint ---

func handleNodePods() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		hostname := getHostname()
		out, err := runCommand("kubectl", "get", "pods",
			"--field-selector", fmt.Sprintf("spec.nodeName=%s", hostname),
			"-A", "-o", "json")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to list pods: %s", err))
			return
		}

		var podList map[string]any
		if err := json.Unmarshal([]byte(out), &podList); err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to parse pods JSON: %s", err))
			return
		}

		items, _ := podList["items"].([]any)
		if items == nil {
			items = []any{}
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"node":      hostname,
			"pod_count": len(items),
			"pods":      items,
		})
	}
}

// --- Drain endpoint ---

func handleDrain() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		hostname := getHostname()
		out, err := runCommandTimeout(150*time.Second, "kubectl", "drain", hostname,
			"--ignore-daemonsets", "--delete-emptydir-data", "--timeout=120s")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("drain failed: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"node":   hostname,
			"action": "drain",
			"output": trimOutput(out),
		})
	}
}

// --- Cordon/Uncordon endpoint ---

func handleCordon(cordon bool) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		hostname := getHostname()
		action := "cordon"
		if !cordon {
			action = "uncordon"
		}

		out, err := runCommand("kubectl", action, hostname)
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("%s failed: %s", action, err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"node":   hostname,
			"action": action,
			"output": trimOutput(out),
		})
	}
}

// --- Upgrade endpoint ---

func handleUpgrade() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req UpgradeRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}
		if req.Version == "" {
			writeError(w, http.StatusBadRequest, "version required")
			return
		}

		// Detect if this is a control plane node by checking for kube-apiserver.
		isControlPlane := false
		_, err := runCommand("pgrep", "-f", "kube-apiserver")
		if err == nil {
			isControlPlane = true
		}

		var out string
		if isControlPlane {
			// Control plane node: kubeadm upgrade apply.
			version := req.Version
			if !strings.HasPrefix(version, "v") {
				version = "v" + version
			}
			out, err = runCommandTimeout(300*time.Second, "kubeadm", "upgrade", "apply", version, "--yes")
		} else {
			// Worker node: kubeadm upgrade node.
			out, err = runCommandTimeout(300*time.Second, "kubeadm", "upgrade", "node")
		}

		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("upgrade failed: %s", err))
			return
		}

		role := "worker"
		if isControlPlane {
			role = "control-plane"
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":      true,
			"node":    getHostname(),
			"role":    role,
			"version": req.Version,
			"action":  "upgrade",
			"output":  trimOutput(out),
		})
	}
}

// --- Restart kubelet endpoint ---

func handleRestartKubelet() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out, err := runCommand("systemctl", "restart", "kubelet")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("kubelet restart failed: %s", err))
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{
			"ok":     true,
			"node":   getHostname(),
			"action": "restart-kubelet",
			"output": trimOutput(out),
		})
	}
}

// --- Certificate status endpoint ---

func handleCertStatus() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out, err := runCommand("kubeadm", "certs", "check-expiration")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("cert check failed: %s", err))
			return
		}

		certs := parseCertExpiration(out)
		writeJSON(w, http.StatusOK, map[string]any{
			"node":  getHostname(),
			"certs": certs,
			"raw":   trimOutput(out),
		})
	}
}

// parseCertExpiration parses the output of `kubeadm certs check-expiration`.
// Example line: "admin.conf     Jan 15, 2027 00:42 UTC   364d   ca"
func parseCertExpiration(output string) []CertEntry {
	var certs []CertEntry
	lines := strings.Split(output, "\n")
	inTable := false

	for _, line := range lines {
		trimmed := strings.TrimSpace(line)

		// Detect start of certificate table (after the header separator).
		if strings.HasPrefix(trimmed, "CERTIFICATE") {
			inTable = true
			continue
		}
		if !inTable {
			continue
		}
		// Skip separator and empty lines.
		if trimmed == "" || strings.HasPrefix(trimmed, "---") {
			continue
		}
		// Stop at the CA section header.
		if strings.HasPrefix(trimmed, "CERTIFICATE AUTHORITY") {
			// Continue parsing CA entries.
			continue
		}

		// Parse the line: name, expiry date, residual time, authority.
		// Use column-based parsing since fields are whitespace-aligned.
		fields := strings.Fields(trimmed)
		if len(fields) < 5 {
			continue
		}

		certName := fields[0]

		// Find the date portion — typically "Mon DD, YYYY HH:MM UTC"
		// followed by residual time and authority.
		// Attempt to parse backwards: last field = authority, second-to-last = residual.
		authority := fields[len(fields)-1]
		residual := fields[len(fields)-2]

		// Everything between name and residual is the date string.
		dateFields := fields[1 : len(fields)-2]
		dateStr := strings.Join(dateFields, " ")

		// Parse days remaining from residual (e.g., "364d", "11m2d").
		daysRemaining := parseDaysRemaining(residual)

		certs = append(certs, CertEntry{
			Name:          certName,
			ExpiryDate:    dateStr,
			DaysRemaining: daysRemaining,
			Authority:     authority,
		})
	}

	return certs
}

// parseDaysRemaining extracts approximate days from kubeadm's residual format.
// Examples: "364d", "11m2d", "1y364d".
func parseDaysRemaining(s string) int {
	days := 0
	current := ""
	for _, ch := range s {
		switch ch {
		case 'y':
			if n, err := strconv.Atoi(current); err == nil {
				days += n * 365
			}
			current = ""
		case 'm':
			if n, err := strconv.Atoi(current); err == nil {
				days += n * 30
			}
			current = ""
		case 'd':
			if n, err := strconv.Atoi(current); err == nil {
				days += n
			}
			current = ""
		default:
			current += string(ch)
		}
	}
	return days
}

// --- Certificate rotation endpoint ---

func handleCertRotate() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		out, err := runCommandTimeout(60*time.Second, "kubeadm", "certs", "renew", "all")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("cert rotation failed: %s", err))
			return
		}

		// Restart kubelet after cert rotation.
		kubeletOut, kubeletErr := runCommand("systemctl", "restart", "kubelet")

		writeJSON(w, http.StatusOK, map[string]any{
			"ok":              true,
			"node":            getHostname(),
			"action":          "cert-rotate",
			"renew_output":    trimOutput(out),
			"kubelet_restart": kubeletErr == nil,
			"kubelet_output":  trimOutput(kubeletOut),
		})
	}
}

// --- Logs endpoint ---

func handleLogs() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		service := r.URL.Query().Get("service")
		if service == "" {
			service = "kubelet"
		}

		// Validate service name to prevent injection.
		allowedServices := map[string]bool{
			"kubelet":    true,
			"containerd": true,
			"kube-proxy": true,
			"kubepods":   true,
		}
		if !allowedServices[service] {
			writeError(w, http.StatusBadRequest,
				fmt.Sprintf("unsupported service %q — allowed: kubelet, containerd, kube-proxy, kubepods", service))
			return
		}

		lines := r.URL.Query().Get("lines")
		if lines == "" {
			lines = "100"
		}
		lineCount, err := strconv.Atoi(lines)
		if err != nil || lineCount <= 0 || lineCount > 5000 {
			writeError(w, http.StatusBadRequest, "lines must be between 1 and 5000")
			return
		}

		out, err := runCommandTimeout(15*time.Second, "journalctl", "-u", service, "-n", strconv.Itoa(lineCount), "--no-pager")
		if err != nil {
			writeError(w, http.StatusInternalServerError, fmt.Sprintf("failed to get logs: %s", err))
			return
		}

		writeJSON(w, http.StatusOK, map[string]any{
			"node":    getHostname(),
			"service": service,
			"lines":   lineCount,
			"output":  out,
		})
	}
}

// --- Exec endpoint ---

func handleExec() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		var req ExecRequest
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeError(w, http.StatusBadRequest, "invalid JSON body")
			return
		}
		if req.Command == "" {
			writeError(w, http.StatusBadRequest, "command required")
			return
		}
		if req.Timeout <= 0 {
			req.Timeout = 30
		}
		if req.Timeout > 300 {
			req.Timeout = 300 // cap at 5 minutes
		}

		ctx, cancel := context.WithTimeout(context.Background(), time.Duration(req.Timeout)*time.Second)
		defer cancel()

		cmd := exec.CommandContext(ctx, "bash", "-c", req.Command)

		var stdout, stderr bytes.Buffer
		cmd.Stdout = &stdout
		cmd.Stderr = &stderr

		start := time.Now()
		err := cmd.Run()
		duration := time.Since(start).Milliseconds()

		exitCode := 0
		if err != nil {
			if exitErr, ok := err.(*exec.ExitError); ok {
				exitCode = exitErr.ExitCode()
			} else {
				exitCode = -1
			}
		}

		writeJSON(w, http.StatusOK, ExecResponse{
			OK:       exitCode == 0,
			Stdout:   stdout.String(),
			Stderr:   stderr.String(),
			ExitCode: exitCode,
			Duration: duration,
		})
	}
}

// --- Metrics endpoint ---

func handleMetrics() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		metrics := gatherMetrics()
		writeJSON(w, http.StatusOK, metrics)
	}
}

// gatherMetrics collects CPU, RAM, disk, pod count, and node conditions.
func gatherMetrics() MetricsResponse {
	m := MetricsResponse{}

	// CPU count from /proc/cpuinfo.
	cpuData, err := os.ReadFile("/proc/cpuinfo")
	if err == nil {
		count := 0
		scanner := bufio.NewScanner(strings.NewReader(string(cpuData)))
		for scanner.Scan() {
			if strings.HasPrefix(scanner.Text(), "processor") {
				count++
			}
		}
		m.CPUCount = count
	}

	// CPU usage from /proc/stat — snapshot-based (1 second sample).
	m.CPUUsage = sampleCPUUsage()

	// Memory from /proc/meminfo.
	memData, err := os.ReadFile("/proc/meminfo")
	if err == nil {
		var totalKB, availKB int
		for _, line := range strings.Split(string(memData), "\n") {
			if strings.HasPrefix(line, "MemTotal:") {
				fields := strings.Fields(line)
				if len(fields) >= 2 {
					totalKB, _ = strconv.Atoi(fields[1])
					m.TotalRAMMB = totalKB / 1024
				}
			}
			if strings.HasPrefix(line, "MemAvailable:") {
				fields := strings.Fields(line)
				if len(fields) >= 2 {
					availKB, _ = strconv.Atoi(fields[1])
					m.AvailRAMMB = availKB / 1024
				}
			}
		}
		if totalKB > 0 && availKB > 0 {
			m.UsedRAMMB = (totalKB - availKB) / 1024
		}
	}

	// Disk usage from df.
	out, err := runCommand("df", "-BM", "--output=size,used,avail", "/")
	if err == nil {
		lines := strings.Split(trimOutput(out), "\n")
		if len(lines) >= 2 {
			fields := strings.Fields(lines[1])
			if len(fields) >= 3 {
				m.DiskTotalMB, _ = strconv.Atoi(strings.TrimSuffix(fields[0], "M"))
				m.DiskUsedMB, _ = strconv.Atoi(strings.TrimSuffix(fields[1], "M"))
				m.DiskFreeMB, _ = strconv.Atoi(strings.TrimSuffix(fields[2], "M"))
			}
		}
	}

	// Pod count on this node.
	hostname := getHostname()
	out, err = runCommand("kubectl", "get", "pods",
		"--field-selector", fmt.Sprintf("spec.nodeName=%s", hostname),
		"-A", "--no-headers")
	if err == nil {
		lines := strings.Split(trimOutput(out), "\n")
		count := 0
		for _, l := range lines {
			if strings.TrimSpace(l) != "" {
				count++
			}
		}
		m.PodCount = count
	}

	// Node conditions.
	out, err = runCommand("kubectl", "get", "node", hostname, "-o", "json")
	if err == nil {
		var nodeData map[string]any
		if json.Unmarshal([]byte(out), &nodeData) == nil {
			if status, ok := nodeData["status"].(map[string]any); ok {
				if conditions, ok := status["conditions"].([]any); ok {
					m.Conditions = conditions
				}
			}
		}
	}
	if m.Conditions == nil {
		m.Conditions = []any{}
	}

	return m
}

// sampleCPUUsage reads /proc/stat twice with a 1-second gap to calculate usage.
func sampleCPUUsage() float64 {
	read := func() (idle, total uint64) {
		data, err := os.ReadFile("/proc/stat")
		if err != nil {
			return 0, 0
		}
		lines := strings.Split(string(data), "\n")
		if len(lines) == 0 {
			return 0, 0
		}
		// First line: "cpu  user nice system idle iowait irq softirq steal ..."
		fields := strings.Fields(lines[0])
		if len(fields) < 5 || fields[0] != "cpu" {
			return 0, 0
		}
		var sum uint64
		for i := 1; i < len(fields); i++ {
			v, _ := strconv.ParseUint(fields[i], 10, 64)
			sum += v
			if i == 4 { // idle is field index 4 (1-based from fields[1])
				idle = v
			}
		}
		return idle, sum
	}

	idle1, total1 := read()
	time.Sleep(1 * time.Second)
	idle2, total2 := read()

	if total2 <= total1 {
		return 0
	}
	idleDelta := float64(idle2 - idle1)
	totalDelta := float64(total2 - total1)
	usage := (1.0 - idleDelta/totalDelta) * 100.0
	if usage < 0 {
		return 0
	}
	return usage
}

// --- Full status endpoint ---

func handleFullStatus(startTime time.Time) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		hostname := getHostname()
		uptime := time.Since(startTime).Round(time.Second)

		// Health info.
		kubeletStatus := "unknown"
		out, err := runCommand("systemctl", "is-active", "kubelet")
		if err == nil {
			kubeletStatus = trimOutput(out)
		}

		containerdStatus := "unknown"
		out, err = runCommand("systemctl", "is-active", "containerd")
		if err == nil {
			containerdStatus = trimOutput(out)
		}

		k8sVersion := "unknown"
		out, err = runCommand("kubelet", "--version")
		if err == nil {
			k8sVersion = trimOutput(out)
		}

		health := map[string]string{
			"status":     "ok",
			"hostname":   hostname,
			"kubelet":    kubeletStatus,
			"containerd": containerdStatus,
			"k8s_version": k8sVersion,
			"uptime":     uptime.String(),
		}

		// Node info.
		var nodeInfo map[string]any
		out, err = runCommand("kubectl", "get", "node", hostname, "-o", "json")
		if err == nil {
			var nodeData map[string]any
			if json.Unmarshal([]byte(out), &nodeData) == nil {
				nodeInfo = make(map[string]any)
				nodeInfo["name"] = hostname
				if status, ok := nodeData["status"].(map[string]any); ok {
					if conditions, ok := status["conditions"].([]any); ok {
						nodeInfo["conditions"] = conditions
					}
					if capacity, ok := status["capacity"].(map[string]any); ok {
						nodeInfo["capacity"] = capacity
					}
					if allocatable, ok := status["allocatable"].(map[string]any); ok {
						nodeInfo["allocatable"] = allocatable
					}
				}
				if metadata, ok := nodeData["metadata"].(map[string]any); ok {
					if labels, ok := metadata["labels"].(map[string]any); ok {
						nodeInfo["labels"] = labels
					}
				}
				if spec, ok := nodeData["spec"].(map[string]any); ok {
					if taints, ok := spec["taints"].([]any); ok {
						nodeInfo["taints"] = taints
					}
				}
			}
		}

		// Certs.
		var certs []CertEntry
		out, err = runCommand("kubeadm", "certs", "check-expiration")
		if err == nil {
			certs = parseCertExpiration(out)
		}
		if certs == nil {
			certs = []CertEntry{}
		}

		// Metrics.
		metrics := gatherMetrics()

		writeJSON(w, http.StatusOK, map[string]any{
			"health":  health,
			"node":    nodeInfo,
			"certs":   certs,
			"metrics": metrics,
		})
	}
}

// --- Catch-all 404 ---

func handleNotFound() http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		writeError(w, http.StatusNotFound, fmt.Sprintf("endpoint not found: %s %s", r.Method, r.URL.Path))
	}
}
