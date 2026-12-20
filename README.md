# Mcaster1StackSmith

**DevSecOps Container & Infrastructure Management Platform**

A full-cycle Docker, Podman, and Kubernetes management platform built on the **Celenite Stack** architecture — a compiled C++ daemon as the application core with PHP and Qt6 frontends.

## What Is This?

StackSmith replaces Docker Desktop + Portainer + package managers in one unified platform. Three UI layers sit on a single compiled C++ core:

- **Web Admin** (PHP 8.4) — container, image, volume, network, and Kubernetes management
- **REST API** — consumed by the web UI, the desktop app, and external automation
- **Desktop App** (Qt6) — native macOS/Windows/Linux GUI (coming in Phase 6)

## Quick Start

```bash
docker-compose build && docker-compose up -d
```

Open `https://localhost:9580` — login with `dstjohn` / `changeme123`.

## Features (Phase 1)

- Docker container management: list, start, stop, restart, remove, logs, inspect, stats
- Docker image browser with tags and sizes
- Volume and network management
- Compose stack YAML editor and deployment
- Kubernetes cluster management (multi-cluster)
- Container registry management (ECR, ACR, DockerHub, Harbor, GHCR)
- Encrypted credential vault (AES-256-GCM)
- Alert rules with email + SMS notification
- User management with admin/operator/viewer roles
- Full audit trail on every action (SOC2-ready)
- nginx configuration management
- Package manager integration (Homebrew, Chocolatey, apt)
- Self-signed TLS certificates for development
- Multi-stage Docker build (~100MB image)

## Architecture — Celenite Stack

The "C" in Celenite = C++. A compiled C++ daemon owns HTTP/TLS termination, thread pools, Docker Engine API communication (via Unix socket), authentication, and business logic. PHP-FPM renders the admin web UI via FastCGI. The compiled core doesn't care who's consuming the API — PHP today, React tomorrow, a mobile app next week.

```
C++ daemon (mcaster1-stacksmith)
    ├── HTTPS server (:9580)
    ├── Docker Engine API client (Unix socket)
    ├── FastCGI → PHP 8.4 FPM (web admin)
    ├── REST API (/api/v1/*)
    └── [Future] Qt6 desktop connects to API
```

## Technology

| Component | Choice |
|-----------|--------|
| Language | C++17 (daemon), PHP 8.4 (web), C++20/Qt6 (desktop) |
| Base OS | Debian Trixie (Docker), macOS/Windows/Linux (desktop) |
| Database | MariaDB 11 |
| Build | Makefile (daemon), CMake (desktop), Docker multi-stage |
| Security | AES-256-GCM vault, Argon2id passwords, TLS 1.3, audit logging |

## Ports

| Port | Purpose |
|------|---------|
| 9580 | Web UI + API (HTTPS) |
| 9581 | API only (HTTPS) |
| 13307 | MariaDB (mapped for debug) |

## Part of the Mcaster1 Ecosystem

StackSmith is built by [Mcaster1](https://mcaster1.com) / [MediaCast One](https://mediacast.one) — the same team behind 13+ broadcast and infrastructure applications.

## License

Proprietary — MCaster1 LLC. All rights reserved.

## Author

Dave St. John — [davestj@gmail.com](mailto:davestj@gmail.com) — [github.com/davestj](https://github.com/davestj)
