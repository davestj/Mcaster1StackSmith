package main

import (
	"fmt"
	"strings"
)

// cmdScale adjusts the number of worker nodes in an existing cluster.
// If newCount > current, new workers are created and joined.
// If newCount < current, excess workers are drained, removed, and destroyed.
func cmdScale(specPath string, newCount int) error {
	spec, err := LoadSpec(specPath)
	if err != nil {
		return fmt.Errorf("loading spec: %w", err)
	}

	currentCount := spec.Workers.Count
	logBanner("Scaling cluster %s: %d -> %d workers", spec.Name, currentCount, newCount)

	if newCount < 0 {
		return fmt.Errorf("worker count must be >= 0, got %d", newCount)
	}

	if newCount == currentCount {
		logStep("Cluster already has %d workers, nothing to do", currentCount)
		return nil
	}

	if newCount > currentCount {
		return scaleUp(spec, currentCount, newCount)
	}
	return scaleDown(spec, currentCount, newCount)
}

// scaleUp adds new worker nodes from currentCount to newCount.
func scaleUp(spec *ClusterSpec, currentCount, newCount int) error {
	// Validate we have enough IPs defined
	if len(spec.Workers.IPs) < newCount {
		return fmt.Errorf("spec defines %d worker IPs but need %d; add more IPs to spec file",
			len(spec.Workers.IPs), newCount)
	}

	logStep("Adding %d worker(s) ...", newCount-currentCount)

	// Create new VMs
	for i := currentCount; i < newCount; i++ {
		if err := createWorkerVM(spec, i); err != nil {
			return fmt.Errorf("creating worker VM %d: %w", i+1, err)
		}
	}

	// Wait for SSH on new nodes
	newIPs := spec.Workers.IPs[currentCount:newCount]
	if err := waitForSSH(newIPs, spec); err != nil {
		return fmt.Errorf("waiting for SSH on new workers: %w", err)
	}

	// Provision new nodes via Ansible
	logStep("Provisioning new workers via Ansible ...")
	if err := runAnsible("k8s-node", newIPs, spec); err != nil {
		return fmt.Errorf("ansible provisioning of new workers: %w", err)
	}

	// Get join token
	joinToken, err := getJoinToken(spec)
	if err != nil {
		return fmt.Errorf("getting join token: %w", err)
	}

	// Join new workers
	for i := currentCount; i < newCount; i++ {
		ip := spec.Workers.IPs[i]
		name := spec.workerName(i)
		logStep("Joining %s (%s) ...", name, ip)
		if err := kubeadmJoin(ip, joinToken, spec); err != nil {
			return fmt.Errorf("joining worker %s: %w", name, err)
		}
	}

	// Deploy k8s-agent to new workers
	if spec.Options.AgentInstall {
		logStep("Deploying k8s-agent to new workers ...")
		if err := deployK8sAgent(newIPs, spec); err != nil {
			return fmt.Errorf("deploying k8s-agent: %w", err)
		}
	}

	// Register DNS for new workers
	if spec.Options.DNSRegister && spec.DNSDomain != "" {
		hvPort := fmt.Sprintf("%d", spec.AgentPort)
		for i := currentCount; i < newCount; i++ {
			name := spec.workerName(i)
			ip := spec.Workers.IPs[i]
			fqdn := fmt.Sprintf("%s.%s", name, spec.DNSDomain)
			logStep("Registering DNS: %s -> %s", fqdn, ip)
			dnsCmd := fmt.Sprintf(
				"nsupdate -v <<DNSEOF\nserver 127.0.0.1\nzone %s\n"+
					"update delete %s A\nupdate add %s 3600 A %s\nsend\nDNSEOF",
				spec.DNSDomain, fqdn, fqdn, ip,
			)
			_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, dnsCmd)
		}
	}

	logBanner("Scale up complete: %d -> %d workers", currentCount, newCount)
	return nil
}

// scaleDown removes worker nodes from currentCount down to newCount.
func scaleDown(spec *ClusterSpec, currentCount, newCount int) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	cpIP := spec.ControlPlane.IP

	logStep("Removing %d worker(s) ...", currentCount-newCount)

	// Remove workers in reverse order (highest index first)
	for i := currentCount - 1; i >= newCount; i-- {
		name := spec.workerName(i)
		ip := spec.Workers.IPs[i]

		logStep("Draining and removing %s (%s) ...", name, ip)

		// Cordon the node
		cordonCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s 'kubectl cordon %s'",
			cpIP, name,
		)
		_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cordonCmd)

		// Drain the node
		drainCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s "+
				"'kubectl drain %s --ignore-daemonsets --delete-emptydir-data --force --timeout=120s'",
			cpIP, name,
		)
		_, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, drainCmd)
		if err != nil {
			logStep("  WARNING: drain of %s had errors: %v (continuing)", name, err)
		}

		// Delete the node from K8s
		deleteCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s 'kubectl delete node %s'",
			cpIP, name,
		)
		_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, deleteCmd)

		// kubeadm reset on the worker
		resetCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s 'kubeadm reset -f'",
			ip,
		)
		_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, resetCmd)

		// Destroy the VM
		logStep("Destroying VM %s ...", name)
		destroyCmd := fmt.Sprintf(
			"virsh destroy %s 2>/dev/null; virsh undefine %s --remove-all-storage 2>/dev/null; echo DONE",
			name, name,
		)
		_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, destroyCmd)
		if err != nil {
			logStep("  WARNING: VM destroy had errors: %v", err)
		}

		// Remove DNS record
		if spec.Options.DNSRegister && spec.DNSDomain != "" {
			fqdn := fmt.Sprintf("%s.%s", name, spec.DNSDomain)
			dnsCmd := fmt.Sprintf(
				"nsupdate -v <<DNSEOF\nserver 127.0.0.1\nzone %s\n"+
					"update delete %s A\nsend\nDNSEOF",
				spec.DNSDomain, fqdn,
			)
			_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, dnsCmd)
		}

		logStep("  %s removed", name)
	}

	// Verify remaining nodes
	verifyCmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'kubectl get nodes -o wide'",
		cpIP,
	)
	output, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, verifyCmd)
	if err == nil {
		fmt.Println(output)
	}

	// Check remaining count
	countCmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'kubectl get nodes --no-headers | wc -l'",
		cpIP,
	)
	output, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, countCmd)
	if err == nil {
		var nodeCount int
		fmt.Sscanf(strings.TrimSpace(output), "%d", &nodeCount)
		expected := 1 + newCount
		if nodeCount != expected {
			logStep("WARNING: Expected %d nodes but found %d", expected, nodeCount)
		} else {
			logStep("Cluster now has %d nodes (1 control plane + %d workers)", nodeCount, newCount)
		}
	}

	logBanner("Scale down complete: %d -> %d workers", currentCount, newCount)
	return nil
}
