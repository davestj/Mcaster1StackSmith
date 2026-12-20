# StackSmith Repository Structure

```
Mcaster1StackSmith/
├── agent/                  <- Homelab Go agent (port 9590)
│   ├── main.go             <- Agent entry point + route registration
│   ├── auth.go             <- Token-based authentication middleware
│   ├── handlers.go         <- HTTP handler implementations
│   └── Makefile            <- Build targets: make linux, make darwin
│
├── agent-public/           <- Public cloud Go agent (port 9590)
│   ├── main.go             <- Cloud-variant agent (OVH, AWS, etc.)
│   └── Makefile
│
├── k8s-agent/              <- K8s node agent (port 9591)
│   ├── main.go             <- Agent entry point: drain, cordon, upgrade, certs, logs, exec
│   ├── auth.go             <- X-Agent-Token authentication
│   ├── go.mod
│   └── Makefile
│
├── k8s-ci/                 <- K8s cluster lifecycle CLI
│   ├── main.go             <- CLI entry: create, scale, upgrade, destroy, status, kubeconfig
│   ├── go.mod
│   └── Makefile
│
├── mc1ctl/                 <- StackSmith CLI for remote management
│   ├── main.go             <- CLI entry: vm, k8s, dns, agent subcommands
│   └── Makefile
│
├── web/                    <- PHP 8.4 web UI (Celenite Stack)
│   ├── app/
│   │   ├── inc/            <- Core PHP includes
│   │   │   ├── config.php           <- DB connection, constants
│   │   │   ├── auth.php             <- Session + login
│   │   │   ├── AgentClient.php      <- HTTP client for homelab agents
│   │   │   ├── K8sClient.php        <- HTTP client for K8s agents
│   │   │   ├── CloudAgentClient.php <- HTTP client for cloud agents
│   │   │   └── helpers.php          <- h(), redirect(), flash()
│   │   ├── css/            <- Shared stylesheets
│   │   └── js/             <- Shared JavaScript
│   ├── api/                <- REST API endpoints (/api/v1/*)
│   ├── tests/              <- Codeception E2E tests
│   ├── cloud-*.php         <- Public cloud management pages
│   ├── kubernetes.php      <- K8s cluster management + wizard
│   ├── dashboard.php       <- Main dashboard
│   ├── containers.php      <- Docker container management
│   ├── images.php          <- Docker image management
│   ├── volumes.php         <- Volume management
│   ├── networks.php        <- Network management
│   ├── compose.php         <- Docker Compose management
│   ├── registries.php      <- Container registry management
│   ├── nginx.php           <- Nginx/reverse proxy config
│   ├── packages.php        <- Package management
│   ├── credentials.php     <- Encrypted credential store
│   ├── alerts.php          <- Alert/notification management
│   ├── audit.php           <- Audit log viewer
│   ├── users.php           <- User management
│   ├── settings.php        <- System settings
│   └── login.php           <- Authentication
│
├── ansible/                <- Ansible playbooks + roles
│   ├── ansible.cfg         <- SSH config, pipelining, UTF-8 tolerance
│   ├── inventory/
│   │   └── hosts.yml       <- All hosts from ~/.ssh/config
│   ├── group_vars/         <- Group variable files
│   ├── bootstrap-vm.yml    <- Standard VM provisioning (hostname, PKI, DNS, AD, agent)
│   ├── golden-image.yml    <- Packer golden image bake
│   ├── site.yml            <- Master role-routing playbook (routes by vm_roles list)
│   ├── deploy-agent.yml    <- Agent deployment to existing VMs
│   └── roles/
│       ├── vm-bootstrap/   <- Base OS: hostname, PKI, sudo, SSH key, DNS, AD join, agent
│       │   └── tasks/main.yml
│       ├── k8s-node/       <- Kubernetes: kubeadm, kubelet, containerd, k8s-agent
│       │   ├── defaults/main.yml
│       │   ├── tasks/main.yml
│       │   ├── handlers/main.yml
│       │   └── templates/k8s-agent.service.j2
│       ├── opensearch/     <- OpenSearch + Dashboards
│       ├── graylog/        <- Graylog + MongoDB
│       ├── loki/           <- Grafana Loki + Promtail
│       ├── mongodb/        <- MongoDB 7.x
│       └── radius/         <- FreeRADIUS
│
├── packer/                 <- Packer golden image builder
│   └── debian13.pkr.hcl   <- Debian Trixie golden image definition
│
├── terraform/              <- Terraform VM deployment (libvirt)
│   ├── main.tf
│   ├── variables.tf
│   └── modules/
│       └── vm/             <- Reusable VM module with DNS registration
│           ├── main.tf
│           ├── variables.tf
│           └── outputs.tf
│
├── vagrant/                <- Local test VMs (Vagrantfile)
│
├── capistrano/             <- Public cloud agent deployment
│   ├── Capfile
│   └── deploy.rb
│
├── desktop/                <- Qt6 desktop app (Phase 6)
│
├── docker/                 <- Docker build assets
│   └── Dockerfile          <- Celenite Stack: C++ daemon + PHP-FPM
│
├── src/                    <- C++ daemon source
│   └── main.cpp            <- HTTP/TLS server, Docker API client, route dispatcher
│
├── docs/                   <- Documentation
│   ├── k8s-provisioning.md <- K8s cluster lifecycle guide
│   ├── load-balancer-architecture.md <- LB stack design (OpenResty/HAProxy/Varnish)
│   └── repo-structure.md   <- This file
│
├── sql/                    <- Database migrations
│   └── *.sql               <- Schema definitions (19+ tables)
│
├── scripts/                <- Utility scripts
├── etc/                    <- Config file templates
├── config/                 <- Application configuration
├── installer/              <- Installer builder assets
├── test/                   <- Integration tests
│
├── docker-compose.yml      <- Full Celenite Stack: C++ daemon + PHP-FPM + MariaDB
├── Dockerfile              <- Multi-stage build
├── Makefile                <- Top-level build targets
├── Gemfile                 <- Ruby deps (Capistrano)
├── package.json            <- Node deps (build tooling)
├── VERSION.txt             <- Current version
├── CHANGELOG.md            <- Release history
├── LICENSE.md              <- License
├── README.md               <- Project overview
└── CLAUDE.md               <- Claude Code project instructions
```

## Port Allocation

| Port | Service | Binary |
|------|---------|--------|
| 9580 | Web UI (HTTPS) | C++ daemon + PHP-FPM |
| 9581 | REST API (HTTPS) | C++ daemon |
| 9590 | Homelab agent (HTTPS) | stacksmith-agent |
| 9591 | K8s node agent (HTTPS) | stacksmith-k8s-agent |
| 13307 | MariaDB (mapped) | MariaDB container |

## Architecture

```
                    ┌──────────────────────────────────┐
                    │     StackSmith Control Plane      │
                    │                                   │
                    │  C++ daemon (:9580/:9581)         │
                    │    ├── PHP 8.4 FPM (web UI)      │
                    │    ├── REST API                    │
                    │    └── Docker API client           │
                    └────────────┬──────────────────────┘
                                 │
              ┌──────────────────┼──────────────────┐
              │                  │                   │
              v                  v                   v
    ┌─────────────────┐ ┌──────────────┐ ┌──────────────────┐
    │  Homelab VMs    │ │  K8s Nodes   │ │  Cloud Instances  │
    │  agent :9590    │ │  agent :9590 │ │  agent :9590      │
    │                 │ │  k8s   :9591 │ │                   │
    └─────────────────┘ └──────────────┘ └──────────────────┘
```

## Build Targets

```bash
# Full stack (Docker)
docker-compose build && docker-compose up -d

# Individual agents
cd agent && make linux        # Homelab agent
cd k8s-agent && make linux    # K8s node agent
cd k8s-ci && make darwin      # K8s CLI (Mac)
cd mc1ctl && make darwin      # Management CLI (Mac)

# Ansible provisioning
cd ansible
ansible-playbook site.yml -i '<ip>,' -e '{"vm_roles":["k8s-node"]}'
ansible-playbook bootstrap-vm.yml -i '<ip>,' -e '{"vm_hostname":"my-node"}'
```
