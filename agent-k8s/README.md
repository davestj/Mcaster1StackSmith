# stacksmith-k8-agent

DaemonSet Go agent that gives Mcaster1StackSmith live, real-time visibility into a Kubernetes cluster.

> **Status:** v0.0.1 scaffold — not yet wired into a real cluster. See `../docs/AGENT_K8S_PLAN.md` Phase C for build order.

## What it does

- One pod per node (DaemonSet) with a read-only ServiceAccount.
- **Pushes** heartbeats every 30s back to StackSmith (`POST /api/k8s-agent/v1/?api=agent_heartbeat`) — works behind NAT.
- **Serves** an HTTPS+mTLS API on `:31430` (`/health`, `/state`, `/nodes`, `/pods`, `/events`) — used by the StackSmith UI for live data when a session is open.
- Auto-detects in-cluster Prometheus (kube-prometheus-stack) if present. **Phase C-4 will add opt-in install.**

## Bootstrap (planned, when StackSmith side ships)

```bash
# StackSmith renders this URL with a one-time token:
kubectl apply -f https://stacksmith.bthlcorp.local:9580/api/k8s-agent/v1/?api=agent_manifest&cluster_id=3&token=...
```

## Build

```bash
make build       # static binary at bin/stacksmith-k8-agent
make image       # docker image
make push
```

## Repo layout

```
agent-k8s/
├── cmd/agent/main.go              # entrypoint
├── internal/
│   ├── config/                    # agent.yaml loader
│   ├── k8s/                       # client-go wrapper
│   ├── registry/                  # register + heartbeat
│   ├── api/                       # mTLS HTTP server
│   ├── prom/                      # detect kube-prometheus-stack
│   └── tlsutil/                   # cert hot-reload
├── deploy/
│   ├── rbac.yaml                  # ServiceAccount + ClusterRole
│   └── daemonset.yaml             # ConfigMap + DaemonSet
├── Makefile
├── Dockerfile
├── go.mod
└── README.md
```

## Why a DaemonSet (not a single Deployment)

Per-node visibility — kubelet pressure, node-local pod listing, future PSI/IO metrics — needs a pod on every node. The agent's heartbeat is per-node so a node loss is observable immediately. One Deployment instance would be a single point of failure for the StackSmith view.

## RBAC

Read-only across the cluster — `nodes`, `pods`, `events`, `services`, `configmaps`, `deployments`, `statefulsets`, `daemonsets`, `replicasets`, `jobs`, `cronjobs`, `ingresses`, `networkpolicies`, `storageclasses`, `metrics.k8s.io`. NO write/delete verbs anywhere.

## Open Phase C work

- C-1: this scaffold (DONE)
- C-2: agent registration handshake + StackSmith schema migration 014 (DONE — see `sql/migrations/014_k8s_cluster_agents.sql`)
- C-3: pull endpoints + StackSmith UI live dashboards (PENDING)
- C-4: opt-in `kube-prometheus-stack` install via embedded helm-go-client (PENDING)
