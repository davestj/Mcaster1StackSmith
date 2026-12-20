package main

import (
	"fmt"
	"strings"
	"time"
)

// cmdUpgrade performs a rolling upgrade of the K8s cluster to a target version.
// Order: control plane first, then each worker (cordon -> drain -> upgrade -> uncordon).
func cmdUpgrade(specPath string, targetVersion string) error {
	spec, err := LoadSpec(specPath)
	if err != nil {
		return fmt.Errorf("loading spec: %w", err)
	}

	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	cpIP := spec.ControlPlane.IP

	logBanner("Upgrading cluster %s: %s -> %s", spec.Name, spec.K8sVersion, targetVersion)

	// --- Step 1: Verify current cluster state ---
	logStep("Verifying current cluster state ...")
	verifyCmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'kubectl get nodes -o wide'",
		cpIP,
	)
	output, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, verifyCmd)
	if err != nil {
		return fmt.Errorf("could not verify cluster state: %w", err)
	}
	fmt.Println(output)

	// --- Step 2: Upgrade control plane ---
	logBanner("Upgrading control plane: %s (%s)", spec.ControlPlane.Name, cpIP)

	if err := upgradeNode(spec, cpIP, spec.ControlPlane.Name, targetVersion, true); err != nil {
		return fmt.Errorf("upgrading control plane: %w", err)
	}
	logStep("Control plane upgraded successfully")

	// --- Step 3: Upgrade each worker (rolling) ---
	for i := 0; i < spec.Workers.Count; i++ {
		name := spec.workerName(i)
		ip := spec.Workers.IPs[i]

		logBanner("Upgrading worker %d/%d: %s (%s)", i+1, spec.Workers.Count, name, ip)

		// Cordon
		logStep("Cordoning %s ...", name)
		cordonCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s 'kubectl cordon %s'",
			cpIP, name,
		)
		_, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cordonCmd)
		if err != nil {
			return fmt.Errorf("cordoning %s: %w", name, err)
		}

		// Drain
		logStep("Draining %s ...", name)
		drainCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s "+
				"'kubectl drain %s --ignore-daemonsets --delete-emptydir-data --force --timeout=300s'",
			cpIP, name,
		)
		_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, drainCmd)
		if err != nil {
			return fmt.Errorf("draining %s: %w", name, err)
		}

		// Upgrade the worker
		if err := upgradeNode(spec, ip, name, targetVersion, false); err != nil {
			return fmt.Errorf("upgrading worker %s: %w", name, err)
		}

		// Uncordon
		logStep("Uncordoning %s ...", name)
		uncordonCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s 'kubectl uncordon %s'",
			cpIP, name,
		)
		_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, uncordonCmd)
		if err != nil {
			return fmt.Errorf("uncordoning %s: %w", name, err)
		}

		// Wait for the node to become Ready
		logStep("Waiting for %s to become Ready ...", name)
		if err := waitForNodeReady(spec, name, 3*time.Minute); err != nil {
			logStep("WARNING: %s may not be Ready yet: %v", name, err)
		}

		logStep("Worker %s upgraded successfully", name)
	}

	// --- Step 4: Verify final state ---
	logBanner("Post-upgrade verification")
	output, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, verifyCmd)
	if err != nil {
		logStep("WARNING: Could not verify final state: %v", err)
	} else {
		fmt.Println(output)
	}

	logBanner("Cluster %s upgraded to %s", spec.Name, targetVersion)
	return nil
}

// upgradeNode performs the kubeadm upgrade on a single node.
// For control plane: kubeadm upgrade apply
// For workers: kubeadm upgrade node
func upgradeNode(spec *ClusterSpec, nodeIP, nodeName, targetVersion string, isControlPlane bool) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)

	// Step 1: Update kubeadm package
	logStep("Updating kubeadm on %s ...", nodeName)
	updateCmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s "+
			"'apt-get update -qq && apt-get install -y -qq kubeadm=%s-* 2>/dev/null || "+
			"yum install -y kubeadm-%s 2>/dev/null || true'",
		nodeIP, targetVersion, targetVersion,
	)
	_, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, updateCmd)
	if err != nil {
		return fmt.Errorf("updating kubeadm on %s: %w", nodeName, err)
	}

	// Step 2: Run kubeadm upgrade
	if isControlPlane {
		logStep("Running kubeadm upgrade apply on %s ...", nodeName)
		upgradeCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s "+
				"'kubeadm upgrade apply v%s --yes'",
			nodeIP, targetVersion,
		)
		_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, upgradeCmd)
		if err != nil {
			return fmt.Errorf("kubeadm upgrade apply on %s: %w", nodeName, err)
		}
	} else {
		logStep("Running kubeadm upgrade node on %s ...", nodeName)
		upgradeCmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s "+
				"'kubeadm upgrade node'",
			nodeIP,
		)
		_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, upgradeCmd)
		if err != nil {
			return fmt.Errorf("kubeadm upgrade node on %s: %w", nodeName, err)
		}
	}

	// Step 3: Update kubelet and kubectl
	logStep("Updating kubelet and kubectl on %s ...", nodeName)
	kubeletCmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s "+
			"'apt-get install -y -qq kubelet=%s-* kubectl=%s-* 2>/dev/null || "+
			"yum install -y kubelet-%s kubectl-%s 2>/dev/null || true'",
		nodeIP, targetVersion, targetVersion, targetVersion, targetVersion,
	)
	_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, kubeletCmd)
	if err != nil {
		return fmt.Errorf("updating kubelet on %s: %w", nodeName, err)
	}

	// Step 4: Restart kubelet
	logStep("Restarting kubelet on %s ...", nodeName)
	restartCmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s "+
			"'systemctl daemon-reload && systemctl restart kubelet'",
		nodeIP,
	)
	_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, restartCmd)
	if err != nil {
		return fmt.Errorf("restarting kubelet on %s: %w", nodeName, err)
	}

	return nil
}

// waitForNodeReady polls kubectl until a node shows Ready status.
func waitForNodeReady(spec *ClusterSpec, nodeName string, timeout time.Duration) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	cpIP := spec.ControlPlane.IP
	deadline := time.Now().Add(timeout)
	interval := 10 * time.Second

	for time.Now().Before(deadline) {
		cmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s "+
				"'kubectl get node %s --no-headers | awk \"{print \\$2}\"'",
			cpIP, nodeName,
		)
		output, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cmd)
		if err == nil && strings.Contains(strings.TrimSpace(output), "Ready") &&
			!strings.Contains(strings.TrimSpace(output), "NotReady") {
			return nil
		}
		time.Sleep(interval)
	}

	return fmt.Errorf("node %s did not become Ready within %v", nodeName, timeout)
}
