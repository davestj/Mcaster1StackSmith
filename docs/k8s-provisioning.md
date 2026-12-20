# StackSmith Kubernetes Provisioning Pipeline

Full lifecycle management for bare-metal Kubernetes clusters on KVM and Hyper-V hypervisors. StackSmith provisions VMs, installs Kubernetes via kubeadm, deploys node agents, and manages the cluster through its entire lifecycle -- create, scale, upgrade, destroy.

---

## Architecture Overview

```
 StackSmith Web UI (PHP 8.4)
        |
        | "Create Cluster" wizard posts cluster spec
        v
 stacksmith-k8s-ci (Go CLI)
        |
        |-- 1. Terraform: provision VMs on KVM/Hyper-V
        |-- 2. Ansible vm-bootstrap: hostname, PKI, DNS, AD join
        |-- 3. Ansible k8s-node: kubeadm, kubelet, containerd
        |-- 4. kubeadm init (control plane)
        |-- 5. kubeadm join (workers)
        |-- 6. CNI install (Flannel/Calico)
        |-- 7. stacksmith-k8s-agent running on every node
        v
 Live K8s Cluster
        |
        | HTTPS :9591 per node
        v
 stacksmith-k8s-agent (Go agent)
        |-- /health, /node, /pods
        |-- /drain, /cordon, /uncordon
        |-- /upgrade, /restart-kubelet
        |-- /certs, /certs/rotate
        |-- /logs, /exec, /metrics, /status
```

### Component Flow

```
┌──────────────────┐    cluster.yml     ┌──────────────────┐
│  StackSmith Web  │ ──────────────────>│  k8s-ci CLI      │
│  (PHP wizard)    │                    │  create/scale/   │
│  :9580           │<───── kubeconfig ──│  upgrade/destroy │
└──────────────────┘                    └────────┬─────────┘
                                                 │
                              ┌───────────────┬──┴──────────────┐
                              v               v                 v
                     ┌────────────┐  ┌────────────────┐  ┌──────────┐
                     │ Terraform  │  │ Ansible        │  │ kubeadm  │
                     │ libvirt    │  │ vm-bootstrap + │  │ init +   │
                     │ module     │  │ k8s-node roles │  │ join     │
                     └────────────┘  └────────────────┘  └──────────┘
                              │               │                 │
                              v               v                 v
                     ┌─────────────────────────────────────────────┐
                     │            K8s Nodes (KVM VMs)              │
                     │  ┌──────────┐  ┌──────────┐  ┌──────────┐  │
                     │  │ control  │  │ worker-1 │  │ worker-N │  │
                     │  │ :9591    │  │ :9591    │  │ :9591    │  │
                     │  │ k8s-agent│  │ k8s-agent│  │ k8s-agent│  │
                     │  └──────────┘  └──────────┘  └──────────┘  │
                     └─────────────────────────────────────────────┘
```

---

## Prerequisites

### Build Host (macOS or Linux)

| Tool | Version | Purpose |
|------|---------|---------|
| Go | 1.22+ | Build k8s-ci and k8s-agent binaries |
| Ansible | 2.16+ | VM provisioning and K8s package installation |
| Terraform | 1.7+ | VM creation on KVM (libvirt provider) |
| kubectl | 1.32+ | Cluster interaction after provisioning |
| SSH | any | Connectivity to hypervisors and VMs |

### Hypervisor Host

| Component | Requirement |
|-----------|-------------|
| KVM/libvirt | Running with virsh access |
| Debian 13 (Trixie) golden image | Baked with Packer (see `packer/`) |
| Network bridge | VMs must have routable IPs on the LAN |
| DNS | VMs need forward + reverse DNS (StackSmith registers via nsupdate) |

### Per-Node Requirements

| Resource | Control Plane | Worker |
|----------|--------------|--------|
| vCPU | 2+ | 2+ |
| RAM | 4 GB+ | 2 GB+ |
| Disk | 40 GB+ | 40 GB+ |
| OS | Debian 13 | Debian 13 |
| Ports | 6443, 2379-2380, 10250-10252, 9591 | 10250, 30000-32767, 9591 |

---

## Components

### stacksmith-k8s-ci

**Location:** `k8s-ci/`
**Binary:** `stacksmith-k8s-ci`
**Purpose:** Cluster lifecycle orchestrator. Reads a cluster spec YAML and drives Terraform, Ansible, and kubeadm to create, scale, upgrade, or destroy entire clusters.

Commands:
- `create <spec.yml>` -- Provision VMs + install K8s + bootstrap cluster
- `scale <spec.yml> <count>` -- Add or remove worker nodes
- `upgrade <spec.yml> <version>` -- Rolling upgrade of K8s version
- `destroy <spec.yml>` -- Tear down cluster and delete VMs
- `status <spec.yml>` -- Show cluster and node status
- `kubeconfig <spec.yml>` -- Export kubeconfig to local file

### stacksmith-k8s-agent

**Location:** `k8s-agent/`
**Binary:** `stacksmith-k8s-agent`
**Port:** 9591 (HTTPS)
**Purpose:** Lightweight REST agent running on every K8s node. Provides node-level operations: drain, cordon, upgrade, cert rotation, log retrieval, pod/metrics inspection. Authenticated via `X-Agent-Token` header.

### stacksmith-agent

**Location:** `agent/`
**Binary:** `stacksmith-agent`
**Port:** 9590 (HTTPS)
**Purpose:** General-purpose homelab VM agent. Handles OS-level tasks: package management, service control, file operations, system metrics. The k8s-agent runs alongside this on K8s nodes.

### Ansible k8s-node Role

**Location:** `ansible/roles/k8s-node/`
**Purpose:** Prepares a Debian 13 VM to be a kubeadm-ready K8s node. Installs containerd, kubeadm, kubelet, kubectl, configures kernel modules and sysctl, deploys the k8s-agent binary and systemd service.

### Terraform VM Module

**Location:** `terraform/modules/vm/`
**Purpose:** Creates KVM VMs from the golden image with specified vCPU, RAM, disk, and network config. Registers DNS records via nsupdate.

---

## Quick Start

### 1. Build the Tools

```bash
# Build the K8s node agent (Linux binary for deployment to VMs)
cd k8s-agent && make linux

# Build the K8s CI tool (Darwin binary for local Mac)
cd ../k8s-ci && make darwin
```

### 2. Create a Cluster Spec

```bash
cp k8s-ci/example-cluster.yml my-cluster.yml
vim my-cluster.yml
```

Example `my-cluster.yml`:

```yaml
name: mcaster1k8
k8s_version: "1.32"
cni: flannel
hypervisor: kvm
hypervisor_ip: "10.3.3.1"

agent_token: "your-secret-token-here-minimum-16-chars"

control_plane:
  name: kube-admin
  ip: "10.5.5.130"
  vcpu: 4
  ram_gb: 8
  disk_gb: 60

workers:
  name_prefix: kube-worker
  count: 3
  vcpu: 4
  ram_gb: 8
  disk_gb: 60
  ips:
    - "10.5.5.131"
    - "10.5.5.132"
    - "10.5.5.133"
```

### 3. Deploy the Cluster

```bash
./k8s-ci/build/darwin/stacksmith-k8s-ci create my-cluster.yml
```

This will:
1. Terraform: create 4 KVM VMs from the golden image
2. Ansible vm-bootstrap: set hostnames, deploy PKI certs, join AD, install base agent
3. Ansible k8s-node: install containerd + kubeadm + kubelet + k8s-agent
4. kubeadm init on the control plane node
5. Install Flannel CNI
6. kubeadm join on each worker node
7. Verify all nodes are Ready

### 4. Use the Cluster

```bash
# Export kubeconfig
./k8s-ci/build/darwin/stacksmith-k8s-ci kubeconfig my-cluster.yml
export KUBECONFIG=$(pwd)/mcaster1k8-kubeconfig.yml

# Verify
kubectl get nodes
kubectl get pods -A
```

---

## Cluster Lifecycle

### Create

```bash
stacksmith-k8s-ci create cluster.yml
```

Provisions VMs, installs Kubernetes, initializes the cluster, joins workers.

### Scale

```bash
# Scale to 5 workers (adds 2 new nodes)
stacksmith-k8s-ci scale cluster.yml 5

# Scale down to 2 workers (drains and removes 3 nodes)
stacksmith-k8s-ci scale cluster.yml 2
```

When scaling up:
1. Terraform creates new VMs
2. Ansible provisions them (vm-bootstrap + k8s-node)
3. kubeadm join adds them to the cluster

When scaling down:
1. k8s-agent drains the node (`/drain` endpoint)
2. kubeadm reset removes K8s state
3. kubectl delete node removes from API server
4. Terraform destroys the VM

### Upgrade

```bash
# Rolling upgrade from 1.32 to 1.33
stacksmith-k8s-ci upgrade cluster.yml 1.33
```

See "Rolling Upgrades" section below for details.

### Status

```bash
stacksmith-k8s-ci status cluster.yml
```

Queries the control plane k8s-agent and displays cluster/node status.

### Kubeconfig

```bash
stacksmith-k8s-ci kubeconfig cluster.yml
```

Fetches `/etc/kubernetes/admin.conf` from the control plane via the k8s-agent `/exec` endpoint and writes it to `<cluster-name>-kubeconfig.yml`.

### Destroy

```bash
stacksmith-k8s-ci destroy cluster.yml
```

1. Drains all worker nodes
2. Runs kubeadm reset on every node
3. Removes DNS records
4. Terraform destroys all VMs

---

## K8s Agent API Reference

All endpoints except `/health` require the `X-Agent-Token` header.

**Base URL:** `https://<node-ip>:9591`

### Health (unauthenticated)

```
GET /health

Response:
{
  "status": "ok",
  "uptime": "4h23m",
  "hostname": "kube-admin",
  "k8s_version": "Kubernetes v1.32.0"
}
```

### Node Info

```
GET /node

Response:
{
  "hostname": "kube-admin",
  "ip": "10.5.5.130",
  "role": "control-plane",
  "k8s_version": "v1.32.0",
  "containerd_version": "1.7.24",
  "os": "Debian GNU/Linux 13 (trixie)",
  "kernel": "6.12.6-amd64",
  "cpu_cores": 4,
  "memory_mb": 8192,
  "disk_gb": 60,
  "kubelet_status": "active"
}
```

### Pod Listing

```
GET /pods

Response:
{
  "pods": [
    {
      "namespace": "kube-system",
      "name": "coredns-5d78c9869d-abc12",
      "status": "Running",
      "node": "kube-admin",
      "ip": "10.244.0.5"
    }
  ],
  "count": 12
}
```

### Drain Node

```
POST /drain
Content-Type: application/json

{
  "timeout": 300,
  "ignore_daemonsets": true,
  "delete_emptydir_data": true
}

Response:
{
  "status": "drained",
  "evicted_pods": 8,
  "duration_sec": 45
}
```

### Cordon / Uncordon

```
POST /cordon

Response:
{ "status": "cordoned", "node": "kube-worker-1" }

POST /uncordon

Response:
{ "status": "uncordoned", "node": "kube-worker-1" }
```

### Upgrade

```
POST /upgrade
Content-Type: application/json

{
  "target_version": "1.33.0",
  "role": "worker"
}

Response:
{
  "status": "upgraded",
  "previous_version": "1.32.0",
  "current_version": "1.33.0",
  "steps": [
    "apt-mark unhold kubeadm",
    "apt-get install kubeadm=1.33.0-*",
    "kubeadm upgrade node",
    "apt-mark unhold kubelet kubectl",
    "apt-get install kubelet=1.33.0-* kubectl=1.33.0-*",
    "systemctl daemon-reload",
    "systemctl restart kubelet",
    "apt-mark hold kubeadm kubelet kubectl"
  ]
}
```

### Restart Kubelet

```
POST /restart-kubelet

Response:
{ "status": "restarted", "kubelet_active": true }
```

### Certificate Status

```
GET /certs

Response:
{
  "certificates": [
    {
      "name": "apiserver",
      "path": "/etc/kubernetes/pki/apiserver.crt",
      "expires": "2027-04-23T00:00:00Z",
      "days_remaining": 365
    },
    {
      "name": "kubelet-client",
      "path": "/var/lib/kubelet/pki/kubelet-client-current.pem",
      "expires": "2027-04-23T00:00:00Z",
      "days_remaining": 365
    }
  ]
}
```

### Certificate Rotation

```
POST /certs/rotate

Response:
{
  "status": "rotated",
  "renewed": ["apiserver", "apiserver-kubelet-client", "front-proxy-client"],
  "kubelet_restarted": true
}
```

### Logs

```
GET /logs?service=kubelet&lines=100

Response:
{
  "service": "kubelet",
  "lines": 100,
  "output": "Apr 23 10:00:01 kube-admin kubelet[1234]: ..."
}
```

### Execute Command

```
POST /exec
Content-Type: application/json

{
  "command": "kubectl get nodes -o wide"
}

Response:
{
  "exit_code": 0,
  "stdout": "NAME          STATUS   ROLES           AGE   VERSION   ...",
  "stderr": ""
}
```

### Metrics

```
GET /metrics

Response:
{
  "cpu_percent": 23.5,
  "memory_used_mb": 3200,
  "memory_total_mb": 8192,
  "disk_used_gb": 12,
  "disk_total_gb": 60,
  "load_1m": 1.2,
  "load_5m": 0.8,
  "load_15m": 0.6,
  "kubelet_pods": 15,
  "containerd_containers": 18
}
```

### Full Status

```
GET /status

Response:
{
  "agent": { "uptime": "4h23m", "version": "0.1.0" },
  "node": { "hostname": "kube-admin", "role": "control-plane", ... },
  "kubernetes": { "version": "v1.32.0", "kubelet_active": true },
  "certificates": [ ... ],
  "metrics": { "cpu_percent": 23.5, ... },
  "pods": { "count": 15, "by_namespace": { "kube-system": 10, "default": 5 } }
}
```

---

## Rolling Upgrades

The k8s-ci tool coordinates rolling upgrades across the cluster, following the official kubeadm upgrade procedure.

### Upgrade Sequence

```
1. Upgrade control plane
   a. k8s-ci calls control plane k8s-agent POST /upgrade
   b. Agent: unhold kubeadm, install new version
   c. Agent: kubeadm upgrade apply v<target>
   d. Agent: unhold kubelet + kubectl, install new version
   e. Agent: systemctl daemon-reload && systemctl restart kubelet
   f. Agent: hold all packages
   g. k8s-ci verifies control plane is Ready

2. Upgrade each worker (one at a time)
   a. k8s-ci calls worker k8s-agent POST /drain
   b. k8s-ci calls worker k8s-agent POST /upgrade
   c. Agent: unhold kubeadm, install new version
   d. Agent: kubeadm upgrade node
   e. Agent: unhold kubelet + kubectl, install new version
   f. Agent: systemctl daemon-reload && systemctl restart kubelet
   g. Agent: hold all packages
   h. k8s-ci calls worker k8s-agent POST /uncordon
   i. k8s-ci waits for node to become Ready
   j. k8s-ci proceeds to next worker
```

### Upgrade Safety

- Workers are upgraded one at a time (configurable parallelism in spec)
- Each node is drained before upgrade begins
- If any step fails, the upgrade halts and reports the error
- The cluster remains operational throughout (N-1 workers available)
- DaemonSet pods are not evicted during drain
- PodDisruptionBudgets are respected

### Rollback

If an upgrade fails mid-way:

```bash
# Check which nodes upgraded successfully
stacksmith-k8s-ci status cluster.yml

# The failed node will show the old version; fix manually:
ssh <failed-node>
kubeadm upgrade node
systemctl restart kubelet
```

There is no automatic rollback -- Kubernetes does not support downgrading kubeadm.

---

## Troubleshooting

### Node Not Joining Cluster

**Symptom:** `kubeadm join` times out or the node stays NotReady.

**Checks:**
```bash
# On the node:
systemctl status kubelet
journalctl -u kubelet --no-pager -n 50

# Common causes:
# - Swap still enabled: swapoff -a
# - br_netfilter not loaded: lsmod | grep br_netfilter
# - containerd not running: systemctl status containerd
# - Wrong containerd cgroup driver: grep SystemdCgroup /etc/containerd/config.toml
# - Firewall blocking 6443: curl -k https://<control-plane>:6443/healthz
```

### K8s Agent Not Responding

**Symptom:** `curl https://<node>:9591/health` times out.

**Checks:**
```bash
systemctl status stacksmith-k8s-agent
journalctl -u stacksmith-k8s-agent --no-pager -n 20

# Common causes:
# - TLS cert missing: ls -la /etc/ssl/mcaster1.local/
# - Port conflict: ss -tlnp | grep 9591
# - Binary not deployed: ls -la /opt/stacksmith/bin/stacksmith-k8s-agent
```

### Flannel Pods CrashLoopBackOff

**Symptom:** CoreDNS and Flannel pods not starting after cluster init.

**Checks:**
```bash
kubectl get pods -n kube-system
kubectl describe pod -n kube-system <flannel-pod>

# Common causes:
# - pod-cidr mismatch: kubeadm init must use --pod-network-cidr=10.244.0.0/16
# - /proc/sys/net/bridge/bridge-nf-call-iptables not set to 1
# - overlay kernel module not loaded
```

### containerd Config Issues on Debian 13

**Symptom:** kubelet fails with cgroup driver mismatch.

**Fix:**
```bash
# Regenerate containerd config with SystemdCgroup
containerd config default > /etc/containerd/config.toml
# Edit: set SystemdCgroup = true under [plugins."io.containerd.grpc.v1.cri".containerd.runtimes.runc.options]
systemctl restart containerd
systemctl restart kubelet
```

### GPG Key Errors on apt update

**Symptom:** `apt update` fails with GPG signature errors for Kubernetes or Docker repo.

**Fix:**
```bash
# Re-download the keys
curl -fsSL https://pkgs.k8s.io/core:/stable:/v1.32/deb/Release.key \
  -o /etc/apt/keyrings/kubernetes-apt-keyring.asc
curl -fsSL https://download.docker.com/linux/debian/gpg \
  -o /etc/apt/keyrings/docker.asc
apt update
```

### Terraform VM Creation Fails

**Symptom:** `terraform apply` errors on libvirt provider.

**Checks:**
```bash
# Verify libvirt is running on the hypervisor
ssh <hypervisor> "systemctl status libvirtd"
ssh <hypervisor> "virsh list --all"

# Verify the golden image exists
ssh <hypervisor> "ls /var/lib/libvirt/images/debian13-golden.qcow2"

# Verify network bridge
ssh <hypervisor> "virsh net-list --all"
```

### kubeadm Token Expired

**Symptom:** Worker join fails with "token has expired" error.

**Fix:**
```bash
# On the control plane:
kubeadm token create --print-join-command
# Use the new join command on the worker
```

---

## Integration with StackSmith Web

The StackSmith PHP web UI provides a "Create Cluster" wizard that generates a cluster spec and invokes k8s-ci.

### Wizard Flow

```
1. User navigates to kubernetes.php
2. Fills in cluster parameters:
   - Cluster name
   - K8s version
   - CNI (Flannel/Calico)
   - Hypervisor (KVM host IP)
   - Control plane: vCPU, RAM, disk, IP
   - Workers: count, vCPU, RAM, disk, IP range
3. PHP generates cluster spec YAML
4. PHP calls k8s-ci via exec() or queues a background job
5. Progress streamed to UI via SSE or polling
6. On completion: kubeconfig stored, cluster registered in DB
```

### Database Tables

The cluster and its nodes are tracked in the StackSmith database:

```sql
-- k8s_clusters table stores cluster metadata
-- k8s_nodes table stores per-node info (IP, role, version, status)
-- k8s_upgrades table tracks upgrade history
```

### API Integration

The web UI also communicates directly with k8s-agents for real-time status:

```
PHP -> curl https://<node-ip>:9591/health     -- node health check
PHP -> curl https://<node-ip>:9591/metrics     -- resource usage
PHP -> curl https://<node-ip>:9591/pods        -- pod listing
PHP -> curl https://<node-ip>:9591/status      -- full node status
```

These are called from `app/inc/K8sClient.php` which handles TLS and token auth.

---

## Ansible k8s-node Role Reference

**Path:** `ansible/roles/k8s-node/`

### What It Does

| Step | Task | Idempotent |
|------|------|------------|
| 1 | Disable swap (swapoff + remove from fstab) | Yes |
| 2 | Load kernel modules (overlay, br_netfilter) | Yes |
| 3 | Set sysctl (bridge-nf-call-iptables, ip_forward) | Yes |
| 4 | Install containerd from Docker apt repo | Yes |
| 5 | Configure containerd (SystemdCgroup = true) | Yes |
| 6 | Add Kubernetes apt repo (pkgs.k8s.io) | Yes |
| 7 | Install kubeadm, kubelet, kubectl (pinned version) | Yes |
| 8 | Hold packages (prevent auto-upgrade) | Yes |
| 9 | Enable kubelet service | Yes |
| 10 | Configure crictl for containerd socket | Yes |
| 11 | Deploy stacksmith-k8s-agent binary + systemd service | Yes |

### Usage via site.yml

```bash
ansible-playbook site.yml -i '10.5.5.131,' \
  -e '{"vm_hostname":"kube-worker-1","vm_roles":["k8s-node"],"k8s_agent_token":"my-secret-token"}'
```

### Usage Standalone

```bash
ansible-playbook -i '10.5.5.131,' -u root \
  -e 'k8s_version=1.32 k8s_minor=1.32.0 node_role=worker k8s_agent_token=my-token' \
  roles/k8s-node/tasks/main.yml
```

### Variables

| Variable | Default | Description |
|----------|---------|-------------|
| `k8s_version` | `1.32` | Major.minor for apt repo |
| `k8s_minor` | `1.32.0` | Full version for package pinning |
| `cni` | `flannel` | CNI plugin name |
| `pod_cidr` | `10.244.0.0/16` | Pod network CIDR |
| `service_cidr` | `10.96.0.0/12` | Service network CIDR |
| `containerd_version` | `latest` | containerd.io package version |
| `node_role` | `worker` | `worker` or `control-plane` |
| `k8s_agent_binary` | `../k8s-agent/build/linux/stacksmith-k8s-agent` | Path to agent binary |
| `k8s_agent_port` | `9591` | Agent HTTPS listen port |
| `k8s_agent_token` | `""` | Shared secret for agent auth |
