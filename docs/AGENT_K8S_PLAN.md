# AGENT_K8S_PLAN — StackSmith Kubernetes Observability + Public Cloud Clusters

**Maintainer:** Dave St. John <davestj@gmail.com>
**Last refactor:** 2026-04-29
**Repos touched:** `Mcaster1StackSmith/`, `Mcaster1StackSmith/agent-k8s/`, `~/00_ansible_playbooks/`
**Plan covers:** observability spine for ALL StackSmith-managed K8s clusters + bootstrapping two new public-cloud clusters (`mc1k8s-east-cloud`, `mc1k8s-west-cloud`).

---

## 1. Status board

| Phase | Description | Status |
|---|---|---|
| A | Manual Test button + 6 status columns on `k8s_clusters` + `K8sApi::testCluster` action | DONE |
| B | `scripts/k8s-prober.php` CLI + systemd timer (5 min) reusing `K8sApi::probeCluster` | DONE |
| C-1 | `agent-k8s/` Go scaffold — DaemonSet, RBAC, mTLS API server stub, push heartbeat, prom discovery stub | DONE |
| C-2 | StackSmith side — migration 014 (`k8s_cluster_agents`, `k8s_agent_heartbeat_log`) + `K8sAgentApi` (register/heartbeat/state/manifest) + bearer-token override of session auth | DONE — agent registered + heartbeating from `mc1ks` |
| C-3 | StackSmith UI — Public Cloud section (mirrors Home Lab section), live agent dashboards, helm visibility | PENDING |
| C-4 | Opt-in `kube-prometheus-stack` install via embedded helm-go-client | PENDING |
| D-east | `mc1k8s-east-cloud` cluster build (master on `ovh-us-east-va-2`, 3 workers — host + 2 KVM VMs) | PENDING — VMs already provisioned, NAT mapped, bthlops keys installed |
| D-west | `mc1k8s-west-cloud` cluster build (master on `ovh-us-west`, 4 worker VMs across 2 KVM hosts) | PENDING — needs WireGuard mesh + KVM VM provisioning |
| D-registry | Public-cloud OCI registry — Zot pair `registry-{west,east}.mcaster1.com` w/ bidirectional sync | DONE 2026-04-28 |

---

## 2. Locked decisions (no further debate without an explicit revisit)

| Decision | Locked value |
|---|---|
| Cluster names | `mc1k8s-west-cloud`, `mc1k8s-east-cloud` (both have `-cloud` suffix; matches StackSmith UI section "Public Cloud") |
| K8s version | **1.32.x** (matches `mc1ks` 1.32.13 + `mcaster1k8` 1.32.0 in homelab) |
| CNI | **Flannel VXLAN** (matches both homelab clusters; lighter than Cilium, sized right for 4–6 GB nodes) |
| Container runtime | **containerd 1.7+** (per `feedback_k8s_swap_fstab.md` — also `bin_dir = "/opt/cni/bin"`, `sandbox_image = pause:3.10`) |
| Kubeconfig auth | client cert (admin.conf) imported into StackSmith via existing `K8sApi::importCluster` wizard |
| Inter-node networking | **WireGuard mesh** for west; native NAT/public for east (already in place) |
| OCI image registry | `registry-west.mcaster1.com` + `registry-east.mcaster1.com` (Zot 2.1.5, htpasswd `dstjohn` + vault password, bidirectional `extensions.sync` poll 5min) |
| Public cluster TLS | Sectigo wildcards `*.mcaster1.com`, `*.casterclub.com`, `*.bthlcorp.com` imported into K8s as Secrets; **cert-manager + Let's Encrypt** ClusterIssuers for non-wildcard public domains |
| Agent topology | DaemonSet, dual comms (StackSmith→agent pull + agent→StackSmith push), Prometheus opt-in install |
| Agent module path | `github.com/davestj/mcaster1-stacksmith/agent-k8s` |
| Single master per cluster | Yes (HA = 3+ etcd members; not affordable on these node counts) |
| Master taint | `node-role.kubernetes.io/control-plane:NoSchedule` (default kubeadm) — no app pods on master |

---

## 3. Topology — the two public-cloud clusters

### 3.1 `mc1k8s-east-cloud` (3 workers + 1 master)

| Node | Host | IPs | RAM | Role | Status |
|---|---|---|---|---|---|
| `mc1k8s-east-cloud-master` | `ovh-us-east-va-2` (15.204.242.120) | public only | 22.9 GB | kubeadm master | provisioned, kubeadm pending |
| `mc1k8s-east-cloud-worker-0` | `ovh-us-east` (135.148.27.174) | public, also runs DNS/mail/Roundcube/Nextcloud/Zot | 45.9 GB | worker (host itself) | host live, kubelet pending |
| `mc1k8s-east-cloud-worker-1` | KVM VM `k8s-worker-east-1` on `ovh-us-east` | private 10.10.10.10 ↔ public 15.204.157.72 (1:1 NAT) | 8 GB | worker | VM **running**, bthlops onboarded via QGA |
| `mc1k8s-east-cloud-worker-2` | KVM VM `k8s-worker-east-2` on `ovh-us-east` | private 10.10.10.11 ↔ public 15.204.157.73 (1:1 NAT) | 8 GB | worker | VM **running**, bthlops onboarded via QGA |

**East 1:1 NAT (already wired on `ovh-us-east`):**
```
PREROUTING : DNAT 15.204.157.72 → 10.10.10.10
PREROUTING : DNAT 15.204.157.73 → 10.10.10.11
POSTROUTING: SNAT 10.10.10.10/ens3 → 15.204.157.72
POSTROUTING: SNAT 10.10.10.11/ens3 → 15.204.157.73
```

### 3.2 `mc1k8s-west-cloud` (4 workers + 1 master)

| Node | Host | IPs | RAM | Role |
|---|---|---|---|---|
| `mc1k8s-west-cloud-master` | `ovh-us-west` (15.204.91.208) | public + WG `10.99.99.1` | 7.6 GB | kubeadm master ONLY (no workloads — taint stays) |
| `mc1k8s-west-cloud-worker-1` | KVM VM on `ovh-us-west-1` | WG `10.99.99.10` (no public) | 8 GB | worker |
| `mc1k8s-west-cloud-worker-2` | KVM VM on `ovh-us-west-1` | WG `10.99.99.11` + public `15.204.55.173` via 1:1 NAT (existing failover IP) | 8 GB | worker — has the entry-point public IP |
| `mc1k8s-west-cloud-worker-3` | KVM VM on `ovh-us-west-or-2` | WG `10.99.99.20` (no public) | 8 GB | worker |
| `mc1k8s-west-cloud-worker-4` | KVM VM on `ovh-us-west-or-2` | WG `10.99.99.21` (no public) | 8 GB | worker |

**West WireGuard mesh (`10.99.99.0/24`) — peers:**
| Peer | WG IP | Endpoint | Notes |
|---|---|---|---|
| ovh-us-west (host + master) | `10.99.99.1` | `15.204.91.208:51820` | runs `wg-quick@wg0` |
| ovh-us-west-1 (KVM host) | `10.99.99.2` | `15.204.8.181:51820` | forwards to its 2 VMs |
| ovh-us-west-or-2 (KVM host) | `10.99.99.3` | `15.204.118.226:51820` | forwards to its 2 VMs |
| worker-1 VM | `10.99.99.10` | via west-1 host | private only |
| worker-2 VM | `10.99.99.11` | via west-1 host | + 1:1 NAT to 15.204.55.173 (failover IP) |
| worker-3 VM | `10.99.99.20` | via west-or-2 host | private only |
| worker-4 VM | `10.99.99.21` | via west-or-2 host | private only |

**Why WG instead of more public IPs:** OVH bills per failover IP. With WG, only the master's `:6443` and one ingress entry point need public; everything else is encrypted overlay. Saves ~$6+/mo and reduces attack surface. Match-east-pattern would have cost +3 IPs.

**Public ingress:** `ovh-us-west`'s existing nginx (already terminating TLS for mcaster1.com) reverse-proxies cluster-bound hostnames (`*.cloud.mcaster1.com`) to the cluster's ingress-controller NodePort over WG. Sectigo wildcard already loaded.

---

## 4. Build order (combined)

### Phase D-pre — DNS + StackSmith inventory (DONE)
- [x] DNS `mc1k8s-east-cloud.mcaster1.com → 15.204.242.120`
- [x] DNS `mc1k8s-west-cloud.mcaster1.com → 15.204.91.208`
- [x] All 5 OVH hosts onboarded in `infrastructure_hosts` + `cloud_servers` with `ssh_user=bthlops`
- [x] Hardware profiles in `host_hardware_profile` (5 hosts + 2 east VMs)
- [x] OCI registries up at `registry-west.mcaster1.com` + `registry-east.mcaster1.com` with bidi sync

### Phase D-east-1 — kubeadm bootstrap east (NEXT)

1. `~/00_ansible_playbooks/roles/kubeadm-prereqs/` — kernel modules (`br_netfilter`, `overlay`), sysctl (`net.bridge.bridge-nf-call-iptables=1`, `net.ipv4.ip_forward=1`), swap off + `/etc/fstab` commented (per `feedback_k8s_swap_fstab.md`), containerd 1.7+, runc, `/opt/cni/bin`, `pause:3.10` in containerd config. Apply against `ovh_cloud_east_workers` group + `ovh-us-east` + `ovh-us-east-va-2`.
2. **kubeadm init on `ovh-us-east-va-2`** — `--pod-network-cidr=10.244.0.0/16 --apiserver-advertise-address=15.204.242.120 --control-plane-endpoint=mc1k8s-east-cloud.mcaster1.com:6443 --kubernetes-version=v1.32.13`
3. **Apply Flannel** — `kubectl apply -f kube-flannel.yml` (vendored copy from `mc1ks` for version match)
4. **Join 3 workers** — `ovh-us-east` (host) + 2 VMs (10.10.10.10, 10.10.10.11) via `kubeadm join`. Workers reach master over public internet (15.204.242.120:6443).
5. **Smoke**: `kubectl get nodes` shows 4 Ready.

### Phase D-east-2 — agent rollout east

1. **Import kubeconfig** into StackSmith via `K8sApi::importCluster` wizard (records cluster row, last_ping stamped).
2. **Pull image from registry-east** — agents on east cluster pull `registry-east.mcaster1.com/mcaster1/stacksmith-k8-agent:0.0.2`.
3. **Render manifest** with the new cluster_id + bootstrap token + StackSmith base URL.
4. **kubectl apply** — DaemonSet lands on all 4 east nodes (master tolerates the control-plane taint).
5. **Verify**: `k8s_cluster_agents` rows = 4, heartbeats every 30s.

### Phase D-west-1 — KVM VM provisioning (parallel with east-2)

1. **`~/00_ansible_playbooks/roles/kvm-host/`** — verify nested KVM, libvirt installed, `virbr-k8s` bridge defined (`10.99.99.0/24`).
2. **`~/00_ansible_playbooks/roles/wireguard-mesh/`** — generates per-host keypairs, renders `/etc/wireguard/wg0.conf` per host (peers list templated from inventory), enables `wg-quick@wg0`.
3. **VM templating** — Debian 13 cloud image w/ cloud-init, default user set: `dstjohn` + `bthlops` + `mediacast1` (matching `feedback_vm_provisioning_standard.md`). 8 GB RAM, 4 vCPU, 60 GB disk, virtio NIC on `virbr-k8s` bridge.
4. **Provision 4 worker VMs** via `virsh`/`virt-install` on `ovh-us-west-1` (2 VMs) + `ovh-us-west-or-2` (2 VMs). Names per topology table above.
5. **1:1 NAT 15.204.55.173 → worker-2's WG IP `10.99.99.11`** on `ovh-us-west-1` (matches east pattern; gives one direct entry point).
6. **VM bthlops onboarding via QGA** — same pattern as east (`~/00_ansible_playbooks/scripts/inject-bthlops-into-vms.sh`).
7. **stacksmith-agent install** on every node (host + VM) — register back to StackSmith, populate heartbeats.

### Phase D-west-2 — kubeadm bootstrap west

1. **Apply `kubeadm-prereqs`** to all 5 west nodes (master + 4 VM workers).
2. **kubeadm init on `ovh-us-west`** — `--pod-network-cidr=10.244.0.0/16 --apiserver-advertise-address=10.99.99.1 --control-plane-endpoint=mc1k8s-west-cloud.mcaster1.com:6443 --kubernetes-version=v1.32.13` (apiserver-advertise on WG IP — workers reach master over WG).
3. **Apply Flannel** w/ `--iface=wg0` annotation so VXLAN rides the WG mesh.
4. **Join 4 workers** over WG.
5. **Smoke**: `kubectl get nodes` shows 5 Ready (1 master + 4 workers).

### Phase D-west-3 — agent rollout west

Same as D-east-2 but image pulled from `registry-west.mcaster1.com`, manifest cluster_id matches the new west row in `k8s_clusters`.

### Phase C-3 — StackSmith UI Public Cloud section (after D-east-2 + D-west-3)

New top-level nav section in StackSmith mirroring the existing Home Lab section:

```
Sidebar:
├── Home Lab
│   ├── Hypervisors
│   ├── VMs
│   ├── K8s Clusters → mc1ks, mcaster1k8
│   └── Services
└── Public Cloud (NEW)
    ├── Cloud Servers (cloud_servers table)
    ├── K8s Clusters → mc1k8s-east-cloud, mc1k8s-west-cloud
    ├── OCI Registries (Zot west + east, sync status)
    ├── DNS Records (mcaster1.com zone)
    └── Failover IPs / NAT mappings
```

PHP page: `web/public-cloud.php` (new) + `web/public-cloud-clusters.php` (lists Public Cloud K8s + click-through to existing `kubernetes.php?cid=N` UI). Backend: existing `K8sAgentApi::agent_state` powers the live agent panels.

---

## 5. Open items

| # | Item | Blocker | Owner |
|---|---|---|---|
| 1 | Confirm OVH virtual MAC string for failover IP `15.204.55.173` (needed if we go bridged instead of NAT) | — | Dave |
| 2 | KVM template for Debian 13 — vendor or base image source? | — | Dave / decision |
| 3 | nginx ingress controller vs Traefik for the public clusters | — | Dave / decision (recommend nginx-ingress for parity with mcaster1k8) |
| 4 | StackSmith UI Public Cloud page — designer mockup or code straight to existing dark theme? | — | code straight, match existing kubernetes.php styling |
| 5 | Single shared kube-system Secret for registry creds, or per-cluster? | — | per-cluster (simpler, smaller blast radius) |

---

## 6. Cross-references

- `Mcaster1StackSmith/agent-k8s/` — Go agent source (Phase C-1 + C-2)
- `Mcaster1StackSmith/sql/migrations/013_k8s_cluster_health.sql` — Phase A schema
- `Mcaster1StackSmith/sql/migrations/014_k8s_cluster_agents.sql` — Phase C-2 schema
- `Mcaster1StackSmith/sql/migrations/015_host_hardware_profile.sql` — fleet hardware specs
- `~/00_ansible_playbooks/roles/zot-registry/` — OCI registry role (deployed to west + east)
- `~/00_ansible_playbooks/inventory/ovh-cloud.yml` — public-cloud inventory (5 hosts, all bthlops auth)
- `feedback_k8s_swap_fstab.md` (memory) — kubeadm-prereqs role MUST comment `/etc/fstab` swap line, not just `swapoff -a`
- `feedback_backdraft_is_the_httpd.md` (memory) — applies to Mcaster1 daemons; doesn't apply to ingress-controller (which is a sidecar/proxy by design)
- `feedback_vm_provisioning_standard.md` (memory) — every new VM must have dstjohn + bthlops + mediacast1 users, registered in StackSmith DB, agent installed
