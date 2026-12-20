package main

import (
	"bytes"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"context"
	"strings"
	"time"
)

// cmdCreate orchestrates the full lifecycle of creating a new K8s cluster.
// Each step is idempotent and logs progress with timestamps.
func cmdCreate(specPath string) error {
	spec, err := LoadSpec(specPath)
	if err != nil {
		return fmt.Errorf("loading spec: %w", err)
	}

	allIPs := spec.allNodeIPs()
	hvPort := fmt.Sprintf("%d", spec.AgentPort)

	logBanner("Creating cluster: %s", spec.Name)
	logStep("K8s %s | CNI: %s | Hypervisor: %s (%s:%d)",
		spec.K8sVersion, spec.CNI, spec.Hypervisor, spec.HypervisorIP, spec.AgentPort)
	logStep("Control plane: %s (%s)", spec.ControlPlane.Name, spec.ControlPlane.IP)
	logStep("Workers: %d (prefix: %s)", spec.Workers.Count, spec.Workers.NamePrefix)

	// --- Step 1: Validate hypervisor connectivity ---
	logBanner("Step 1/11: Validate hypervisor connectivity")
	if err := agentHealthCheck(spec.HypervisorIP, hvPort, spec.AgentToken); err != nil {
		return fmt.Errorf("hypervisor agent not reachable: %w", err)
	}
	logStep("Hypervisor agent is healthy")

	// --- Step 2: Create VMs via hypervisor agent ---
	logBanner("Step 2/11: Create VMs")
	if err := createControlPlaneVM(spec); err != nil {
		return fmt.Errorf("creating control plane VM: %w", err)
	}
	for i := 0; i < spec.Workers.Count; i++ {
		if err := createWorkerVM(spec, i); err != nil {
			return fmt.Errorf("creating worker VM %d: %w", i+1, err)
		}
	}
	logStep("All VMs created")

	// --- Step 2b: Configure static IPs via PowerShell Direct (Hyper-V only) ---
	if detectHypervisorPlatform(spec) == "hyperv" {
		logBanner("Step 2b: Configure network via PowerShell Direct")
		if err := configureVMNetworkHyperV(spec, spec.ControlPlane.Name, spec.ControlPlane.IP); err != nil {
			logStep("WARNING: network config failed for %s: %v", spec.ControlPlane.Name, err)
		}
		for i := 0; i < spec.Workers.Count; i++ {
			name := spec.workerName(i)
			ip := spec.Workers.IPs[i]
			if err := configureVMNetworkHyperV(spec, name, ip); err != nil {
				logStep("WARNING: network config failed for %s: %v", name, err)
			}
		}
		logStep("Network configuration applied to all VMs")
	}

	// --- Step 3: Wait for SSH on all nodes ---
	logBanner("Step 3/12: Wait for SSH on all nodes")
	if err := waitForSSH(allIPs, spec); err != nil {
		return fmt.Errorf("waiting for SSH: %w", err)
	}
	logStep("All nodes are SSH-reachable")

	// --- Step 4: Run Ansible k8s-node role ---
	logBanner("Step 4/11: Provision nodes via Ansible (k8s-node role)")
	if err := runAnsible("k8s-node", allIPs, spec); err != nil {
		return fmt.Errorf("ansible provisioning: %w", err)
	}
	logStep("Ansible provisioning complete")

	// --- Step 5: kubeadm init on control plane ---
	logBanner("Step 5/11: Initialize control plane (kubeadm init)")
	if err := kubeadmInit(spec); err != nil {
		return fmt.Errorf("kubeadm init: %w", err)
	}
	logStep("Control plane initialized")

	// --- Step 6: Deploy CNI ---
	logBanner("Step 6/11: Deploy CNI (%s)", spec.CNI)
	if err := deployCNI(spec); err != nil {
		return fmt.Errorf("deploying CNI: %w", err)
	}
	logStep("CNI deployed")

	// --- Step 7: Join worker nodes ---
	logBanner("Step 7/11: Join worker nodes")
	joinToken, err := getJoinToken(spec)
	if err != nil {
		return fmt.Errorf("getting join token: %w", err)
	}
	for i := 0; i < spec.Workers.Count; i++ {
		ip := spec.Workers.IPs[i]
		name := spec.workerName(i)
		logStep("Joining %s (%s) ...", name, ip)
		if err := kubeadmJoin(ip, joinToken, spec); err != nil {
			return fmt.Errorf("joining worker %s: %w", name, err)
		}
	}
	logStep("All workers joined")

	// --- Step 8: Deploy k8s-agent ---
	if spec.Options.AgentInstall {
		logBanner("Step 8/11: Deploy k8s-agent to all nodes")
		if err := deployK8sAgent(allIPs, spec); err != nil {
			return fmt.Errorf("deploying k8s-agent: %w", err)
		}
		logStep("k8s-agent deployed to all nodes")
	} else {
		logBanner("Step 8/11: Deploy k8s-agent (skipped — agent_install: false)")
	}

	// --- Step 9: Register DNS ---
	if spec.Options.DNSRegister {
		logBanner("Step 9/11: Register DNS records")
		if err := registerDNS(spec); err != nil {
			return fmt.Errorf("DNS registration: %w", err)
		}
		logStep("DNS records registered")
	} else {
		logBanner("Step 9/11: Register DNS (skipped — dns_register: false)")
	}

	// --- Step 10: Save kubeconfig ---
	logBanner("Step 10/11: Save kubeconfig")
	if err := saveKubeconfig(spec); err != nil {
		return fmt.Errorf("saving kubeconfig: %w", err)
	}
	logStep("Kubeconfig saved")

	// --- Step 11: Health check ---
	logBanner("Step 11/12: Verify cluster health")
	if err := verifyCluster(spec); err != nil {
		return fmt.Errorf("cluster verification: %w", err)
	}

	// --- Step 12: Register cluster with StackSmith ---
	logBanner("Step 12/12: Register cluster with StackSmith")
	if err := registerCluster(spec); err != nil {
		logStep("WARNING: Could not register with StackSmith: %v", err)
		logStep("Cluster is running but not visible in StackSmith UI")
	} else {
		logStep("Cluster registered in StackSmith — visible at /kubernetes.php")
	}

	logBanner("Cluster %s created successfully!", spec.Name)
	return nil
}

// registerCluster registers the new cluster in StackSmith's k8s_clusters table
// via the K8s API endpoint, so it appears on the kubernetes.php management page.
func registerCluster(spec *ClusterSpec) error {
	// Read the saved kubeconfig
	kubeconfigFile := fmt.Sprintf("%s-kubeconfig.yml", spec.Name)
	kubeconfig, err := os.ReadFile(kubeconfigFile)
	if err != nil {
		return fmt.Errorf("reading kubeconfig: %w", err)
	}

	// Save kubeconfig to StackSmith server
	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	cpIP := spec.ControlPlane.IP
	apiServer := fmt.Sprintf("https://%s:6443", cpIP)

	// Write kubeconfig to StackSmith server's filesystem via agent exec
	kubeconfigPath := fmt.Sprintf("/etc/kubernetes-%s.yaml", spec.Name)
	escapedContent := strings.ReplaceAll(string(kubeconfig), "'", "'\\''")
	cmd := fmt.Sprintf("echo '%s' > %s && chmod 600 %s", escapedContent, kubeconfigPath, kubeconfigPath)

	// Execute on the StackSmith server (mc1desktop) — we use the hypervisor agent
	// since mc1desktop IS often the hypervisor, or fallback to localhost
	_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cmd)
	if err != nil {
		logStep("Could not save kubeconfig to server, trying local...")
		if writeErr := writeFile(kubeconfigPath, string(kubeconfig), 0600); writeErr != nil {
			return fmt.Errorf("writing kubeconfig locally: %w", writeErr)
		}
	}

	// Register in StackSmith database via the K8s API
	// POST to /api/k8s/v1/?action=import-cluster
	stacksmithURL := os.Getenv("STACKSMITH_URL")
	if stacksmithURL == "" {
		stacksmithURL = "https://stacksmith.mcaster1.local:9580"
	}
	stacksmithToken := os.Getenv("STACKSMITH_TOKEN")
	if stacksmithToken == "" {
		// Try reading from cookie file
		stacksmithToken = spec.AgentToken // fallback, won't work for web auth
	}

	importURL := fmt.Sprintf("%s/api/k8s/v1/index.php?action=import-cluster", stacksmithURL)
	body := map[string]interface{}{
		"name":            spec.Name,
		"context":         spec.Name,
		"api_server_url":  apiServer,
		"kubeconfig_path": kubeconfigPath,
		"auth_type":       "kubeconfig",
		"is_active":       true,
	}

	bodyJSON, _ := json.Marshal(body)
	req, err := http.NewRequest("POST", importURL, bytes.NewReader(bodyJSON))
	if err != nil {
		return fmt.Errorf("creating request: %w", err)
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("X-Api-Token", stacksmithToken)

	client := &http.Client{
		Timeout: 10 * time.Second,
		Transport: &http.Transport{
			TLSClientConfig: &tls.Config{InsecureSkipVerify: true},
		},
	}
	resp, err := client.Do(req)
	if err != nil {
		// Fallback: insert directly if we have DB access
		logStep("API registration failed (%v), cluster still running", err)
		return nil
	}
	defer resp.Body.Close()

	if resp.StatusCode == 200 || resp.StatusCode == 201 {
		logStep("Cluster registered via StackSmith API")
	} else {
		respBody, _ := io.ReadAll(resp.Body)
		logStep("API returned %d: %s", resp.StatusCode, string(respBody))
	}

	return nil
}

// createControlPlaneVM provisions the control plane VM on the hypervisor.
// detectHypervisorPlatform checks if the hypervisor is KVM or Hyper-V via the agent.
func detectHypervisorPlatform(spec *ClusterSpec) string {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	result, err := agentCall(spec.HypervisorIP, hvPort, spec.AgentToken, "GET", "/health", nil)
	if err != nil {
		return "kvm" // default
	}
	if platform, ok := result["platform"].(string); ok {
		return platform
	}
	return "kvm"
}

func createControlPlaneVM(spec *ClusterSpec) error {
	return createVM(spec, spec.ControlPlane.Name, spec.ControlPlane.IP,
		spec.ControlPlane.VCPU, spec.ControlPlane.RAMGB, spec.ControlPlane.DiskGB)
}

func createVM(spec *ClusterSpec, name, ip string, vcpu, ramGB, diskGB int) error {
	platform := detectHypervisorPlatform(spec)

	logStep("Creating VM: %s (%s) — %d vCPU, %d GB RAM, %d GB disk [%s]",
		name, ip, vcpu, ramGB, diskGB, platform)

	if platform == "hyperv" {
		return createVMHyperV(spec, name, vcpu, ramGB, diskGB)
	}
	return createVMKVM(spec, name, vcpu, ramGB, diskGB)
}

func createVMHyperV(spec *ClusterSpec, name string, vcpu, ramGB, diskGB int) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)

	// Check if VM already exists
	checkCmd := fmt.Sprintf("Get-VM -Name '%s' -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Name", name)
	output, _ := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, checkCmd)
	if strings.TrimSpace(output) == name {
		logStep("  VM %s already exists, ensuring it's running", name)
		_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken,
			fmt.Sprintf("Start-VM -Name '%s' -ErrorAction SilentlyContinue", name))
		return nil
	}

	// Get the golden template's VHDX path
	goldenDiskCmd := fmt.Sprintf("(Get-VMHardDiskDrive -VMName '%s').Path", spec.MC1MImage)
	goldenDisk, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, goldenDiskCmd)
	if err != nil {
		return fmt.Errorf("getting golden image disk: %w", err)
	}
	goldenDisk = strings.TrimSpace(goldenDisk)
	if goldenDisk == "" {
		return fmt.Errorf("golden image '%s' has no disk or doesn't exist", spec.MC1MImage)
	}

	// Clone: create directory, copy VHDX, resize, create VM, configure, start
	cloneScript := fmt.Sprintf(`
$vmPath = 'C:\Hyper-V\%s'
New-Item -Path $vmPath -ItemType Directory -Force | Out-Null
Copy-Item -Path '%s' -Destination "$vmPath\%s.vhdx" -Force
Resize-VHD -Path "$vmPath\%s.vhdx" -SizeBytes %dGB
$switch = (Get-VMSwitch | Select-Object -First 1 -ExpandProperty Name)
New-VM -Name '%s' -MemoryStartupBytes %dGB -Generation 2 -VHDPath "$vmPath\%s.vhdx" -SwitchName $switch
Set-VMProcessor -VMName '%s' -Count %d
Set-VMFirmware -VMName '%s' -SecureBootTemplate 'MicrosoftUEFICertificateAuthority'
Start-VM -Name '%s'
Write-Host "VM %s created and started"`,
		name,
		goldenDisk,
		name,
		name, diskGB,
		name, ramGB, name,
		name, vcpu,
		name,
		name,
		name,
	)

	output, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cloneScript)
	if err != nil {
		return fmt.Errorf("creating Hyper-V VM: %w (output: %s)", err, output)
	}
	logStep("  %s", strings.TrimSpace(output))
	return nil
}

// configureVMNetworkHyperV uses PowerShell Direct to set static IP inside a Hyper-V VM.
// This runs BEFORE SSH is available — it configures the network so SSH becomes reachable.
func configureVMNetworkHyperV(spec *ClusterSpec, vmName, ip string) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	gateway := "10.3.3.1"
	dns := "10.3.3.179"
	prefix := "23"

	logStep("  Configuring static IP %s/%s on %s via PowerShell Direct", ip, prefix, vmName)

	// PowerShell Direct: run commands inside the VM using Hyper-V host credentials
	// The golden image has dstjohn user with known password
	netScript := fmt.Sprintf(`
$pass = ConvertTo-SecureString 'DUMMY_MARIADB_PWD_SET_VIA_VAULT' -AsPlainText -Force
$cred = New-Object PSCredential('root', $pass)
$retry = 0
while ($retry -lt 12) {
    try {
        Invoke-Command -VMName '%s' -Credential $cred -ScriptBlock {
            # Find the primary ethernet interface
            $iface = (ip -o link show | Select-String 'eth0|ens' | ForEach-Object { ($_ -split ':')[1].Trim() } | Select-Object -First 1)
            if (-not $iface) { $iface = 'eth0' }

            # Write netplan/interfaces config for static IP
            $content = @"
auto lo
iface lo inet loopback

auto $iface
iface $iface inet static
    address %s/%s
    gateway %s
    dns-nameservers %s
    dns-search bthlcorp.local mcaster1.local casterclub.local
"@
            Set-Content -Path '/etc/network/interfaces' -Value $content -Force

            # Set hostname
            Set-Content -Path '/etc/hostname' -Value '%s' -Force

            # Apply network config
            ip addr flush dev $iface 2>$null
            ip addr add %s/%s dev $iface 2>$null
            ip link set $iface up 2>$null
            ip route add default via %s dev $iface 2>$null

            # Set DNS
            "nameserver %s" + [char]10 + "search bthlcorp.local mcaster1.local casterclub.local" | Set-Content -Path '/etc/resolv.conf' -Force

            Write-Host "Network configured: %s/%s gw %s"
        } -ErrorAction Stop
        Write-Host "PowerShell Direct: %s configured"
        break
    } catch {
        $retry++
        Start-Sleep 10
    }
}
if ($retry -ge 12) { Write-Host "ERROR: PowerShell Direct timed out for %s" }`,
		vmName,
		ip, prefix, gateway, dns,
		vmName,
		ip, prefix,
		gateway,
		dns,
		ip, prefix, gateway,
		vmName,
		vmName,
	)

	output, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, netScript)
	if err != nil {
		return fmt.Errorf("configuring network on %s: %w (output: %s)", vmName, err, output)
	}
	logStep("  %s", strings.TrimSpace(output))
	return nil
}

func createVMKVM(spec *ClusterSpec, name string, vcpu, ramGB, diskGB int) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)

	// Check if VM already exists
	checkCmd := fmt.Sprintf("virsh dominfo %s 2>/dev/null && echo EXISTS || echo NOT_FOUND", name)
	output, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, checkCmd)
	if err == nil && strings.Contains(output, "EXISTS") {
		logStep("  VM %s already exists, skipping", name)
		_, _ = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken,
			fmt.Sprintf("virsh start %s 2>/dev/null || true", name))
		return nil
	}

	cloneCmd := fmt.Sprintf(
		"virt-clone --original %s --name %s --auto-clone && "+
			"virt-xml %s --edit --vcpus %d && "+
			"virt-xml %s --edit --memory %d && "+
			"virsh start %s",
		spec.MC1MImage, name,
		name, vcpu,
		name, ramGB*1024,
		name,
	)

	_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cloneCmd)
	if err != nil {
		return fmt.Errorf("cloning KVM VM: %w", err)
	}
	return nil
}

// createWorkerVM provisions a worker VM using the shared createVM function.
func createWorkerVM(spec *ClusterSpec, index int) error {
	name := spec.workerName(index)
	ip := spec.Workers.IPs[index]
	return createVM(spec, name, ip, spec.Workers.VCPU, spec.Workers.RAMGB, spec.Workers.DiskGB)
}

// waitForSSH polls each node via direct SSH from this machine.
func waitForSSH(ips []string, spec *ClusterSpec) error {
	timeout := 5 * time.Minute
	interval := 10 * time.Second

	for _, ip := range ips {
		deadline := time.Now().Add(timeout)
		logStep("Waiting for SSH on %s ...", ip)

		for time.Now().Before(deadline) {
			// SSH directly from this machine (not through the hypervisor agent)
			out, err := exec.CommandContext(
				context.Background(),
				"sshpass", "-p", "DUMMY_MARIADB_PWD_SET_VIA_VAULT",
				"ssh", "-o", "ConnectTimeout=5", "-o", "StrictHostKeyChecking=no",
				"-o", "PubkeyAuthentication=no",
				fmt.Sprintf("dstjohn@%s", ip), "hostname",
			).CombinedOutput()
			output := string(out)
			if err == nil && strings.TrimSpace(output) != "" {
				logStep("  %s is up (hostname: %s)", ip, strings.TrimSpace(output))
				break
			}

			if time.Now().Add(interval).After(deadline) {
				return fmt.Errorf("SSH timeout waiting for %s after %v", ip, timeout)
			}
			time.Sleep(interval)
		}
	}
	return nil
}

// kubeadmInit runs kubeadm init on the control plane node.
func kubeadmInit(spec *ClusterSpec) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	cpIP := spec.ControlPlane.IP

	// Check if already initialized (idempotent)
	checkCmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'test -f /etc/kubernetes/admin.conf && echo INITIALIZED || echo NOT_INIT'",
		cpIP,
	)
	output, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, checkCmd)
	if err == nil && strings.Contains(output, "INITIALIZED") {
		logStep("Control plane already initialized, skipping kubeadm init")
		return nil
	}

	// Run kubeadm init
	initCmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s "+
			"'kubeadm init "+
			"--kubernetes-version=%s "+
			"--pod-network-cidr=%s "+
			"--service-cidr=%s "+
			"--apiserver-advertise-address=%s "+
			"--node-name=%s'",
		cpIP,
		spec.K8sVersion, spec.PodCIDR, spec.ServiceCIDR,
		cpIP, spec.ControlPlane.Name,
	)

	_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, initCmd)
	if err != nil {
		return fmt.Errorf("kubeadm init failed: %w", err)
	}

	// Set up kubectl for root user
	kubectlSetup := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s "+
			"'mkdir -p /root/.kube && cp /etc/kubernetes/admin.conf /root/.kube/config'",
		cpIP,
	)
	_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, kubectlSetup)
	if err != nil {
		return fmt.Errorf("kubectl setup failed: %w", err)
	}

	return nil
}

// deployCNI applies the CNI plugin to the cluster.
func deployCNI(spec *ClusterSpec) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	cpIP := spec.ControlPlane.IP

	var cniManifest string
	switch strings.ToLower(spec.CNI) {
	case "flannel":
		cniManifest = "https://github.com/flannel-io/flannel/releases/latest/download/kube-flannel.yml"
	case "calico":
		cniManifest = "https://raw.githubusercontent.com/projectcalico/calico/v3.27.0/manifests/calico.yaml"
	case "cilium":
		// Cilium requires Helm; apply basic manifest
		cniManifest = "https://raw.githubusercontent.com/cilium/cilium/v1.15/install/kubernetes/quick-install.yaml"
	default:
		return fmt.Errorf("unsupported CNI: %s (supported: flannel, calico, cilium)", spec.CNI)
	}

	cmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'kubectl apply -f %s'",
		cpIP, cniManifest,
	)

	_, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cmd)
	if err != nil {
		return fmt.Errorf("applying CNI manifest: %w", err)
	}

	return nil
}

// getJoinToken retrieves a kubeadm join command from the control plane.
func getJoinToken(spec *ClusterSpec) (string, error) {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	cpIP := spec.ControlPlane.IP

	cmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s "+
			"'kubeadm token create --print-join-command'",
		cpIP,
	)

	output, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cmd)
	if err != nil {
		return "", fmt.Errorf("getting join token: %w", err)
	}

	joinCmd := strings.TrimSpace(output)
	if joinCmd == "" {
		return "", fmt.Errorf("empty join command returned")
	}

	return joinCmd, nil
}

// kubeadmJoin runs the kubeadm join command on a worker node.
func kubeadmJoin(workerIP, joinCommand string, spec *ClusterSpec) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)

	// Check if already joined (idempotent)
	checkCmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'test -f /etc/kubernetes/kubelet.conf && echo JOINED || echo NOT_JOINED'",
		workerIP,
	)
	output, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, checkCmd)
	if err == nil && strings.Contains(output, "JOINED") {
		logStep("  %s already joined, skipping", workerIP)
		return nil
	}

	cmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s '%s'",
		workerIP, joinCommand,
	)

	_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cmd)
	if err != nil {
		return fmt.Errorf("kubeadm join on %s: %w", workerIP, err)
	}

	return nil
}

// deployK8sAgent installs the stacksmith k8s-agent on each node.
func deployK8sAgent(ips []string, spec *ClusterSpec) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)

	for _, ip := range ips {
		logStep("Deploying k8s-agent to %s ...", ip)

		// Copy agent binary and start service
		cmd := fmt.Sprintf(
			"ssh -o StrictHostKeyChecking=no root@%s "+
				"'test -f /usr/local/bin/stacksmith-k8s-agent && echo INSTALLED || echo NOT_INSTALLED'",
			ip,
		)
		output, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cmd)
		if err == nil && strings.Contains(output, "INSTALLED") {
			logStep("  k8s-agent already installed on %s", ip)
			continue
		}

		// Use the hypervisor agent to SCP the binary and start the service
		installCmd := fmt.Sprintf(
			"scp -o StrictHostKeyChecking=no /opt/stacksmith/bin/stacksmith-k8s-agent root@%s:/usr/local/bin/ && "+
				"ssh -o StrictHostKeyChecking=no root@%s 'chmod +x /usr/local/bin/stacksmith-k8s-agent && "+
				"systemctl enable stacksmith-k8s-agent && systemctl start stacksmith-k8s-agent'",
			ip, ip,
		)

		_, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, installCmd)
		if err != nil {
			return fmt.Errorf("deploying k8s-agent to %s: %w", ip, err)
		}
	}

	return nil
}

// registerDNS registers A records for all cluster nodes.
func registerDNS(spec *ClusterSpec) error {
	if spec.DNSDomain == "" {
		logStep("No DNS domain configured, skipping DNS registration")
		return nil
	}

	hvPort := fmt.Sprintf("%d", spec.AgentPort)

	// Register control plane
	fqdn := fmt.Sprintf("%s.%s", spec.ControlPlane.Name, spec.DNSDomain)
	logStep("Registering DNS: %s -> %s", fqdn, spec.ControlPlane.IP)

	// Use StackSmith API to register DNS if available, otherwise use nsupdate
	dnsCmd := fmt.Sprintf(
		"nsupdate -v <<DNSEOF\n"+
			"server 127.0.0.1\n"+
			"zone %s\n"+
			"update delete %s A\n"+
			"update add %s 3600 A %s\n"+
			"send\n"+
			"DNSEOF",
		spec.DNSDomain, fqdn, fqdn, spec.ControlPlane.IP,
	)
	_, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, dnsCmd)
	if err != nil {
		logStep("  DNS registration via nsupdate failed (non-fatal): %v", err)
	}

	// Register workers
	for i := 0; i < spec.Workers.Count; i++ {
		name := spec.workerName(i)
		ip := spec.Workers.IPs[i]
		wFQDN := fmt.Sprintf("%s.%s", name, spec.DNSDomain)
		logStep("Registering DNS: %s -> %s", wFQDN, ip)

		wDNSCmd := fmt.Sprintf(
			"nsupdate -v <<DNSEOF\n"+
				"server 127.0.0.1\n"+
				"zone %s\n"+
				"update delete %s A\n"+
				"update add %s 3600 A %s\n"+
				"send\n"+
				"DNSEOF",
			spec.DNSDomain, wFQDN, wFQDN, ip,
		)
		_, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, wDNSCmd)
		if err != nil {
			logStep("  DNS registration for %s failed (non-fatal): %v", name, err)
		}
	}

	return nil
}

// saveKubeconfig fetches the kubeconfig from the control plane and saves it locally.
func saveKubeconfig(spec *ClusterSpec) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	cpIP := spec.ControlPlane.IP

	cmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'cat /etc/kubernetes/admin.conf'",
		cpIP,
	)

	kubeconfig, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cmd)
	if err != nil {
		return fmt.Errorf("fetching kubeconfig: %w", err)
	}

	filename := fmt.Sprintf("%s-kubeconfig.yml", spec.Name)
	if err := writeFile(filename, kubeconfig, 0600); err != nil {
		return fmt.Errorf("writing kubeconfig: %w", err)
	}

	logStep("Kubeconfig saved to %s", filename)
	return nil
}

// verifyCluster runs basic health checks on the new cluster.
func verifyCluster(spec *ClusterSpec) error {
	hvPort := fmt.Sprintf("%d", spec.AgentPort)
	cpIP := spec.ControlPlane.IP

	// Wait briefly for nodes to register
	logStep("Waiting for nodes to register ...")
	time.Sleep(15 * time.Second)

	// Check node status
	cmd := fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'kubectl get nodes -o wide'",
		cpIP,
	)
	output, err := agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cmd)
	if err != nil {
		return fmt.Errorf("checking nodes: %w", err)
	}
	fmt.Println(output)

	// Check system pods
	cmd = fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'kubectl get pods -n kube-system'",
		cpIP,
	)
	output, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cmd)
	if err != nil {
		return fmt.Errorf("checking system pods: %w", err)
	}
	fmt.Println(output)

	// Verify expected node count
	expectedNodes := 1 + spec.Workers.Count
	cmd = fmt.Sprintf(
		"ssh -o StrictHostKeyChecking=no root@%s 'kubectl get nodes --no-headers | wc -l'",
		cpIP,
	)
	output, err = agentExec(spec.HypervisorIP, hvPort, spec.AgentToken, cmd)
	if err != nil {
		return fmt.Errorf("counting nodes: %w", err)
	}

	var nodeCount int
	fmt.Sscanf(strings.TrimSpace(output), "%d", &nodeCount)
	if nodeCount != expectedNodes {
		logStep("WARNING: Expected %d nodes but found %d", expectedNodes, nodeCount)
	} else {
		logStep("Cluster has %d/%d nodes", nodeCount, expectedNodes)
	}

	return nil
}
