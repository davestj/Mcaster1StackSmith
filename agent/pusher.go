package main

import (
	"bytes"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"log"
	"net/http"
	"os"
	"reflect"
	"runtime"
	"strings"
	"time"
)

const (
	defaultPushInterval = 30 * time.Second
	defaultStackSmith   = "https://stacksmith.mcaster1.local:9580"
)

// PushReport is the VM inventory payload sent to StackSmith.
type PushReport struct {
	Host string    `json:"host"`
	Type string    `json:"type"`
	VMs  []VMState `json:"vms"`
}

// VMState is a simplified VM representation for push reports.
type VMState struct {
	Name  string `json:"name"`
	State string `json:"state"`
	ID    string `json:"id,omitempty"`
}

// StartPushLoop launches a goroutine that periodically pushes VM inventory
// to the StackSmith control plane. It also detects changes and pushes immediately.
func StartPushLoop(platform Platform, token string) {
	hostname, _ := os.Hostname()
	stacksmithURL := os.Getenv("STACKSMITH_URL")
	if stacksmithURL == "" {
		stacksmithURL = defaultStackSmith
	}

	reportURL := stacksmithURL + "/api/agent/v1/index.php?action=report-vms"
	heartbeatURL := stacksmithURL + "/api/agent/v1/index.php?action=heartbeat"

	client := &http.Client{
		Timeout: 15 * time.Second,
		Transport: &http.Transport{
			TLSClientConfig: &tls.Config{InsecureSkipVerify: true},
		},
	}

	// Resolve host name to match DB registration
	hostName := resolveHostName(hostname)
	platformStr := string(platform)

	var lastVMs []VMState

	go func() {
		log.Printf("Push loop started: reporting to %s every %v as '%s'", stacksmithURL, defaultPushInterval, hostName)

		// Initial push on startup
		time.Sleep(5 * time.Second) // wait for agent to fully start
		pushReport(client, reportURL, token, hostName, platformStr, platform, &lastVMs)

		ticker := time.NewTicker(defaultPushInterval)
		heartbeatTicker := time.NewTicker(60 * time.Second)
		defer ticker.Stop()
		defer heartbeatTicker.Stop()

		for {
			select {
			case <-ticker.C:
				pushReport(client, reportURL, token, hostName, platformStr, platform, &lastVMs)

			case <-heartbeatTicker.C:
				pushHeartbeat(client, heartbeatURL, token, hostName)
			}
		}
	}()
}

func pushReport(client *http.Client, url, token, hostName, platformStr string, platform Platform, lastVMs *[]VMState) {
	vms := getCurrentVMs(platform)
	if vms == nil {
		return
	}

	// Check for changes
	if reflect.DeepEqual(vms, *lastVMs) {
		return // no changes, skip push
	}

	report := PushReport{
		Host: hostName,
		Type: platformStr,
		VMs:  vms,
	}

	body, _ := json.Marshal(report)
	req, err := http.NewRequest("POST", url, bytes.NewReader(body))
	if err != nil {
		log.Printf("Push error (create request): %v", err)
		return
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("X-Agent-Token", token)

	resp, err := client.Do(req)
	if err != nil {
		log.Printf("Push error (send): %v", err)
		return
	}
	defer resp.Body.Close()

	if resp.StatusCode == 200 {
		*lastVMs = vms
		log.Printf("Push report: %d VMs reported to StackSmith", len(vms))
	} else {
		log.Printf("Push error: HTTP %d", resp.StatusCode)
	}
}

func pushHeartbeat(client *http.Client, url, token, hostName string) {
	body, _ := json.Marshal(map[string]string{"host": hostName})
	req, _ := http.NewRequest("POST", url, bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("X-Agent-Token", token)

	resp, err := client.Do(req)
	if err != nil {
		return
	}
	resp.Body.Close()
}

func getCurrentVMs(platform Platform) []VMState {
	switch platform {
	case PlatformKVM:
		return getKVMVMs()
	case PlatformHyperV:
		return getHyperVVMs()
	default:
		return nil
	}
}

func getKVMVMs() []VMState {
	out, err := runCommand("virsh", "list", "--all", "--title")
	if err != nil {
		return nil
	}

	var vms []VMState
	for _, line := range strings.Split(out, "\n") {
		line = strings.TrimSpace(line)
		if line == "" || strings.HasPrefix(line, "Id") || strings.HasPrefix(line, "--") {
			continue
		}
		fields := strings.Fields(line)
		if len(fields) < 3 {
			continue
		}
		// Fields: ID Name State [State2]
		id := fields[0]
		name := fields[1]
		state := strings.ToLower(fields[2])
		if len(fields) > 3 && fields[2] == "shut" {
			state = "shutoff"
		}
		if id == "-" {
			id = ""
		}
		vms = append(vms, VMState{Name: name, State: state, ID: id})
	}
	return vms
}

func getHyperVVMs() []VMState {
	if runtime.GOOS != "windows" {
		return nil
	}

	out, err := runCommand("powershell", "-Command",
		`Get-VM | Select-Object Name,State | ConvertTo-Json`)
	if err != nil {
		return nil
	}

	var raw []struct {
		Name  string `json:"Name"`
		State int    `json:"State"`
	}
	if err := json.Unmarshal([]byte(out), &raw); err != nil {
		// Single VM returns object not array
		var single struct {
			Name  string `json:"Name"`
			State int    `json:"State"`
		}
		if err := json.Unmarshal([]byte(out), &single); err == nil {
			raw = append(raw, single)
		}
	}

	stateMap := map[int]string{2: "running", 3: "shutoff", 6: "saved", 9: "paused"}
	var vms []VMState
	for _, v := range raw {
		state := stateMap[v.State]
		if state == "" {
			state = fmt.Sprintf("unknown(%d)", v.State)
		}
		vms = append(vms, VMState{Name: v.Name, State: state})
	}
	return vms
}

func resolveHostName(hostname string) string {
	// Map FQDN to short names matching the DB
	known := map[string]string{
		"desktop.bthlcorp.local":      "mc1desktop",
		"kvm-1.bthlcorp.local":        "mc1-kvm-1",
		"git.casterclub.local":        "gitlocal",
		"SPIRITWALKER":                "SPIRITWALKER",
		"GRRCORE":                     "GRRCORE",
		"CASTERCLUB":                  "CASTERCLUB",
	}
	if name, ok := known[hostname]; ok {
		return name
	}
	// Try lowercase
	for k, v := range known {
		if strings.EqualFold(k, hostname) {
			return v
		}
	}
	return hostname
}

// runCommandPusher uses the shared runCommand from platform.go
// (alias to avoid import issues)
func runCommandPusher(name string, args ...string) (string, error) {
	return runCommand(name, args...)
}
