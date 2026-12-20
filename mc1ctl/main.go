// mc1ctl — StackSmith CLI for remote hypervisor management
//
// Usage:
//   mc1ctl exec <host> <command>          — Execute command on host via agent
//   mc1ctl exec --group <rg> <command>    — Execute on all hosts in resource group
//   mc1ctl profile <host>                 — Get full system profile
//   mc1ctl status [host|--all]            — Agent health check
//   mc1ctl vms [host|--all]               — List VMs
//   mc1ctl disks <host>                   — List storage disks
//   mc1ctl deploy <host> <local> <remote> — Copy file to host
//   mc1ctl config <host>                  — Get agent config from StackSmith
//
// Config: reads token from /opt/stacksmith/agent-token or MC1CTL_TOKEN env
// Hosts: resolved via StackSmith API or direct IP

package main

import (
	"crypto/tls"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"strings"
	"time"
)

const (
	defaultStackSmithURL = "https://stacksmith.mcaster1.local:9580"
	agentPort            = 9590
)

var (
	agentToken string
	httpClient *http.Client
)

func init() {
	httpClient = &http.Client{
		Timeout: 30 * time.Second,
		Transport: &http.Transport{
			TLSClientConfig: &tls.Config{InsecureSkipVerify: true},
		},
	}
}

func main() {
	// Load token
	agentToken = os.Getenv("MC1CTL_TOKEN")
	if agentToken == "" {
		if data, err := os.ReadFile("/opt/stacksmith/agent-token"); err == nil {
			agentToken = strings.TrimSpace(string(data))
		}
	}
	if agentToken == "" {
		// Try home dir
		home, _ := os.UserHomeDir()
		if data, err := os.ReadFile(home + "/.mc1ctl-token"); err == nil {
			agentToken = strings.TrimSpace(string(data))
		}
	}

	if len(os.Args) < 2 {
		usage()
		os.Exit(1)
	}

	cmd := os.Args[1]

	switch cmd {
	case "exec":
		cmdExec()
	case "profile":
		cmdProfile()
	case "status":
		cmdStatus()
	case "vms":
		cmdVMs()
	case "disks":
		cmdDisks()
	case "deploy":
		cmdDeploy()
	case "config":
		cmdConfig()
	case "help", "--help", "-h":
		usage()
	default:
		fmt.Fprintf(os.Stderr, "unknown command: %s\n", cmd)
		usage()
		os.Exit(1)
	}
}

func usage() {
	fmt.Println(`mc1ctl — StackSmith Remote Management CLI

Usage:
  mc1ctl exec <host> <command...>     Execute command on remote host
  mc1ctl exec --all <command...>      Execute on all hosts
  mc1ctl profile <host>               Full system profile
  mc1ctl status [host|--all]          Agent health check
  mc1ctl vms [host|--all]             List VMs
  mc1ctl disks <host>                 List storage disks
  mc1ctl config <host>                Get agent config
  mc1ctl help                         This help

Environment:
  MC1CTL_TOKEN   Agent auth token (or /opt/stacksmith/agent-token)

Hosts can be specified by name (resolved via DB) or IP address.`)
}

// --- Commands ---

func cmdExec() {
	if len(os.Args) < 4 {
		fmt.Fprintln(os.Stderr, "usage: mc1ctl exec <host> <command...>")
		os.Exit(1)
	}
	host := os.Args[2]
	command := strings.Join(os.Args[3:], " ")

	if host == "--all" {
		hosts := getAllHosts()
		for _, h := range hosts {
			fmt.Printf("=== %s ===\n", h.Name)
			result := agentPost(h.IP, "/exec", map[string]string{"command": command})
			printExecResult(result)
		}
		return
	}

	ip := resolveHost(host)
	result := agentPost(ip, "/exec", map[string]string{"command": command})
	printExecResult(result)
}

func cmdProfile() {
	if len(os.Args) < 3 {
		fmt.Fprintln(os.Stderr, "usage: mc1ctl profile <host>")
		os.Exit(1)
	}
	ip := resolveHost(os.Args[2])
	data := agentGet(ip, "/profile")
	prettyPrint(data)
}

func cmdStatus() {
	target := "--all"
	if len(os.Args) > 2 {
		target = os.Args[2]
	}

	if target == "--all" {
		hosts := getAllHosts()
		fmt.Printf("%-20s %-16s %-10s %-10s %s\n", "HOST", "IP", "PLATFORM", "STATUS", "UPTIME")
		fmt.Println(strings.Repeat("-", 80))
		for _, h := range hosts {
			data := agentGet(h.IP, "/health")
			status := "offline"
			uptime := ""
			platform := ""
			if m, ok := data.(map[string]interface{}); ok {
				if s, ok := m["status"].(string); ok { status = s }
				if u, ok := m["uptime"].(string); ok { uptime = u }
				if p, ok := m["platform"].(string); ok { platform = p }
			}
			icon := "✗"
			if status == "ok" { icon = "✓" }
			fmt.Printf("%s %-18s %-16s %-10s %-10s %s\n", icon, h.Name, h.IP, platform, status, uptime)
		}
		return
	}

	ip := resolveHost(target)
	data := agentGet(ip, "/health")
	prettyPrint(data)
}

func cmdVMs() {
	target := "--all"
	if len(os.Args) > 2 {
		target = os.Args[2]
	}

	if target == "--all" {
		hosts := getAllHosts()
		for _, h := range hosts {
			fmt.Printf("=== %s (%s) ===\n", h.Name, h.IP)
			data := agentGet(h.IP, "/vms")
			if arr, ok := data.([]interface{}); ok {
				for _, v := range arr {
					if vm, ok := v.(map[string]interface{}); ok {
						fmt.Printf("  %-30s %s\n", vm["name"], vm["state"])
					}
				}
			}
		}
		return
	}

	ip := resolveHost(target)
	data := agentGet(ip, "/vms")
	prettyPrint(data)
}

func cmdDisks() {
	if len(os.Args) < 3 {
		fmt.Fprintln(os.Stderr, "usage: mc1ctl disks <host>")
		os.Exit(1)
	}
	ip := resolveHost(os.Args[2])
	data := agentGet(ip, "/storage/disks")
	prettyPrint(data)
}

func cmdDeploy() {
	fmt.Fprintln(os.Stderr, "deploy command: coming soon (use scp for now)")
	os.Exit(1)
}

func cmdConfig() {
	if len(os.Args) < 3 {
		fmt.Fprintln(os.Stderr, "usage: mc1ctl config <host>")
		os.Exit(1)
	}
	host := os.Args[2]
	// Query StackSmith API for agent config
	url := defaultStackSmithURL + "/api/resource-groups/v1/index.php?action=agent-config&host=" + host
	resp, err := httpClient.Get(url)
	if err != nil {
		fmt.Fprintf(os.Stderr, "error: %v\n", err)
		os.Exit(1)
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(resp.Body)
	var data interface{}
	json.Unmarshal(body, &data)
	prettyPrint(data)
}

// --- Agent communication ---

func agentGet(ip, path string) interface{} {
	url := fmt.Sprintf("https://%s:%d%s", ip, agentPort, path)
	req, _ := http.NewRequest("GET", url, nil)
	req.Header.Set("X-Agent-Token", agentToken)

	resp, err := httpClient.Do(req)
	if err != nil {
		return map[string]string{"error": err.Error()}
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(resp.Body)
	var data interface{}
	json.Unmarshal(body, &data)
	return data
}

func agentPost(ip, path string, payload map[string]string) interface{} {
	url := fmt.Sprintf("https://%s:%d%s", ip, agentPort, path)
	jsonBody, _ := json.Marshal(payload)
	req, _ := http.NewRequest("POST", url, strings.NewReader(string(jsonBody)))
	req.Header.Set("X-Agent-Token", agentToken)
	req.Header.Set("Content-Type", "application/json")

	resp, err := httpClient.Do(req)
	if err != nil {
		return map[string]string{"error": err.Error()}
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(resp.Body)
	var data interface{}
	json.Unmarshal(body, &data)
	return data
}

// --- Host resolution ---

type HostInfo struct {
	Name string
	IP   string
}

var hostCache []HostInfo

func resolveHost(name string) string {
	// Direct IP
	if strings.Count(name, ".") == 3 {
		return name
	}
	// Known hosts
	known := map[string]string{
		"mc1desktop":   "10.3.3.179",
		"mc1-kvm-1":    "10.3.3.228",
		"gitlocal":     "10.3.3.16",
		"SPIRITWALKER": "10.3.3.229",
		"GRRCORE":      "10.5.5.41",
		"CASTERCLUB":   "10.3.2.152",
	}
	if ip, ok := known[name]; ok {
		return ip
	}
	// Case-insensitive
	for k, v := range known {
		if strings.EqualFold(k, name) {
			return v
		}
	}
	fmt.Fprintf(os.Stderr, "unknown host: %s\n", name)
	os.Exit(1)
	return ""
}

func getAllHosts() []HostInfo {
	if hostCache != nil {
		return hostCache
	}
	hostCache = []HostInfo{
		{Name: "mc1desktop", IP: "10.3.3.179"},
		{Name: "mc1-kvm-1", IP: "10.3.3.228"},
		{Name: "gitlocal", IP: "10.3.3.16"},
		{Name: "SPIRITWALKER", IP: "10.3.3.229"},
		{Name: "GRRCORE", IP: "10.5.5.41"},
		{Name: "CASTERCLUB", IP: "10.3.2.152"},
	}
	return hostCache
}

// --- Helpers ---

func prettyPrint(data interface{}) {
	out, _ := json.MarshalIndent(data, "", "  ")
	fmt.Println(string(out))
}

func printExecResult(data interface{}) {
	if m, ok := data.(map[string]interface{}); ok {
		if stdout, ok := m["stdout"].(string); ok && stdout != "" {
			fmt.Print(stdout)
		}
		if stderr, ok := m["stderr"].(string); ok && stderr != "" {
			fmt.Fprint(os.Stderr, stderr)
		}
		if exitCode, ok := m["exit_code"].(float64); ok && exitCode != 0 {
			os.Exit(int(exitCode))
		}
		if errMsg, ok := m["error"].(string); ok {
			fmt.Fprintln(os.Stderr, "error:", errMsg)
			os.Exit(1)
		}
	} else {
		prettyPrint(data)
	}
}
