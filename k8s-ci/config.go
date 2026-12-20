package main

import (
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"strings"
	"time"
)

// ClusterSpec defines the full specification for a K8s cluster.
type ClusterSpec struct {
	Name         string         `yaml:"name"`
	K8sVersion   string         `yaml:"k8s_version"`
	CNI          string         `yaml:"cni"`
	PodCIDR      string         `yaml:"pod_cidr"`
	ServiceCIDR  string         `yaml:"service_cidr"`
	Hypervisor   string         `yaml:"hypervisor"`
	HypervisorIP string         `yaml:"hypervisor_ip"`
	AgentPort    int            `yaml:"agent_port"`
	AgentToken   string         `yaml:"agent_token"`
	MC1MImage    string         `yaml:"mc1m_image"`
	DNSDomain    string         `yaml:"dns_domain"`
	ControlPlane NodeSpec       `yaml:"control_plane"`
	Workers      WorkerSpec     `yaml:"workers"`
	Options      ClusterOptions `yaml:"options"`
}

// NodeSpec defines a single VM node.
type NodeSpec struct {
	Name   string `yaml:"name"`
	VCPU   int    `yaml:"vcpu"`
	RAMGB  int    `yaml:"ram_gb"`
	DiskGB int    `yaml:"disk_gb"`
	IP     string `yaml:"ip"`
}

// WorkerSpec defines the worker node pool.
type WorkerSpec struct {
	Count      int      `yaml:"count"`
	NamePrefix string   `yaml:"name_prefix"`
	VCPU       int      `yaml:"vcpu"`
	RAMGB      int      `yaml:"ram_gb"`
	DiskGB     int      `yaml:"disk_gb"`
	IPs        []string `yaml:"ips"`
}

// ClusterOptions defines optional post-provision steps.
type ClusterOptions struct {
	ADJoin       bool `yaml:"ad_join"`
	AgentInstall bool `yaml:"agent_install"`
	PKIDeploy    bool `yaml:"pki_deploy"`
	DNSRegister  bool `yaml:"dns_register"`
}

// LoadSpec reads a ClusterSpec from a YAML file.
// Uses a minimal YAML parser (no external deps) that handles the flat/nested
// structure of our cluster spec files.
func LoadSpec(path string) (*ClusterSpec, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, fmt.Errorf("reading spec file %s: %w", path, err)
	}
	return parseYAML(string(data))
}

// LoadSpecFromAPI fetches a ClusterSpec from the StackSmith API.
func LoadSpecFromAPI(apiURL, token string, clusterID int) (*ClusterSpec, error) {
	url := fmt.Sprintf("%s/api/v1/clusters/%d/spec", apiURL, clusterID)

	client := &http.Client{Timeout: 30 * time.Second}
	req, err := http.NewRequest("GET", url, nil)
	if err != nil {
		return nil, fmt.Errorf("building request: %w", err)
	}
	req.Header.Set("Authorization", "Bearer "+token)
	req.Header.Set("Accept", "application/json")

	resp, err := client.Do(req)
	if err != nil {
		return nil, fmt.Errorf("calling StackSmith API: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		body, _ := io.ReadAll(resp.Body)
		return nil, fmt.Errorf("API returned %d: %s", resp.StatusCode, string(body))
	}

	var spec ClusterSpec
	if err := json.NewDecoder(resp.Body).Decode(&spec); err != nil {
		return nil, fmt.Errorf("decoding API response: %w", err)
	}

	if err := validateSpec(&spec); err != nil {
		return nil, err
	}

	return &spec, nil
}

// validateSpec checks that required fields are populated.
func validateSpec(spec *ClusterSpec) error {
	if spec.Name == "" {
		return fmt.Errorf("spec: name is required")
	}
	if spec.K8sVersion == "" {
		return fmt.Errorf("spec: k8s_version is required")
	}
	if spec.HypervisorIP == "" {
		return fmt.Errorf("spec: hypervisor_ip is required")
	}
	if spec.AgentPort == 0 {
		spec.AgentPort = 9590
	}
	if spec.ControlPlane.IP == "" {
		return fmt.Errorf("spec: control_plane.ip is required")
	}
	if spec.ControlPlane.Name == "" {
		return fmt.Errorf("spec: control_plane.name is required")
	}
	if spec.Workers.Count < 0 {
		return fmt.Errorf("spec: workers.count must be >= 0")
	}
	if spec.Workers.Count > 0 && len(spec.Workers.IPs) < spec.Workers.Count {
		return fmt.Errorf("spec: workers.ips has %d entries but count is %d",
			len(spec.Workers.IPs), spec.Workers.Count)
	}
	if spec.CNI == "" {
		spec.CNI = "flannel"
	}
	if spec.PodCIDR == "" {
		spec.PodCIDR = "10.244.0.0/16"
	}
	if spec.ServiceCIDR == "" {
		spec.ServiceCIDR = "10.96.0.0/12"
	}
	return nil
}

// allNodeIPs returns all node IPs: control plane + workers.
func (s *ClusterSpec) allNodeIPs() []string {
	ips := []string{s.ControlPlane.IP}
	for i := 0; i < s.Workers.Count && i < len(s.Workers.IPs); i++ {
		ips = append(ips, s.Workers.IPs[i])
	}
	return ips
}

// workerName returns the hostname for worker at index i.
func (s *ClusterSpec) workerName(i int) string {
	prefix := s.Workers.NamePrefix
	if prefix == "" {
		prefix = s.Name + "-node"
	}
	return fmt.Sprintf("%s-%d", prefix, i+1)
}

// --- Minimal YAML parser (handles our spec format, stdlib only) ---

// parseYAML is a purpose-built YAML parser for ClusterSpec files.
// It handles top-level scalars and one level of nesting (control_plane, workers, options).
func parseYAML(content string) (*ClusterSpec, error) {
	spec := &ClusterSpec{}
	lines := strings.Split(content, "\n")

	var currentSection string

	for _, rawLine := range lines {
		// Strip comments
		if idx := strings.Index(rawLine, " #"); idx >= 0 {
			rawLine = rawLine[:idx]
		}
		trimmed := strings.TrimSpace(rawLine)
		if trimmed == "" || strings.HasPrefix(trimmed, "#") {
			continue
		}

		// Detect indentation level
		indent := len(rawLine) - len(strings.TrimLeft(rawLine, " "))

		// List item (ips)
		if strings.HasPrefix(trimmed, "- ") {
			val := unquote(strings.TrimSpace(trimmed[2:]))
			if currentSection == "workers" {
				spec.Workers.IPs = append(spec.Workers.IPs, val)
			}
			continue
		}

		parts := strings.SplitN(trimmed, ":", 2)
		if len(parts) != 2 {
			continue
		}
		key := strings.TrimSpace(parts[0])
		val := unquote(strings.TrimSpace(parts[1]))

		// Top-level section headers (value is empty)
		if indent == 0 && val == "" {
			currentSection = key
			continue
		}

		// Top-level keys
		if indent == 0 {
			currentSection = ""
			switch key {
			case "name":
				spec.Name = val
			case "k8s_version":
				spec.K8sVersion = val
			case "cni":
				spec.CNI = val
			case "pod_cidr":
				spec.PodCIDR = val
			case "service_cidr":
				spec.ServiceCIDR = val
			case "hypervisor":
				spec.Hypervisor = val
			case "hypervisor_ip":
				spec.HypervisorIP = val
			case "agent_port":
				fmt.Sscanf(val, "%d", &spec.AgentPort)
			case "agent_token":
				spec.AgentToken = val
			case "mc1m_image":
				spec.MC1MImage = val
			case "dns_domain":
				spec.DNSDomain = val
			}
			continue
		}

		// Nested keys
		switch currentSection {
		case "control_plane":
			switch key {
			case "name":
				spec.ControlPlane.Name = val
			case "vcpu":
				fmt.Sscanf(val, "%d", &spec.ControlPlane.VCPU)
			case "ram_gb":
				fmt.Sscanf(val, "%d", &spec.ControlPlane.RAMGB)
			case "disk_gb":
				fmt.Sscanf(val, "%d", &spec.ControlPlane.DiskGB)
			case "ip":
				spec.ControlPlane.IP = val
			}
		case "workers":
			switch key {
			case "count":
				fmt.Sscanf(val, "%d", &spec.Workers.Count)
			case "name_prefix":
				spec.Workers.NamePrefix = val
			case "vcpu":
				fmt.Sscanf(val, "%d", &spec.Workers.VCPU)
			case "ram_gb":
				fmt.Sscanf(val, "%d", &spec.Workers.RAMGB)
			case "disk_gb":
				fmt.Sscanf(val, "%d", &spec.Workers.DiskGB)
			case "ips":
				// List items follow; handled by "- " branch above
			}
		case "options":
			switch key {
			case "ad_join":
				spec.Options.ADJoin = val == "true"
			case "agent_install":
				spec.Options.AgentInstall = val == "true"
			case "pki_deploy":
				spec.Options.PKIDeploy = val == "true"
			case "dns_register":
				spec.Options.DNSRegister = val == "true"
			}
		}
	}

	if err := validateSpec(spec); err != nil {
		return nil, err
	}

	return spec, nil
}

// unquote removes surrounding quotes from a YAML value.
func unquote(s string) string {
	if len(s) >= 2 {
		if (s[0] == '"' && s[len(s)-1] == '"') || (s[0] == '\'' && s[len(s)-1] == '\'') {
			return s[1 : len(s)-1]
		}
	}
	return s
}
