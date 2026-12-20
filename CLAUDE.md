# CLAUDE.md — Mcaster1StackSmith

**Maintainer:** Dave St. John <davestj@gmail.com>
**Project:** Mcaster1StackSmith — DevSecOps Container & Infrastructure Management Platform
**Version:** 0.1.0-alpha
**Repo root:** `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/`
**Architecture:** Celenite Stack (C++ compiled core + PHP 8.4 FPM web UI + Qt6 desktop UI)

---

## Overview

Mcaster1StackSmith is a full-cycle Docker, Podman, and Kubernetes management platform with three UI layers on one C++ compiled core — the evolved Celenite Stack architecture.

### Celenite Stack Architecture

The "C" in Celenite = C++. The compiled core owns HTTP/TLS, threading, auth, business logic, and Docker/K8s API clients. PHP renders the web admin. Qt renders the desktop app. The frontend is interchangeable.

```
C++ daemon ──┬── PHP 8.4 FPM (web admin on :9580)
             ├── REST API (/api/v1/* on :9580)
             └── Qt6 Desktop (connects to API — Phase 6)
```

Docker socket mount gives the containerized daemon full Docker API access to manage sibling containers.

### Three UI Layers

| Layer | Binary | Runs |
|-------|--------|------|
| C++ daemon | `mcaster1-stacksmith` | Inside Docker |
| PHP 8.4 FPM | FastCGI Unix socket | Inside Docker |
| Qt6 desktop | `Mcaster1StackSmith.app` | On host (Phase 6) |

---

## Git Policy

**Claude is restricted to `git add` + `git commit` ONLY.**

---

## Build & Run

```bash
docker-compose build && docker-compose up -d    # Full Celenite Stack
# Web UI: https://localhost:9580
# Login: dstjohn / changeme123
```

## Ports

| Port | Service |
|------|---------|
| 9580 | Web UI (HTTPS) |
| 9581 | API (HTTPS) |
| 13307 | MariaDB (mapped) |

## Database

- **Name:** `mcaster1_stacksmith` (19 tables)
- **NO FOREIGN KEY CONSTRAINTS**

## C++ API: `/api/v1/health`, containers, images, volumes, networks, docker/info + start/stop/restart/remove/logs/inspect/stats

## PHP Pages: 16 — login, dashboard, containers, images, volumes, networks, compose, kubernetes, registries, nginx, packages, credentials, alerts, audit, users, settings

## Phase 1: COMPLETE — C++ daemon + PHP web + DB + auth + Docker API + 16 pages

## Rules

- NO foreign key constraints
- NO exit()/die() — use return
- Prepared statements for ALL SQL
- h() for ALL HTML output
- JSON-only API responses
- Credentials encrypted at rest (AES-256-GCM)
- Audit log on every action
- Never destroy Docker VMs without permission
