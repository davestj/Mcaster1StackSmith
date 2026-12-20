# Samurai — Threat AI Intel Platform (StackSmith Backend Security Warrior)

**Codename:** **Samurai**
**Maintainer:** Dave St. John <davestj@gmail.com>
**Date:** 2026-04-24
**Status:** DRAFT — propose-only. No code, no scaffolding until Dave signs off Section 1.
**Lives in:** Mcaster1StackSmith — new pages under MC1 Net + new "Samurai" top-level zone in the mega-menu.

> The samurai's discipline isn't speed — it's never being surprised. Samurai is the always-watching backend that turns every log line, agent heartbeat, mail score, and K8s event into a single, AI-graded risk picture across homelab + public cloud.

---

## Executive summary

Samurai is the unified Threat AI Intel platform inside StackSmith. It pulls signals from every existing telemetry source we already run (Graylog, OpenSearch, Loki, rspamd, AlertManager, stacksmith-agent pusher events, AD security events, BIND query logs, SSH auth, container/pod events) and grades them through a layered AI inference stack. Inference runs on **local Ollama** wherever the agent detects it (mc1desktop, ovh-us-east now; spreadable to others), plus a dedicated **AI storehouse and inference hub on SPIRITWALKER** (10.3.3.229) — CPU-based by default, GPU-augmented if SPIRITWALKER has a GPU. Output is a **mega-dashboard** showing global posture, drill-downs per sector (mail, K8s, AD, SSH, DNS, fleet, public-cloud, web), an event-viewer pane (Windows-EV-style) for raw unified events, and per-entity threat scores (host / user / IP / domain / message / pod / container) with ESET-grade letter badges and probability bars. Implementation runs in 7 phases (S0–S6) over ~10 weeks, with each phase shippable independently.

---

## 0. Decisions Needed From Dave (TOP)

Nothing below is implemented until at least D1, D2, D3, and D6 are decided.

| # | Decision | Recommendation | Alternative(s) | Why it matters |
|---|----------|----------------|----------------|----------------|
| **D1** | SPIRITWALKER's role: pure AI storehouse + inference hub, OR also a log archive node? | **Both.** AI inference + warm-tier log archive (90-day retention). | Inference-only (cleaner but wastes the box's disk) | One trip to that VM for both saves a host. |
| **D2** | GPU-or-CPU on SPIRITWALKER | **Detect first** via `stacksmith-agent /profile` + `nvidia-smi` / `lspci`. If GPU present, install CUDA + Ollama with GPU offload. If not, run CPU-only with quantized models (Q4_K_M). | Force GPU (forces Dave to buy a card) | Self-adapting. |
| **D3** | Default Ollama model set | **CPU baseline:** `llama3.2:3b`, `phi3:mini`, `qwen2.5:3b`, `gemma2:2b`. **GPU augmented:** `llama3.1:8b`, `qwen2.5:7b`, `mistral-nemo:12b`. **Embeddings:** `nomic-embed-text`. **Security-tuned:** track `whiterabbit-neo` if Ollama has it; otherwise prompt-tune llama3.1:8b. | One-model-only (loses task specialization) | Different models for classification vs RAG vs reasoning. |
| **D4** | Model auto-update policy | **Pinned tags + manual bump** (Dave triggers from UI). NEVER auto-pull a new tag — model behavior changes silently. | Auto-pull (cheap but fragile) | Reproducibility. |
| **D5** | Where does the inference orchestrator run? | **Inside the existing StackSmith C++ daemon** as a new module — talks to Ollama HTTP APIs over the agent fabric. No new daemon. | Separate Samurai daemon (more infra) | Avoids the BackDraft-disaster pattern. |
| **D6** | Log ingestion topology | **Pull-based.** Samurai polls Graylog / Loki / rspamd / AlertManager / agent pusher / Windows event log on mc1desktop. **No new collectors on every host.** | Push-based (every host runs a new shipper — extra moving parts) | Reuses existing pipelines. |
| **D7** | Storage of raw events vs scored events | **Tiered:** raw events stay in their original store (Graylog/Loki/etc.); Samurai stores only **scored events** + **embeddings** in `mcaster1_samurai` schema with 90d retention + indefinite daily rollup. | Re-ingest everything (storage explosion) | Saves disk, keeps the existing tooling primary. |
| **D8** | Mega-dashboard on its own page or its own zone? | **New top-level zone "Samurai"** in the StackSmith header mega-menu, next to MC1 Net / MC1 Comms / MC1 Obs. With sub-pages: Dashboard / Sectors / Events / Entities / Models / Threat Intel / Settings. | Squeeze under MC1 Obs (cluttered) | Clear identity. |
| **D9** | Data exfil to external threat intel feeds? | **Pull-only, never push.** We pull MalwareBazaar / URLhaus / abuse.ch / OTX (free tiers). We never send our event data outside. | Bidirectional (privacy risk) | Default-secure. |
| **D10** | Risk score scale | **Same ESET-grade ladder as the webmail threat scoring** (A+ → F, 0–100) for visual consistency across the platform. | Different scale (cognitive overhead) | Unified UX. |
| **D11** | Do we install Ollama on every fleet host (`agent_enabled=1` host) or only specific roles? | **Only specific roles.** SPIRITWALKER (storehouse), mc1desktop (already has it), ovh-us-east (already has it), mc1-monitor (proximity to metrics). Other hosts call into the storehouse. | Install everywhere (RAM + bandwidth waste) | Inference-as-a-service from one node. |
| **D12** | AD/Windows security event source on mc1desktop | **WinRM + winexe pull** of Security event log, scoped to logon/logoff/lockout/Kerberos/policy-change events. Pulled by Samurai every 60s. | Push via `winlogbeat` (yet another daemon) | We already have Windows access via the AD path. |
| **D13** | Quarantine actions | **Recommend only, never auto-quarantine in v1.** Samurai produces "suggested action" cards — Dave (or maintenance group) clicks Approve/Reject. | Auto-quarantine high-confidence threats | Avoid auto-shooting a real user from AD. |

---

## 1. Architecture

### 1.1 Component map

```
                   ┌─────────────────────────────┐
                   │   StackSmith (mc1desktop)   │
                   │   Web UI :9580              │
                   │   ┌─────────────────────┐   │
                   │   │  Samurai zone       │   │
                   │   │  (new mega-menu)    │   │
                   │   │  - Dashboard         │   │
                   │   │  - Sectors           │   │
                   │   │  - Events            │   │
                   │   │  - Entities          │   │
                   │   │  - Threat Intel      │   │
                   │   │  - Models            │   │
                   │   │  - Settings          │   │
                   │   └─────────────────────┘   │
                   │   ┌─────────────────────┐   │
                   │   │ Samurai Engine      │   │
                   │   │ (in C++ daemon)     │   │
                   │   │ - poll loops        │   │
                   │   │ - score pipeline    │   │
                   │   │ - inference proxy   │   │
                   │   │ - rules engine      │   │
                   │   └──────────┬──────────┘   │
                   │              │              │
                   │   mcaster1_samurai (DB)     │
                   └──────────────┼──────────────┘
                                  │
        ┌─────────────────────────┼─────────────────────────┐
        │                         │                         │
        ▼                         ▼                         ▼
 ┌───────────────┐         ┌────────────────┐       ┌──────────────────┐
 │ SPIRITWALKER  │         │ mc1desktop     │       │ ovh-us-east      │
 │ 10.3.3.229    │         │ Ollama already │       │ Ollama already   │
 │ AI Storehouse │         │ (detect+use)   │       │ (detect+use)     │
 │ + Hub         │         └────────────────┘       └──────────────────┘
 │ - Ollama      │
 │ - models      │
 │ - embed db    │
 │ - YARA rules  │
 │ - threat DB   │
 │ - 90d archive │
 └───────────────┘
        ▲
        │ (every fleet host calls SPIRITWALKER if local Ollama absent)
        │
 ┌──────┴───────────┬───────────────┬────────────────┐
 │ stacksmith-agent │ stacksmith-   │ stacksmith-    │   ... (rest of fleet)
 │ /system/ollama   │ agent         │ agent          │
 │ on every host    │               │                │
 └──────────────────┴───────────────┴────────────────┘

         (signals flow inward to Samurai Engine)
```

### 1.2 Inference fan-out logic

When Samurai needs to score an event:

1. Look at the **event origin host**.
2. If that host's `system/ollama` reports `installed: true && running: true` AND the requested model is locally available, run inference there (lowest latency).
3. Otherwise, fall through to the **storehouse priority list**: SPIRITWALKER → mc1desktop → ovh-us-east. First one available with the model wins.
4. If ALL storehouses are down, score using **deterministic-only signals** (rspamd score, AlertManager labels, regex rules) and mark the event `ai_unavailable=true`. The dashboard surfaces this prominently.

This is identical in shape to how the existing `mailAgent()` helper picks an endpoint — extend the pattern.

### 1.3 SPIRITWALKER bring-up sequence (auto-detect, config-driven)

| Step | Action | Tool |
|---|---|---|
| 1 | Probe `/profile` + `/host/resources` from stacksmith-agent | existing endpoints |
| 2 | If `nvidia-smi` present in `/profile`: `gpu_class = nvidia`. If `lspci | grep -i amd`: `gpu_class = amd`. Else: `cpu_only`. | new `/system/gpu` endpoint (optional) |
| 3 | Install Ollama via official installer if absent | `curl -fsSL https://ollama.com/install.sh | sh` (Dave-approved path) |
| 4 | Pre-pull D3 model set; tag-pinned. | `ollama pull llama3.2:3b` etc. |
| 5 | Configure systemd: `OLLAMA_HOST=0.0.0.0:11434` so other hosts can call it. Restrict via firewall to homelab subnets only. | `/etc/systemd/system/ollama.service.d/override.conf` |
| 6 | Open port 11434 to 10.3.3.0/23, 10.5.5.0/23 (homelab). NEVER public. | nftables / firewalld |
| 7 | Add SPIRITWALKER as `samurai_storehouse=1` in StackSmith DB | new column |
| 8 | Run smoke prompt; record latency. | new `/samurai/inference/smoke` endpoint |

Dave confirms each step before execution per the never-decide-infra-alone rule.

---

## 2. Signal sources — full inventory

Every input Samurai consumes today or in this plan:

| Source | Where | Pull method | Cadence | Sector |
|--------|-------|-------------|---------|--------|
| **Graylog streams** | mc1-graylog (10.3.3.32) | Graylog REST `/api/search/universal/relative` | 30s | logs |
| **Loki / mc1-logs** | mc1-logs (10.3.3.230) | LogQL `/loki/api/v1/query_range` | 30s | logs |
| **OpenSearch** (on mc1-logs per memory) | mc1-logs | `_search` API | 60s | logs |
| **rspamd /history + /symbols** | mc1-mail, ovh-us-east | already plumbed via `/mail/spam/history` | 60s | mail |
| **AlertManager** | mc1ks (`10.3.3.4:30903`), mcaster1k8 | `/api/v2/alerts` | 30s | k8s |
| **stacksmith-agent pusher events** | every host with agent | StackSmith already receives these | live | fleet |
| **AD Security events** | mc1desktop | WinRM XPath query of Security log | 60s | ad |
| **AD audit (samba)** | mc1desktop | parse `samba` log + `wbinfo --ping` | 60s | ad |
| **BIND query log** | OVH primary + secondary BIND (per `project_public_dns.md`) | rsync log slice + tail | 60s | dns |
| **SSH auth.log** | every Linux host | agent `/mail/logs?log=auth` (extend to general `/system/logs`) | 60s | ssh |
| **K8s audit logs** | mc1ks + mcaster1k8 | kube-apiserver audit policy → file → agent tail | 60s | k8s |
| **Container runtime events** | every host with containerd/docker | agent extension `/containers/events` | 60s | containers |
| **Argo CD app sync events** | mc1ks | Argo CD API `/api/v1/stream/applications` | 30s | gitops |
| **Public DNS query anomalies** | OVH BIND | parse, attribute to source IP | 60s | dns |
| **MetalLB / ingress events** | mc1ks | K8s events + mc1ks-admin | 60s | k8s |
| **mail queue + dovecot auth fails** | mc1-mail, ovh-us-east | already in `/mail/status`, extend with `/mail/auth-fails` | 60s | mail |
| **Cert expiry (CA + LE)** | scheduled task in StackSmith | scan `/etc/ssl/**` via agent `/system/cert-watch` | daily | pki |
| **External threat intel** | abuse.ch, MalwareBazaar, URLhaus, OTX (AlienVault), VirusTotal free | pull on schedule + cache | hourly | external |

All pulled by **Samurai's poll loop in the StackSmith C++ daemon**. Push-based ingestion is **not** introduced (per D6).

---

## 3. AI inference layer

### 3.1 Detection — already shipped today

We already shipped `/system/ollama` in the agent (homelab + cloud). It returns:

```json
{
  "installed": true,
  "running": true,
  "host": "http://127.0.0.1:11434",
  "version": "0.x.y",
  "models": ["llama3.2:3b", "nomic-embed-text", ...]
}
```

Samurai polls every host with `agent_enabled=1` once a minute and caches into `mcaster1_samurai.host_inference`.

### 3.2 Storehouse — SPIRITWALKER

Dedicated Ollama endpoint `http://spiritwalker.bthlcorp.local:11434` (firewalled to homelab). Stores:

- Pre-pulled model set (D3).
- Embedding index of last 90d of scored events (`pgvector`-compatible store on a sidecar Postgres OR sqlite-vss for simplicity).
- YARA rule packs (Florian Roth open rules + ReversingLabs OS) — synced nightly via cron.
- Local threat intel cache (MalwareBazaar / URLhaus signatures, refreshed hourly).
- Optional: 90d warm-tier log archive (per D1).

### 3.3 Adaptive inference selection

Single helper in the StackSmith daemon:

```cpp
struct InferenceTarget {
    std::string host;
    int port;
    std::vector<std::string> models;
    int latency_ms;
    bool busy;
};

InferenceTarget pick_target(const std::string& required_model,
                            const std::string& origin_host);
```

Selection order:

1. Origin host's local Ollama (zero hop).
2. SPIRITWALKER (homelab storehouse).
3. mc1desktop (fallback hub).
4. ovh-us-east (last resort if homelab is offline — careful with cross-WAN bandwidth).
5. None → mark `ai_unavailable=true`.

### 3.4 Models per task

| Task | Default model | Why |
|---|---|---|
| Classification (e.g. is-this-phish) | `phi3:mini` | Fast, cheap, decent zero-shot |
| Reasoning (multi-signal correlation) | `llama3.2:3b` (CPU) / `llama3.1:8b` (GPU) | Best free chain-of-thought |
| Embeddings (semantic search, dedup) | `nomic-embed-text` | 768d, fast, free |
| Summarization (alert digests) | `qwen2.5:3b` (CPU) / `qwen2.5:7b` (GPU) | Strong summarization |
| Code-review-of-config (suspicious K8s manifests) | `qwen2.5-coder:7b` (GPU) | Code-tuned |

Per Decision D4, all tags pinned. Model bumps via UI button only.

### 3.5 Prompt library

Stored in `mcaster1_samurai.prompts` — versioned, signed, gated behind maintenance group for edits. Each prompt has: `name`, `template`, `model_required`, `expected_output_schema (JSON)`, `version`, `created_by`, `is_active`.

Hard rule: **every model output that influences a decision is JSON-schema-validated.** Free-text replies are quarantined.

---

## 4. Scoring pipeline

### 4.1 Per-event flow

```
ingest(event) →
  classify(sector)                      // mail|k8s|ad|ssh|dns|fleet|gitops|pki|web
  → enrich(entity_lookups)              // user, host, IP, domain, hash, asn
  → deterministic_score                 // rule packs (regex, YARA-meta, threshold counters)
  → ai_score (if signal warrants)       // pick model per task above
  → aggregate(score, factors[])
  → grade A+|A|B|C|D|F                  // same ladder as webmail
  → persist to mcaster1_samurai.events_scored
  → fan-out:
       - per-sector dashboard
       - global mega-dashboard tile
       - per-entity history
       - alert if grade ≥ D OR delta > threshold
```

### 4.2 Entity model

Every event resolves to one or more **entities**:

- `host` (FQDN or IP)
- `user` (AD UPN, Linux user, K8s SA, mail address)
- `ip`
- `domain`
- `hash` (SHA256 of attachment, container image, certificate)
- `pod` / `container` / `image`

Entity threat scores are rolling — last 90d weighted average (recent events weighted more). One row per entity in `mcaster1_samurai.entities` with `current_score`, `current_grade`, `score_30d`, `score_90d`, `last_event_at`, `total_events`, `tags[]`.

### 4.3 Sector scoring

Each **sector** has a posture score. Computed every 60s from the worst-N entities + recent event volume + deterministic checks (e.g. expired cert in `pki` = -10; etcd quorum loss in `k8s` = -50).

Sectors covered:

- **Mail** — rspamd score, DKIM/SPF/DMARC pass rate, queue depth, dovecot auth fails, attachment AV verdicts
- **K8s** — pod restarts, image-pull failures, failed admission, CrashLoopBackOff, etcd health, certificate expiry, RBAC mutations
- **AD** — failed logon spikes, privilege grants, GPO changes, domain controller health
- **SSH** — auth failures by IP, novel keys, root login attempts
- **DNS** — query anomalies, NXDOMAIN spikes, resolution to known-bad domains
- **Fleet** — agent heartbeat misses, disk thresholds, swap status, kubelet status (mc1ks rebuilds-recent)
- **GitOps** — Argo sync health, drift, unexpected manifests
- **PKI** — cert expiry, weak ciphers, mismatched SAN
- **Web** — public-facing 5xx spikes, ingress 4xx anomalies, MetalLB IP flapping
- **External** — threat intel hits on our IPs/domains/hashes

---

## 5. The Mega Dashboard

`/samurai/dashboard.php` — single pane of glass. Layout (responsive, 12-col grid):

```
┌─────────────────────────────────────────────────────────────────────┐
│ SAMURAI — Global Posture                                  [refresh] │
│ ┌──────┐ ┌──────┐ ┌──────┐ ┌──────┐  ┌───────────────────────────┐  │
│ │ Mail │ │ K8s  │ │ AD   │ │ SSH  │  │  Threat-Score Heatmap     │  │
│ │  A   │ │  B   │ │  A+  │ │  C   │  │  (sector × hour, 24h)     │  │
│ └──────┘ └──────┘ └──────┘ └──────┘  │  green/amber/red gradient │  │
│ ┌──────┐ ┌──────┐ ┌──────┐ ┌──────┐  └───────────────────────────┘  │
│ │ DNS  │ │Fleet │ │ PKI  │ │ Web  │                                 │
│ │  A   │ │  A   │ │  D   │ │  A   │  Top-10 Entities at Risk:       │
│ └──────┘ └──────┘ └──────┘ └──────┘  - dstjohn@... (D, 64)           │
│                                       - mc1-mail (B, 24)             │
│ ┌─────────────────────────────────┐   - 192.168.x.y (D, 70)          │
│ │ Recent High-Severity Events    │                                   │
│ │ (table: time/sector/entity/    │   AI Status:                      │
│ │  grade/summary/quick-action)   │   - SPIRITWALKER online (8 models)│
│ └─────────────────────────────────┘   - mc1desktop online             │
│                                       - ovh-us-east online            │
│                                                                       │
│ Suggested Actions (gated by D13 — recommend-only):                    │
│  [ ] Quarantine attachment hash X  → Approve / Reject                 │
│  [ ] Cordon node mc1ks-node-2      → Approve / Reject                 │
│  [ ] Block IP 8.8.8.8              → Approve / Reject                 │
└─────────────────────────────────────────────────────────────────────┘
```

Sub-pages under the Samurai zone:

| Page | Route | Purpose |
|---|---|---|
| Dashboard | `/samurai/dashboard.php` | The above |
| Sectors | `/samurai/sectors.php` | Drill into one sector |
| Events | `/samurai/events.php` | Windows-EV-style filter/search across all unified events |
| Entities | `/samurai/entities.php` | All graded entities with history |
| Threat Intel | `/samurai/intel.php` | External feeds + local IOC store |
| Models | `/samurai/models.php` | Ollama model inventory across hosts; pull/upgrade buttons |
| Settings | `/samurai/settings.php` | Poll cadence, ingestion sources, model assignments, on-call |

### 5.1 Event Viewer (Windows-EV-style)

`/samurai/events.php` — rich filter UI:

- Time range presets (last 15m / 1h / 6h / 24h / 7d / 30d / custom)
- Multi-select: sector, severity (info/warn/error/critical/page), grade (A+→F), source, entity-type
- Free-text search (FTS5 on `mcaster1_samurai.events_scored.searchable_text`)
- "Pivot to entity" — click any entity → entity detail page with full timeline
- Saved searches (per user)
- Export (CSV, JSON)
- Maintenance-only: raw event JSON + AI prompt+response trace

---

## 6. Database schema (proposal)

Schema name: `mcaster1_samurai`. **No FK constraints** per project rule.

```sql
CREATE TABLE host_inference (
    host_id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    host_name      VARCHAR(255) NOT NULL,
    ip             VARCHAR(45)  NOT NULL,
    role           ENUM('storehouse','hub','client','none') DEFAULT 'none',
    ollama_installed TINYINT(1) NOT NULL DEFAULT 0,
    ollama_running TINYINT(1)   NOT NULL DEFAULT 0,
    ollama_version VARCHAR(64)  DEFAULT NULL,
    gpu_class      ENUM('nvidia','amd','none','unknown') DEFAULT 'unknown',
    gpu_detail     TEXT,
    models_json    TEXT,
    last_probe_at  DATETIME,
    INDEX idx_role (role),
    INDEX idx_running (ollama_running),
    INDEX idx_host (host_name)
);

CREATE TABLE prompts (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(100) NOT NULL UNIQUE,
    version       INT UNSIGNED NOT NULL DEFAULT 1,
    template      MEDIUMTEXT NOT NULL,
    model_required VARCHAR(100) NOT NULL,
    output_schema MEDIUMTEXT,
    is_active     TINYINT(1) NOT NULL DEFAULT 1,
    created_by    VARCHAR(255),
    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE events_scored (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fingerprint     CHAR(64) NOT NULL,
    source_kind     VARCHAR(32) NOT NULL,
    sector          ENUM('mail','k8s','ad','ssh','dns','fleet','gitops','pki','web','containers','external') NOT NULL,
    severity        ENUM('info','warn','error','critical','page') NOT NULL,
    score           SMALLINT UNSIGNED NOT NULL,
    grade           ENUM('A+','A','B','C','D','F') NOT NULL,
    title           VARCHAR(255) NOT NULL,
    summary         TEXT,
    raw_event_json  MEDIUMTEXT,
    factors_json    MEDIUMTEXT,
    ai_used         TINYINT(1) NOT NULL DEFAULT 0,
    ai_model        VARCHAR(100),
    ai_target_host  VARCHAR(255),
    ai_latency_ms   INT,
    ai_unavailable  TINYINT(1) NOT NULL DEFAULT 0,
    searchable_text MEDIUMTEXT,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_fp (fingerprint),
    INDEX idx_sector (sector),
    INDEX idx_grade (grade),
    INDEX idx_score (score),
    INDEX idx_created (created_at),
    FULLTEXT KEY ftx (searchable_text)
) ENGINE=InnoDB;

CREATE TABLE entities (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entity_type     ENUM('host','user','ip','domain','hash','pod','container','image','cert') NOT NULL,
    entity_value    VARCHAR(512) NOT NULL,
    current_score   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    current_grade   ENUM('A+','A','B','C','D','F') NOT NULL DEFAULT 'A+',
    score_30d       SMALLINT UNSIGNED DEFAULT 0,
    score_90d       SMALLINT UNSIGNED DEFAULT 0,
    last_event_at   DATETIME,
    total_events    INT UNSIGNED NOT NULL DEFAULT 0,
    tags_json       TEXT,
    notes           TEXT,
    INDEX idx_type_value (entity_type, entity_value(191)),
    INDEX idx_grade (current_grade),
    INDEX idx_score (current_score)
);

CREATE TABLE entity_event_links (
    entity_id   BIGINT UNSIGNED NOT NULL,
    event_id    BIGINT UNSIGNED NOT NULL,
    weight      DECIMAL(5,2) NOT NULL DEFAULT 1.00,
    PRIMARY KEY (entity_id, event_id),
    INDEX idx_event (event_id)
);

CREATE TABLE sector_posture (
    sector       ENUM('mail','k8s','ad','ssh','dns','fleet','gitops','pki','web','containers','external') NOT NULL,
    bucket_minute DATETIME NOT NULL,
    score        SMALLINT UNSIGNED NOT NULL,
    grade        ENUM('A+','A','B','C','D','F') NOT NULL,
    event_count  INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (sector, bucket_minute)
);

CREATE TABLE intel_iocs (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ioc_type      ENUM('ip','domain','url','hash_sha256','hash_md5','email','asn') NOT NULL,
    ioc_value     VARCHAR(512) NOT NULL,
    source        VARCHAR(64) NOT NULL,
    first_seen    DATETIME,
    last_seen     DATETIME,
    confidence    SMALLINT UNSIGNED DEFAULT 50,
    tags_json     TEXT,
    INDEX idx_type_value (ioc_type, ioc_value(191)),
    INDEX idx_source (source)
);

CREATE TABLE suggested_actions (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fingerprint   CHAR(64),
    action_type   VARCHAR(64) NOT NULL,
    target        VARCHAR(255) NOT NULL,
    rationale     TEXT,
    state         ENUM('pending','approved','rejected','expired','executed','failed') NOT NULL DEFAULT 'pending',
    suggested_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
    decided_by    VARCHAR(255),
    decided_at    DATETIME,
    executed_at   DATETIME,
    result        TEXT,
    INDEX idx_state (state),
    INDEX idx_fp (fingerprint)
);
```

Daily rollup table mirrors `alerts_daily_rollup` from the alerts plan.

---

## 7. Phased build order

### Phase S0 — Decisions + SPIRITWALKER hardware probe (1 day)

- Dave answers D1–D13.
- Run `stacksmith-agent /profile` + `/host/resources` against SPIRITWALKER; capture CPU/RAM/disk and (if reachable) GPU info.
- Decide CPU-vs-GPU model lineup based on result.

### Phase S1 — SPIRITWALKER bring-up + Ollama storehouse (3–4 days)

- Install Ollama on SPIRITWALKER per the section 1.3 sequence (Dave-confirmed steps).
- Pre-pull D3 model set (pinned tags).
- Open firewall to homelab subnets.
- Add `/system/ollama-storehouse` reporter to the agent (extends `/system/ollama`).
- Smoke a prompt round-trip from mc1desktop.

### Phase S2 — Schema + ingestion skeleton + first 2 sectors (1 week)

- `sql/010-samurai.sql` with the 7 tables in section 6.
- `mcaster1_samurai` schema created.
- New StackSmith zone "Samurai" with stub pages (Dashboard, Events, Entities, Models, Settings).
- Poll loops for **mail** + **fleet** sectors only (lowest risk to land first).
- Sector posture computation, entity scoring, event_scored persistence — all deterministic, no AI yet.
- Models page lists every host's Ollama state (already wired today).

### Phase S3 — AI inference layer + classification pipeline (1 week)

- Inference selection helper (section 3.3).
- Add 3 production prompts (phish-classify / k8s-event-summarize / ad-anomaly-explain).
- Wire AI score path on top of deterministic score for mail and fleet sectors.
- JSON-schema validation on every model output.
- Fallback to deterministic-only when AI unavailable; UI flag.

### Phase S4 — All remaining sectors + event viewer (2 weeks)

- Add poll loops for **k8s, ad, ssh, dns, gitops, pki, web, containers, external**.
- WinRM XPath query of mc1desktop Security log (per D12).
- BIND query log slicing on OVH primary/secondary.
- K8s audit log tailing on mc1ks + mcaster1k8.
- Argo CD app sync stream consumer.
- Threat intel feeds (MalwareBazaar, URLhaus, OTX, VT-free) populating `intel_iocs`.
- Build the **event viewer** UI (`/samurai/events.php`) with full filter + saved searches + entity pivot.

### Phase S5 — Mega Dashboard + Suggested Actions (1 week)

- Dashboard page with sector tiles, heatmap, top-10 entities, AI status, suggested-action cards.
- Suggested actions wired (recommend-only per D13). Approval triggers existing tooling (e.g. `kubectl cordon`, MetalLB IP-block, mail quarantine via existing `/mail/queue/action`).
- Per-entity drill-down page with full timeline + entity-level grade history.

### Phase S6 — Polish + tests + docs (1 week)

- Codeception E2E for every Samurai page.
- Load test poll loops (10× event volume).
- Runbook docs in `/Mcaster1StackSmith/docs/runbooks/samurai-*.md`.
- Maintenance UI: prompt editor, raw-event drill-down, AI prompt+response trace.
- Audit log for every score change, every suggested action, every approval.

**Critical path:** S0 → S1 → S2 → S3. S4–S6 can branch.

---

## 8. Theme & branding

The Samurai zone uses the existing StackSmith design system but with a distinct accent color (deep crimson `#7f1d1d` over the StackSmith navy) and a stylized samurai-helmet SVG icon for the mega-menu entry. Every Samurai page includes the same topbar/footer as the rest of StackSmith — no theme drift.

Tagline (UI footer): _"Watching, scoring, recommending — never surprised."_

---

## 9. Security posture for Samurai itself

Samurai is a privileged surface. Its own hardening:

- All Samurai routes gated behind StackSmith auth + maintenance-group check for write paths (model bumps, prompt edits, action approvals).
- Read-only dashboard accessible to any authenticated user.
- Audit log every: model bump, prompt edit, suggested-action decision, AI cache miss, deterministic-only fallback.
- Outbound calls to external feeds (abuse.ch, OTX, VT-free) go through a single egress proxy that logs every URL fetched.
- Ollama on SPIRITWALKER never bound to public IPs — strict firewall.
- API responses JSON-only (per `feedback_ajax_json_only.md`).
- All SQL prepared statements, `h()` for output, no FK per project rule.
- TLS-only between StackSmith ↔ agent ↔ SPIRITWALKER Ollama.

---

## 10. Open risks / unknowns

| # | Risk | Mitigation | Severity |
|---|------|------------|----------|
| R1 | SPIRITWALKER turns out to have no GPU AND insufficient CPU for 7B+ models. | CPU-only with Q4_K_M quantization; cap at 3B params; rely on prompt design for accuracy. | High |
| R2 | Ollama auto-update silently changes model behavior. | D4 = pinned tags + manual bump only. | Medium |
| R3 | Pulling Graylog / Loki / OpenSearch every 30s adds load. | Poll budget + adaptive backoff; record p95 latency per source; fall back to 60s if budget breached. | Medium |
| R4 | Event volume balloons `events_scored` table. | 90d retention + nightly rollup + monthly archive to flat-file on SPIRITWALKER. | Medium |
| R5 | AI hallucinates a "high-severity" event nobody can verify. | JSON-schema validation rejects ambiguous outputs; deterministic rules always carry equal weight; mandatory "show factors" tooltip on every score. | High |
| R6 | Cross-WAN inference (homelab calling ovh-us-east) saturates uplink. | Selection order keeps inference local first; cross-WAN inference disabled by default — opt-in toggle. | Medium |
| R7 | WinRM access to mc1desktop AD logs requires creds management. | Use AD service account + Kerberos; store creds in stacksmith-agent vault; rotate via existing Ansible playbooks. | Medium |
| R8 | Prompt injection from email bodies / log lines feeding the model. | All prompts use system-message + escaped-content separation; never concatenate raw event text into the prompt; always JSON-schema output. | High |
| R9 | Threat-intel feed rate limits hit. | Cache aggressively (24h for VT-free, 6h for OTX, 1h for abuse.ch); back off on 429. | Low |
| R10 | "Suggested actions" become a rubber-stamp UX (Dave clicks Approve without reading). | Require typed confirmation for actions affecting > N entities; show factors tooltip before Approve becomes clickable; rate-limit auto-recommendations of the same fingerprint. | Medium |
| R11 | False positives on the dashboard cause alert fatigue. | Per-entity tunable suppression; user-feedback loop (downvote → reduce future weight); "calibration mode" first 30d. | Medium |
| R12 | SPIRITWALKER itself goes down. | Selection logic falls through to mc1desktop / ovh-us-east; degraded-mode banner on dashboard; alert via the alerts pipeline. | Low |

---

## 11. Critical Files for Implementation

- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/agent/system_ollama.go` — already shipped; extends here for storehouse role + GPU detection
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/sql/010-samurai.sql` — NEW (the 7 tables in section 6)
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/web/samurai/` — NEW directory of pages
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/web/app/inc/header.php` — add Samurai zone to mega-menu
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/web/app/inc/samurai-engine.php` — NEW (PHP-side helpers; orchestrator runs in C++ daemon per D5)
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/docs/ALERTS_PLAN.md` — companion plan (Samurai uses the alerts dispatcher for grade≥D events)
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/docs/PHASE_2_WEBMAIL_PLAN.md` — webmail uses the same scoring ladder + threat-engine pipeline
