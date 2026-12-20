package main

import (
	"fmt"
	"os"
)

const version = "0.1.0"

func main() {
	if len(os.Args) < 2 {
		printUsage()
		os.Exit(1)
	}

	cmd := os.Args[1]

	switch cmd {
	case "create":
		if len(os.Args) < 3 {
			fatal("Usage: stacksmith-k8s-ci create <spec.yml>")
		}
		if err := cmdCreate(os.Args[2]); err != nil {
			fatal("create failed: %v", err)
		}

	case "scale":
		if len(os.Args) < 4 {
			fatal("Usage: stacksmith-k8s-ci scale <spec.yml> <new-worker-count>")
		}
		count := 0
		if _, err := fmt.Sscanf(os.Args[3], "%d", &count); err != nil {
			fatal("invalid worker count: %s", os.Args[3])
		}
		if err := cmdScale(os.Args[2], count); err != nil {
			fatal("scale failed: %v", err)
		}

	case "upgrade":
		if len(os.Args) < 4 {
			fatal("Usage: stacksmith-k8s-ci upgrade <spec.yml> <target-version>")
		}
		if err := cmdUpgrade(os.Args[2], os.Args[3]); err != nil {
			fatal("upgrade failed: %v", err)
		}

	case "destroy":
		if len(os.Args) < 3 {
			fatal("Usage: stacksmith-k8s-ci destroy <spec.yml>")
		}
		if err := cmdDestroy(os.Args[2]); err != nil {
			fatal("destroy failed: %v", err)
		}

	case "status":
		if len(os.Args) < 3 {
			fatal("Usage: stacksmith-k8s-ci status <spec.yml>")
		}
		if err := cmdStatus(os.Args[2]); err != nil {
			fatal("status failed: %v", err)
		}

	case "kubeconfig":
		if len(os.Args) < 3 {
			fatal("Usage: stacksmith-k8s-ci kubeconfig <spec.yml>")
		}
		if err := cmdKubeconfig(os.Args[2]); err != nil {
			fatal("kubeconfig failed: %v", err)
		}

	case "help", "--help", "-h":
		printUsage()

	case "version", "--version", "-v":
		fmt.Printf("stacksmith-k8s-ci v%s\n", version)

	default:
		fmt.Fprintf(os.Stderr, "Unknown command: %s\n\n", cmd)
		printUsage()
		os.Exit(1)
	}
}

func printUsage() {
	fmt.Println(`stacksmith-k8s-ci — Kubernetes cluster lifecycle on bare-metal KVM/Hyper-V

Usage: stacksmith-k8s-ci <command> [options]

Commands:
  create     <spec.yml>                    Create a new K8s cluster from spec
  scale      <spec.yml> <worker-count>     Add or remove worker nodes
  upgrade    <spec.yml> <target-version>   Rolling upgrade of K8s version
  destroy    <spec.yml>                    Tear down a cluster
  status     <spec.yml>                    Show cluster status
  kubeconfig <spec.yml>                    Export kubeconfig for a cluster
  help                                     Show this help
  version                                  Show version`)
}

func fatal(format string, args ...interface{}) {
	fmt.Fprintf(os.Stderr, "ERROR: "+format+"\n", args...)
	os.Exit(1)
}

// cmdStatus shows the current cluster status by querying the control plane.
func cmdStatus(specPath string) error {
	spec, err := LoadSpec(specPath)
	if err != nil {
		return fmt.Errorf("loading spec: %w", err)
	}

	logStep("Cluster Status: %s", spec.Name)
	logStep("K8s Version: %s | CNI: %s | Hypervisor: %s (%s)",
		spec.K8sVersion, spec.CNI, spec.Hypervisor, spec.HypervisorIP)
	logStep("Control Plane: %s (%s) — %d vCPU, %d GB RAM, %d GB disk",
		spec.ControlPlane.Name, spec.ControlPlane.IP,
		spec.ControlPlane.VCPU, spec.ControlPlane.RAMGB, spec.ControlPlane.DiskGB)
	logStep("Workers: %d (prefix: %s)", spec.Workers.Count, spec.Workers.NamePrefix)
	for i, ip := range spec.Workers.IPs {
		logStep("  worker-%d: %s — %d vCPU, %d GB RAM, %d GB disk",
			i+1, ip, spec.Workers.VCPU, spec.Workers.RAMGB, spec.Workers.DiskGB)
	}

	// Try to reach the control plane k8s-agent for live status
	logStep("Checking control plane agent at %s:9591 ...", spec.ControlPlane.IP)
	resp, err := agentCall(spec.ControlPlane.IP, "9591", spec.AgentToken, "GET", "/health", nil)
	if err != nil {
		logStep("Control plane agent unreachable: %v", err)
		return nil
	}
	logStep("Control plane agent: %v", resp)

	// Get node list via kubectl on the control plane
	logStep("Fetching node list via control plane ...")
	output, err := agentExec(spec.ControlPlane.IP, "9591", spec.AgentToken, "kubectl get nodes -o wide")
	if err != nil {
		logStep("Could not fetch nodes: %v", err)
		return nil
	}
	fmt.Println(output)

	return nil
}

// cmdKubeconfig exports the kubeconfig from the control plane.
func cmdKubeconfig(specPath string) error {
	spec, err := LoadSpec(specPath)
	if err != nil {
		return fmt.Errorf("loading spec: %w", err)
	}

	logStep("Fetching kubeconfig from control plane %s ...", spec.ControlPlane.IP)

	output, err := agentExec(
		spec.ControlPlane.IP, "9591", spec.AgentToken,
		"cat /etc/kubernetes/admin.conf",
	)
	if err != nil {
		return fmt.Errorf("fetching kubeconfig: %w", err)
	}

	kubeconfigPath := fmt.Sprintf("%s-kubeconfig.yml", spec.Name)
	if err := os.WriteFile(kubeconfigPath, []byte(output), 0600); err != nil {
		return fmt.Errorf("writing kubeconfig to %s: %w", kubeconfigPath, err)
	}

	logStep("Kubeconfig written to %s", kubeconfigPath)
	logStep("Usage: export KUBECONFIG=$(pwd)/%s", kubeconfigPath)

	return nil
}
