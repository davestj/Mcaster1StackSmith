package main

import (
	"encoding/json"
	"fmt"
	"os"
	"os/exec"
	"strings"
)

// runAnsible invokes an Ansible playbook with dynamic inventory targeting
// the given hosts and passing ClusterSpec variables as extra vars.
func runAnsible(role string, hosts []string, spec *ClusterSpec) error {
	if len(hosts) == 0 {
		return fmt.Errorf("no hosts provided for ansible role %s", role)
	}

	// Build the comma-separated inventory string.
	// Ansible requires a trailing comma for single-host inventories.
	inventory := strings.Join(hosts, ",") + ","

	// Build extra vars as JSON
	extraVars := map[string]interface{}{
		"vm_roles":    []string{role},
		"k8s_version": spec.K8sVersion,
		"cni":         spec.CNI,
		"pod_cidr":    spec.PodCIDR,
		"service_cidr": spec.ServiceCIDR,
		"dns_domain":  spec.DNSDomain,
		"cluster_name": spec.Name,
		"ad_join":      spec.Options.ADJoin,
		"pki_deploy":   spec.Options.PKIDeploy,
	}

	varsJSON, err := json.Marshal(extraVars)
	if err != nil {
		return fmt.Errorf("marshaling extra vars: %w", err)
	}

	// Look for site.yml in common locations
	playbookPath := findPlaybook()
	if playbookPath == "" {
		return fmt.Errorf("could not locate site.yml playbook; set ANSIBLE_PLAYBOOK env or run from project root")
	}

	args := []string{
		"-i", inventory,
		"-u", "dstjohn",
		"-e", "ansible_become_pass=DUMMY_MARIADB_PWD_SET_VIA_VAULT",
		"-e", "ansible_ssh_pass=DUMMY_MARIADB_PWD_SET_VIA_VAULT",
		"--become",
		playbookPath,
		"-e", string(varsJSON),
	}

	// Set environment to avoid SSH key overload
	sshArgs := "ANSIBLE_SSH_ARGS=-o PubkeyAuthentication=no -o StrictHostKeyChecking=no"

	logStep("Running ansible-playbook %s for role '%s' on hosts: %s",
		playbookPath, role, strings.Join(hosts, ", "))

	cmd := exec.Command("ansible-playbook", args...)
	cmd.Env = append(os.Environ(), sshArgs)
	cmd.Stdout = os.Stdout
	cmd.Stderr = os.Stderr

	if err := cmd.Run(); err != nil {
		return fmt.Errorf("ansible-playbook failed for role %s: %w", role, err)
	}

	return nil
}

// runAnsiblePlaybook runs a specific playbook file with extra vars.
func runAnsiblePlaybook(playbookPath string, hosts []string, extraVars map[string]interface{}) error {
	if len(hosts) == 0 {
		return fmt.Errorf("no hosts provided for playbook %s", playbookPath)
	}

	inventory := strings.Join(hosts, ",") + ","

	args := []string{
		"-i", inventory,
		playbookPath,
	}

	if extraVars != nil {
		varsJSON, err := json.Marshal(extraVars)
		if err != nil {
			return fmt.Errorf("marshaling extra vars: %w", err)
		}
		args = append(args, "-e", string(varsJSON))
	}

	logStep("Running ansible-playbook %s on hosts: %s", playbookPath, strings.Join(hosts, ", "))

	cmd := exec.Command("ansible-playbook", args...)
	cmd.Stdout = os.Stdout
	cmd.Stderr = os.Stderr

	if err := cmd.Run(); err != nil {
		return fmt.Errorf("ansible-playbook %s failed: %w", playbookPath, err)
	}

	return nil
}

// findPlaybook searches for site.yml in standard locations.
func findPlaybook() string {
	// Check environment override first
	if p := os.Getenv("ANSIBLE_PLAYBOOK"); p != "" {
		if _, err := os.Stat(p); err == nil {
			return p
		}
	}

	// Check common locations relative to binary or working directory
	candidates := []string{
		"site.yml",
		"ansible/site.yml",
		"../ansible/site.yml",
		"../../ansible/site.yml",
	}

	for _, c := range candidates {
		if _, err := os.Stat(c); err == nil {
			return c
		}
	}

	return ""
}
