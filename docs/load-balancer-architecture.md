# StackSmith Load Balancer Architecture — BTHL Private Cloud

## Overview

Full AWS-equivalent load balancing stack built on open source.
All managed through StackSmith UI + C++ daemon API.

```
                    ┌─────────────────────────────────────┐
                    │         StackSmith Control Plane     │
                    │  C++ daemon writes configs + reloads │
                    │  PHP UI manages rules + monitors     │
                    └────┬────────┬────────┬────────┬─────┘
                         │        │        │        │
                    ┌────▼──┐ ┌───▼───┐ ┌──▼──┐ ┌──▼──────┐
                    │HAProxy│ │OpenRes│ │Varn │ │ Traefik │
                    │       │ │  ty   │ │ish  │ │         │
                    │ELB v1 │ │ALB v2 │ │CDN  │ │Discovery│
                    │NLB v3 │ │API GW │ │Cache│ │Dashboard│
                    └───────┘ └───────┘ └─────┘ └─────────┘
```

---

## Phase 1 — OpenResty (ALB v2 + API Gateway)
**Timeline: Immediate**
**Replaces: AWS ALB, AWS API Gateway**

### What
- Replace plain nginx on mc1desktop with OpenResty (nginx + LuaJIT)
- All existing nginx configs carry over unchanged
- Add Lua-powered features: JWT auth, rate limiting, request routing, canary

### Install
```bash
# On mc1desktop (Debian/Ubuntu)
apt install openresty
# Takes over /usr/local/openresty/ — runs as drop-in nginx replacement
# Existing nginx sites-enabled configs are compatible
```

### Config Structure
```
/opt/stacksmith/lb/
├── openresty/
│   ├── nginx.conf              ← main config (worker procs, includes)
│   ├── conf.d/
│   │   ├── upstreams.conf      ← backend server pools
│   │   ├── ssl.conf            ← TLS certs (our wildcards)
│   │   └── lua-init.conf       ← Lua module loading
│   ├── sites/
│   │   ├── stacksmith.conf     ← per-service virtual hosts
│   │   ├── grafana.conf
│   │   ├── vault.conf
│   │   ├── keycloak.conf
│   │   └── ...
│   └── lua/
│       ├── auth.lua            ← JWT/OIDC validation (Keycloak)
│       ├── rate_limit.lua      ← per-IP / per-user rate limiting
│       ├── routing.lua         ← weighted routing, A/B, canary
│       ├── waf.lua             ← basic WAF rules (SQLi, XSS)
│       ├── metrics.lua         ← Prometheus metrics exporter
│       └── api_gateway.lua     ← request transform, header inject
```

### StackSmith Integration
- C++ daemon writes config files to `/opt/stacksmith/lb/openresty/`
- C++ daemon calls `openresty -s reload` after config change
- PHP UI at `/loadbalancers.php` manages:
  - Upstreams (add/remove/weight backend servers)
  - Routes (host/path → service mapping)
  - Middlewares (auth, rate-limit, headers)
  - SSL certs
  - Lua script management

### API Endpoints (C++ daemon)
```
/api/v1/lb/upstreams          GET/POST — list/create upstream pools
/api/v1/lb/upstreams/{name}   PUT/DELETE — update/remove upstream
/api/v1/lb/routes             GET/POST — list/create routes
/api/v1/lb/routes/{name}      PUT/DELETE — update/remove route
/api/v1/lb/middlewares        GET/POST — list/create middleware configs
/api/v1/lb/reload             POST — reload OpenResty
/api/v1/lb/status             GET — upstream health, connection stats
/api/v1/lb/certs              GET/POST — TLS certificate management
```

### Database Tables
```sql
CREATE TABLE lb_upstreams (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    lb_type ENUM('openresty','haproxy','varnish') NOT NULL DEFAULT 'openresty',
    strategy ENUM('round-robin','weighted','ip-hash','least-conn') DEFAULT 'round-robin',
    health_check_path VARCHAR(200) DEFAULT '/',
    health_check_interval INT DEFAULT 10,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_name (name)
);

CREATE TABLE lb_backends (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    upstream_id INT UNSIGNED NOT NULL,
    address VARCHAR(200) NOT NULL,
    port INT NOT NULL DEFAULT 80,
    weight INT DEFAULT 1,
    max_fails INT DEFAULT 3,
    status ENUM('active','down','maintenance') DEFAULT 'active',
    KEY idx_upstream (upstream_id)
);

CREATE TABLE lb_routes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    match_host VARCHAR(200) DEFAULT NULL,
    match_path VARCHAR(200) DEFAULT NULL,
    upstream_id INT UNSIGNED NOT NULL,
    tls_enabled TINYINT(1) DEFAULT 1,
    middlewares_json TEXT DEFAULT NULL,
    priority INT DEFAULT 0,
    UNIQUE KEY uq_name (name)
);

CREATE TABLE lb_certs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    domain VARCHAR(200) NOT NULL,
    cert_path VARCHAR(500) NOT NULL,
    key_path VARCHAR(500) NOT NULL,
    expires_at DATETIME DEFAULT NULL,
    auto_renew TINYINT(1) DEFAULT 0,
    UNIQUE KEY uq_domain (domain)
);
```

---

## Phase 2 — HAProxy (ELB Classic v1 + NLB v3)
**Timeline: After Phase 1 is stable**
**Replaces: AWS Classic Load Balancer, AWS Network Load Balancer**

### What
- L4 TCP/UDP load balancing for non-HTTP services
- Database connection pooling (MySQL, PostgreSQL read replicas)
- Redis/Valkey cluster proxy
- Raw TCP services (SMTP, custom protocols)
- High-performance L4 with kernel bypass options

### Install
```bash
# Podman container on mc1desktop
podman run -d --name haproxy --network host --restart always \
  -v /opt/stacksmith/lb/haproxy/haproxy.cfg:/usr/local/etc/haproxy/haproxy.cfg:ro \
  docker.io/haproxytech/haproxy-debian:3.2

# Or bare metal for performance
apt install haproxy
```

### Config Structure
```
/opt/stacksmith/lb/
├── haproxy/
│   ├── haproxy.cfg             ← main config
│   ├── backends/
│   │   ├── mysql-readers.cfg   ← MySQL read replica pool
│   │   ├── redis-cluster.cfg   ← Redis/Valkey proxy
│   │   └── tcp-services.cfg   ← custom TCP services
│   └── maps/
│       └── domain-backend.map ← domain → backend mapping
```

### Use Cases
```
# L4: MySQL read replicas
frontend mysql_read
    bind *:3307
    default_backend mysql_readers

backend mysql_readers
    balance roundrobin
    server db1 10.3.3.100:3306 check
    server db2 10.3.3.101:3306 check
    server db3 10.3.3.102:3306 check

# L4: Redis cluster
frontend redis_proxy
    bind *:6380
    default_backend redis_cluster

backend redis_cluster
    balance first
    server redis1 10.3.3.110:6379 check
    server redis2 10.3.3.111:6379 check backup
```

### StackSmith Integration
- C++ daemon writes haproxy.cfg sections
- C++ daemon calls `haproxy -sf $(pidof haproxy)` for seamless reload
- HAProxy stats socket at `/var/run/haproxy.sock` for real-time metrics
- PHP UI shows: backend health, connection counts, request rates, error rates

### API Endpoints (C++ daemon)
```
/api/v1/lb/haproxy/status      GET — stats from stats socket
/api/v1/lb/haproxy/backends    GET/POST — L4 backend pools
/api/v1/lb/haproxy/frontends   GET/POST — L4 listeners
/api/v1/lb/haproxy/reload      POST — seamless config reload
```

---

## Phase 3 — Varnish (CDN + Cache Layer)
**Timeline: After Phase 2**
**Replaces: AWS CloudFront, ElastiCache for HTTP**

### What
- HTTP response cache in front of OpenResty
- Cache MinIO S3 objects for CDN-like delivery
- Cache API responses with TTL rules
- ESI (Edge Side Includes) for partial page caching
- Purge API for cache invalidation from StackSmith

### Architecture
```
Client → Varnish (:80/:443) → OpenResty → Backend Services
                                        → MinIO S3
```

### Install
```bash
apt install varnish
# Listens on :6081 by default
# Sits in front of OpenResty for cacheable traffic
```

### Config Structure
```
/opt/stacksmith/lb/
├── varnish/
│   ├── default.vcl             ← main VCL config
│   ├── backends.vcl            ← backend definitions
│   ├── cache-rules.vcl         ← per-path cache TTL rules
│   └── purge-acl.vcl           ← who can purge (StackSmith IP)
```

### VCL Example
```vcl
# Cache S3 public bucket content for 1 hour
sub vcl_recv {
    if (req.url ~ "^/cdn/") {
        set req.backend_hint = s3_backend;
        return (hash);
    }
}

sub vcl_backend_response {
    if (bereq.url ~ "^/cdn/") {
        set beresp.ttl = 1h;
        set beresp.grace = 24h;
    }
}

# Purge API
sub vcl_recv {
    if (req.method == "PURGE") {
        if (!client.ip ~ purge_acl) { return (synth(403, "Forbidden")); }
        return (purge);
    }
}
```

### StackSmith Integration
- C++ daemon writes VCL configs
- C++ daemon calls `varnishadm vcl.load` + `vcl.use` for hot swap
- Purge via `varnishadm ban req.url ~ <pattern>`
- `varnishstat` for metrics → Prometheus

### API Endpoints (C++ daemon)
```
/api/v1/lb/cache/status        GET — hit rate, object count, memory usage
/api/v1/lb/cache/purge         POST — purge by URL pattern
/api/v1/lb/cache/rules         GET/POST — cache TTL rules
/api/v1/lb/cache/ban           POST — ban expression
```

---

## Phase 4 — Traefik (Service Discovery + Dashboard)
**Timeline: Keep running alongside, enhance integration**
**Replaces: AWS Service Discovery, Route 53 health checks**

### What
- Already running at lb.mcaster1.local:9080
- Keep as the service discovery layer + health dashboard
- File provider watches `/opt/traefik/dynamic/` for changes
- StackSmith writes service definitions, Traefik auto-discovers

### Enhanced Role
- HTTP provider: Traefik polls `https://stacksmith.mcaster1.local:9580/api/v1/lb/traefik-config` for its config
- StackSmith becomes Traefik's control plane
- Traefik handles the routing decisions, OpenResty handles the heavy lifting

### API Endpoints (C++ daemon)
```
/api/v1/lb/traefik/config      GET — serve dynamic config for Traefik HTTP provider
/api/v1/lb/traefik/routers     GET — list Traefik routers (proxied from Traefik API)
/api/v1/lb/traefik/services    GET — list Traefik services
```

---

## Phase 5 — StackSmith UI (Unified LB Management)
**Timeline: Parallel with all phases**

### Pages
```
/loadbalancers.php          ← Dashboard: all LBs, health, metrics
/lb-upstreams.php           ← Backend pool management (all LB types)
/lb-routes.php              ← Route/rule management
/lb-certs.php               ← TLS certificate management
/lb-cache.php               ← Varnish cache status + purge
/lb-api-gateway.php         ← OpenResty Lua API gateway rules
/lb-waf.php                 ← WAF rules management
```

### Dashboard Widgets
- Total requests/sec across all LBs
- Cache hit ratio (Varnish)
- Backend health matrix (all upstreams, all LBs)
- Active connections by LB type
- Error rate by service
- Certificate expiry countdown
- Top requested URLs
- Geographic distribution (if external traffic)

---

## Phase 6 — AWS ELB-Equivalent Feature Matrix

| AWS Feature | Phase | Our Implementation |
|---|---|---|
| **CLB (Classic)** | P2 | HAProxy L4+L7 mode |
| **ALB (v2)** | P1 | OpenResty L7 with Lua routing |
| **NLB (v3)** | P2 | HAProxy L4 TCP/UDP |
| **API Gateway** | P1 | OpenResty + Lua (auth, transform, throttle) |
| **CloudFront CDN** | P3 | Varnish HTTP cache |
| **WAF** | P1 | OpenResty + Lua WAF rules |
| **ACM (cert mgmt)** | P1 | Our 4-tier PKI + StackSmith cert manager |
| **Route 53 health** | P4 | Traefik health checks |
| **Service Discovery** | P4 | Traefik file/HTTP provider |
| **Global Accelerator** | P2 | HAProxy with multiple frontends |
| **Target Groups** | P1+P2 | Upstream pools (OpenResty + HAProxy) |
| **Sticky Sessions** | P1 | OpenResty Lua session affinity |
| **Connection Draining** | P2 | HAProxy slow-start + drain |
| **Cross-zone LB** | P2 | HAProxy with multi-VLAN backends |

---

## Traffic Flow (All Phases Complete)

```
Internet / LAN Client
        │
        ▼
┌─── Varnish (Phase 3) ───┐     Cache HIT → serve immediately
│   HTTP Cache Layer       │     Cache MISS ↓
└──────────┬───────────────┘
           ▼
┌─── OpenResty (Phase 1) ──┐
│   L7 Routing              │
│   API Gateway (Lua)       │──→ Auth check (Keycloak JWT)
│   WAF (Lua)               │──→ Rate limit
│   SSL Termination         │──→ Request transform
└──────────┬───────────────┘
           ▼
     ┌─────┴─────┐
     │  Backend   │
     │  Router    │
     └──┬──┬──┬──┘
        │  │  │
   ┌────┘  │  └────┐
   ▼       ▼       ▼
 KVM VM  K8s Pod  Podman
 Pool    Service  Container

For L4 (non-HTTP):
Client → HAProxy (Phase 2) → TCP Backend Pool
```

---

## StackSmith C++ Daemon Additions

```cpp
// New API routes in dispatcher
if (req.path == "/api/v1/lb/upstreams") return api_lb_upstreams(req);
if (req.path == "/api/v1/lb/routes") return api_lb_routes(req);
if (req.path == "/api/v1/lb/reload") return api_lb_reload(req);
if (req.path == "/api/v1/lb/status") return api_lb_status(req);
if (req.path == "/api/v1/lb/cache/purge") return api_lb_cache_purge(req);
if (req.path == "/api/v1/lb/haproxy/status") return api_lb_haproxy_status(req);

// Config generators
void generate_openresty_config(const LBConfig& cfg);  // writes nginx.conf + upstream blocks
void generate_haproxy_config(const LBConfig& cfg);     // writes haproxy.cfg
void generate_varnish_vcl(const LBConfig& cfg);        // writes default.vcl
void generate_traefik_dynamic(const LBConfig& cfg);    // writes services.yaml
```

---

## Port Allocation

| Service | Port | Protocol |
|---|---|---|
| OpenResty HTTP | 80 | HTTP → redirect to 443 |
| OpenResty HTTPS | 443 | HTTPS (TLS termination) |
| HAProxy Stats | 8404 | HTTP (stats dashboard) |
| HAProxy MySQL LB | 3307 | TCP |
| HAProxy Redis LB | 6380 | TCP |
| Varnish HTTP | 6081 | HTTP (cache layer) |
| Varnish Admin | 6082 | CLI |
| Traefik Dashboard | 9080 | HTTP |
| Traefik HTTPS | 8443 | HTTPS (service discovery) |
| StackSmith | 9580 | HTTPS (management UI) |

---

## Implementation Order

1. **Phase 1a**: Install OpenResty, migrate nginx configs, verify everything works
2. **Phase 1b**: Add first Lua module (JWT auth via Keycloak)
3. **Phase 1c**: StackSmith UI for upstream/route management
4. **Phase 2a**: Deploy HAProxy for first L4 use case (MySQL read replicas or Redis)
5. **Phase 2b**: StackSmith UI for HAProxy backends
6. **Phase 3a**: Deploy Varnish in front of OpenResty for S3 CDN content
7. **Phase 3b**: StackSmith cache management UI
8. **Phase 4**: Wire Traefik HTTP provider to StackSmith API
9. **Phase 5**: Unified dashboard showing all LB types in one view
10. **Phase 6**: Feature parity checklist vs AWS ELB/ALB/NLB/API GW
