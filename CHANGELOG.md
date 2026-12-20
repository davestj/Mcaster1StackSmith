# Changelog — Mcaster1StackSmith

## [0.1.0-alpha] — 2026-04-09

### Added
- **Celenite Stack foundation** — C++17 HTTP/TLS daemon with FastCGI bridge to PHP 8.4 FPM
- **Docker Engine API client** — Unix socket communication with chunked transfer encoding support
- **Container management** — List, start, stop, restart, remove, logs (stream header parsing), inspect, stats
- **Image management** — List all images with tags, sizes, and creation dates
- **Volume management** — List all Docker volumes with drivers and mountpoints
- **Network management** — List all networks with drivers, scopes, and subnets
- **Compose stacks** — Save and view docker-compose YAML stacks (database-backed)
- **Kubernetes clusters** — Multi-cluster management page (kubeconfig, EKS, AKS auth types)
- **Container registries** — ECR, ACR, DockerHub, Harbor, GHCR management page
- **Credential vault** — AES-256-GCM encrypted credential storage (schema ready, encryption in Phase 3)
- **Alert system** — 4 default rules (container_down, high_cpu, high_memory, image_vuln), history tracking
- **User management** — Admin, operator, viewer roles with Argon2id password hashing
- **Audit logging** — Every action tracked with user, timestamp, IP, entity
- **Settings page** — App config, Docker host connections, system info
- **nginx management** — Config viewer page (Phase 7 for full editor)
- **Package management** — Homebrew/Chocolatey/apt tracking page (Phase 7)
- **Login system** — Session-based auth with master admin bootstrap
- **16 PHP web pages** — Full sidebar navigation matching all features
- **Dark theme UI** — Inter + JetBrains Mono fonts, green/cyan accent, responsive
- **Dockerfile** — Multi-stage build on Debian Trixie, amd64 target, PHP 8.4, hardened flags
- **docker-compose.yml** — MariaDB 11 + app with Docker socket mount and health checks
- **Self-signed TLS** — Auto-generated *.mcaster1.com dev certificate
- **Database schema** — 19 tables with seed data (admin user, Docker host, alert rules, settings)
- **PHP env var override** — DB creds configurable via environment (Docker-native)
- **Docker socket GID fix** — Entrypoint auto-detects socket group and adds user
- **SQL prod dump** — Production data exportable via Ansible db-migrate playbook
- **CLAUDE.md** — Full project documentation with Celenite Stack architecture details
