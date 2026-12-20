package main

import (
	"fmt"
)

// cmdDestroy tears down the entire cluster: drains nodes, resets kubeadm,
// destroys VMs, removes DNS records, and cleans up local artifacts.
func cmdDestroy(specPath string) error {
	spec, err := LoadSpec(specPath)
	if err != nil {
		return fmt.Errorf("loading spec: %w", err)
	}

	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	cpIP := spec.ControlPlane.IP

	logBanner("Destroying cluster: %s", spec.Name)
	logStep("This will destroy %d VMs (1 control plane + %d workers)",
		1+spec.Workers.Count, spec.Workers.Count)

	// --- Step 1: Drain all worker nodes ---
	logBanner("Step 1/5: Drain and remove worker nodes")
	for i := spec.Workers.Count - 1; i >= 0; i-- {
		name := spec.workerName(i)
		ip := spec.Workers.IPs[i]
		logStep("Draining %s (%s) ...", name, ip)

		// Cordon
		cordonCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s 'kubectl cordon %s' 2>/dev/null || true",
			cpIP, name,
		)
		_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cordonCmd)

		// Drain
		drainCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s "+
				"'kubectl drain %s --ignore-daemonsets --delete-emptydir-data --force --timeout=60s' 2>/dev/null || true",
			cpIP, name,
		)
		_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, drainCmd)

		// Delete from K8s
		deleteCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s 'kubectl delete node %s' 2>/dev/null || true",
			cpIP, name,
		)
		_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, deleteCmd)
	}

	// --- Step 2: kubeadm reset on all nodes ---
	logBanner("Step 2/5: Reset kubeadm on all nodes")

	// Reset workers first
	for i := 0; i < spec.Workers.Count; i++ {
		ip := spec.Workers.IPs[i]
		name := spec.workerName(i)
		logStep("Resetting kubeadm on %s (%s) ...", name, ip)

		resetCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s 'kubeadm reset -f && rm -rf /etc/kubernetes /var/lib/kubelet /var/lib/etcd' 2>/dev/null || true",
			ip,
		)
		_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, resetCmd)
	}

	// Reset control plane
	logStep("Resetting kubeadm on control plane %s (%s) ...", spec.ControlPlane.Name, cpIP)
	resetCPCmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'kubeadm reset -f && rm -rf /etc/kubernetes /var/lib/kubelet /var/lib/etcd /root/.kube' 2>/dev/null || true",
		cpIP,
	)
	_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, resetCPCmd)

	// --- Step 3: Destroy VMs via hypervisor agent ---
	logBanner("Step 3/5: Destroy VMs")

	// Destroy workers
	for i := 0; i < spec.Workers.Count; i++ {
		name := spec.workerName(i)
		logStep("Destroying VM %s ...", name)

		destroyCmd := fmt.Sprintf(
			"virsh destroy %s 2>/dev/null; virsh undefine %s --remove-all-storage 2>/dev/null; echo DONE",
			name, name,
		)
		_, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, destroyCmd)
		if err != nil {
			logStep("  WARNING: Error destroying %s: %v (may already be gone)", name, err)
		}
	}

	// Destroy control plane
	logStep("Destroying VM %s ...", spec.ControlPlane.Name)
	destroyCPCmd := fmt.Sprintf(
		"virsh destroy %s 2>/dev/null; virsh undefine %s --remove-all-storage 2>/dev/null; echo DONE",
		spec.ControlPlane.Name, spec.ControlPlane.Name,
	)
	_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, destroyCPCmd)
	if err != nil {
		logStep("  WARNING: Error destroying %s: %v (may already be gone)",
			spec.ControlPlane.Name, err)
	}

	// --- Step 4: Remove DNS records ---
	if spec.Options.DNSRegister && spec.DNSDomain != "" {
		logBanner("Step 4/5: Remove DNS records")
		removeDNSRecords(spec)
	} else {
		logBanner("Step 4/5: Remove DNS records (skipped)")
	}

	// --- Step 5: Clean up local artifacts ---
	logBanner("Step 5/5: Clean up local artifacts")
	kubeconfigFile := fmt.Sprintf("%s-kubeconfig.yml", spec.Name)
	logStep("Removing local kubeconfig: %s", kubeconfigFile)
	removeFile(kubeconfigFile)

	logBanner("Cluster %s destroyed", spec.Name)
	return nil
}

// removeDNSRecords removes all DNS A records for the cluster nodes.
func removeDNSRecords(spec *ClusterSpec) {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)

	// Remove control plane record
	cpFQDN := fmt.Sprintf("%s.%s", spec.ControlPlane.Name, spec.DNSDomain)
	logStep("Removing DNS: %s", cpFQDN)
	dnsCmd := fmt.Sprintf(
		"nsupdate -v <<DNSEOF\nserver 127.0.0.1\nzone %s\n"+
			"update delete %s A\nsend\nDNSEOF",
		spec.DNSDomain, cpFQDN,
	)
	_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, dnsCmd)

	// Remove worker records
	for i := 0; i < spec.Workers.Count; i++ {
		name := spec.workerName(i)
		fqdn := fmt.Sprintf("%s.%s", name, spec.DNSDomain)
		logStep("Removing DNS: %s", fqdn)
		wDNSCmd := fmt.Sprintf(
			"nsupdate -v <<DNSEOF\nserver 127.0.0.1\nzone %s\n"+
				"update delete %s A\nsend\nDNSEOF",
			spec.DNSDomain, fqdn,
		)
		_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, wDNSCmd)
	}
}
