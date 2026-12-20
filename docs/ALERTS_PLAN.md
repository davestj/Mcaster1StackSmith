# Mcaster1StackSmith — Alerts & Routing Plan

**Maintainer:** Dave St. John (davestj@gmail.com)
**Date:** 2026-04-24
**Status:** Plan only — no code, no scaffolding. Per HARD RULE (`feedback_never_decide_infra_alone.md`), every "Decision" item below is awaiting Dave's call.

---

## Executive summary

The StackSmith ecosystem currently has two unconnected alert surfaces: `alerts.php` (a thin iframe wrapper around AlertManager at `10.3.3.4:30903`) and `mc1-notify.php` (an SNS-style topics/subscriptions/messages app with email + webhook fan-out). This plan unifies them into a single alerting pipeline owned by StackSmith, routing to two terminal channels: SMTP via `mc1-mail` (10.3.3.30, Postfix) and Chatter DMs (`mcaster1_chatter` DB on port 9560) keyed by AD identity from `bthlcorp.local` (DC: `mc1desktop`, 10.3.3.179).

The design introduces an `alerts` ingestion table, a `routing_rules` table (severity × source × owner-AD-account), a deterministic fingerprint dedup window (default 5 minutes), and on-call rotation support. Sources include AlertManager (mc1ks + mcaster1k8), mc1-monitor / mc1-graylog / mc1-logs, stacksmith-agent pusher events, mail server health (queue, rspamd), cert expiry, and cron failures. Chatter integration uses the existing `start_dm` and `messages/send` endpoints; AD-to-Chatter mapping joins on `users.email = AD UPN` with `irc_nick = sAMAccountName` as a fallback.

Rollout is four phases: (1) email-only with dedup, (2) Chatter DM wire-up, (3) on-call rotations + ack flows, (4) SMS escalation and group channels.

---

## 0. Decisions Needed From Dave (TOP)

These are the load-bearing calls. Nothing in the implementation phases below should be started until at least items 1, 2, 3, and 5 are answered.

| # | Decision | Default Recommendation | Why it matters |
|---|----------|-----------------------|----------------|
| **D1** | Where does the alert pipeline run? Same `mcaster1-stacksmith` C++ daemon, a sidecar PHP cron, or a new Go agent on mc1-monitor? | **PHP cron via the existing event scheduler (`scheduled_tasks` table from `005-event-scheduler.sql`) + an inline `app/api/alerts/index.php` ingest endpoint on port 9580.** No new daemon. | Avoids the BackDraft 2026-04-24 trap — do not invent new daemons or sidecars without explicit ask. Reuse Celenite primitives. |
| **D2** | AD-to-Chatter user binding: `users.email == userPrincipalName` (UPN), `users.username == sAMAccountName`, or a new `users.ad_objectsid` column? | **Add `ad_upn` and `ad_samaccountname` columns to `mcaster1_chatter.users` (no FK), with `email` continuing to mirror UPN.** Match by UPN first, fall back to sAMAccountName. | If we tie to email alone, AD account renames will silently misroute. ObjectSID is bulletproof but heavier. |
| **D3** | Severity ladder — 4-level (info/warn/error/critical) or 5-level (info/warn/error/critical/page)? | **5-level**. Page is the only one that escalates to SMS + on-call. | Aligns with mc1ks AlertManager defaults and gives Dave a "wake me up" tier. |
| **D4** | Postmaster always-CC: `postmaster@bthlcorp.local`, `dstjohn@bthlcorp.local`, both, or none for noisy info-level alerts? | **CC `dstjohn@bthlcorp.local` on warn+, drop CC for info.** | Prevents inbox flood, keeps audit trail. |
| **D5** | Source-of-truth for on-call rotations: a new `oncall_schedule` table in `mcaster1_stacksmith`, or fetch from AD group memberships? | **Table in `mcaster1_stacksmith`** for now. AD groups can sync into it later. | Keeps homelab simple. AD round-trip on every alert is slow and brittle. |
| **D6** | SMS provider for paging tier (Phase 4): Twilio, AWS SNS, or rspamd-relay-via-email-to-SMS-gateway? | **Defer Phase 4 until Phases 1-3 are stable.** No commit on SMS provider yet. | Premature provider commit = vendor lock + unbudgeted spend. |
| **D7** | Should AlertManager's webhook receiver point at StackSmith, or should StackSmith poll the AlertManager API? | **AlertManager pushes to `https://stacksmith.bthlcorp.local:9580/api/v1/alerts/ingest` via webhook receiver in `alertmanager.yaml`.** | Push is real-time, poll loses fidelity on rapid resolution events. |
| **D8** | Do Chatter DMs use the existing `dstjohn` user as the sender, or a new `alertbot` user (org_id=2 Mcaster1)? | **New `alertbot` user with `is_bot=1`.** | Avoids muddling Dave's audit trail and lets users mute the bot per-channel. |
| **D9** | Retention: how long do we keep resolved alerts? | **90 days hot in MariaDB, summary stats kept indefinitely in a `alerts_daily_rollup` table.** | Prevents table bloat. AlertManager itself only holds short-term. |
| **D10** | Do non-AD-joined hosts (e.g. OVH public mail server, default-runner) emit alerts the same way? | **Yes, via the same webhook ingest endpoint with a pre-shared agent token.** Their alerts route to `dstjohn@mcaster1.com` only (no Chatter — they're outside the AD trust). | Public-side alerts must not require BTHL AD presence. |

---

## 1. Alert Sources — Inventory

Everything currently capable of producing an actionable signal in the Mcaster1 ecosystem.

### 1.1 In-cluster (Kubernetes)

| Source | Cluster | Endpoint today | How alerts will arrive |
|--------|---------|----------------|------------------------|
| AlertManager | mc1ks (10.5.5.130) | `http://10.3.3.4:30903` (referenced in `settings.alertmanager_url`) | Webhook receiver -> StackSmith ingest |
| AlertManager | mcaster1k8 (10.33.1.63) | Pending Prometheus install (per `project_mcaster1k8_cluster.md`) | Same webhook contract once installed |
| Prometheus rules | both clusters | Define alert rules (CPU/mem/disk, pod restarts, node not ready, etcd quorum, certificate expiry on apiserver) | Fired by AlertManager |
| Argo CD | mc1ks hub | Notifications controller | Webhook -> StackSmith ingest, source=`argocd` |

### 1.2 StackSmith / Mcaster1 plane

| Source | Where | Signal types |
|--------|-------|--------------|
| `alerts.php` (StackSmith UI) | port 9580 | Manual operator alerts ("test fire", "I'm taking a host down") + UI for ack/silence |
| `mc1-notify.php` | port 9580 | Existing topic/subscriber model — kept for *broadcast notifications*, not single-incident alerts. Bridge: alerts can publish to a topic as one of their fan-out targets. |
| `stacksmith-agent` /pusher | every fleet host | Heartbeat miss (>3 missed = WARN; >10 missed = CRITICAL); VM disk thresholds; service down signals |
| `agent /exec` failures | every fleet host | Non-zero exit codes from queued tasks |
| StackSmith DB watchdog | the `mcaster1_stacksmith` schema itself | Lock waits, replication lag (when added), backup job failures |

### 1.3 Observability stack

| Source | Host | Trigger |
|--------|------|---------|
| `mc1-monitor` (Prometheus + Grafana) | 10.3.3.x (per inventory) | Recording rules alert on aggregate signals |
| `mc1-graylog` | dedicated VM | Stream alert conditions (e.g. ssh brute force, 5xx spike) |
| `mc1-logs` | Loki instance referenced in settings | LogQL alerts via Ruler |

### 1.4 Mail subsystem

| Source | Trigger | Severity hint |
|--------|---------|---------------|
| Postfix queue depth (mc1-mail) | `>500` deferred = WARN, `>2000` = CRITICAL | Crit pages on-call |
| rspamd reject rate | Reject rate jump >5x baseline = WARN | Indicates inbound spam wave or DNSBL miss |
| Dovecot auth failures | >50/min from one IP = WARN, >500/min = CRITICAL | Possible brute force |
| Cert expiry on `/etc/ssl/casterclub/*` | <14d = WARN, <3d = CRITICAL | SAN wildcard |

### 1.5 Cross-cutting

| Source | Trigger |
|--------|---------|
| Cron failures | Any host's `cron.log` writes "FAILED" -> via stacksmith-agent log scraper |
| Cert expiry (any) | `cert-watch` task in scheduled_tasks runs daily, fires WARN at <30d, CRITICAL at <7d |
| AD/SSSD health | `ad_status.yaml` scheduled run reports any host with `domain joined: NO` -> CRITICAL |
| KVM host issues | libvirt event stream via stacksmith-agent (VM crashes, host OOM) |
| Public DNS zone freshness (BIND on OVH) | SOA serial hasn't advanced when expected = WARN |

---

## 2. Alert Schema — Single Canonical Shape

Every source MUST normalize to this shape before hitting `routing_rules`:

```json
{
  "version": 1,
  "fingerprint": "sha256:9f3c...e21",
  "source": "alertmanager.mc1ks",
  "source_kind": "alertmanager|agent|cron|graylog|mail|manual|webhook",
  "severity": "info|warn|error|critical|page",
  "status": "firing|resolved",
  "title": "NodeNotReady: mc1ks-node-2",
  "summary": "Kubelet on 10.5.5.133 stopped reporting for 5m",
  "host": "mc1ks-node-2.bthlcorp.local",
  "labels": {
    "cluster": "mc1ks",
    "namespace": "kube-system",
    "service": "kubelet",
    "team": "infra"
  },
  "starts_at": "2026-04-24T18:23:00Z",
  "ends_at": null,
  "generator_url": "https://prom.mc1ks.bthlcorp.local/graph?g0.expr=...",
  "runbook_url": "https://stacksmith.bthlcorp.local/runbooks/node-not-ready",
  "ingest_token": "ssm_alert_xxxxxxxx"
}
```

### Fingerprint formula

`fingerprint = sha256( source || "|" || (alertname or title slug) || "|" || sorted_labels(cluster, host, service, namespace) )`

Same fingerprint within the dedup window collapses into the existing `alerts` row, incrementing `repeat_count`. Different fingerprint = new row.

---

## 3. Routing Model

### 3.1 Severity -> Channel matrix

| Severity | Email | Chatter DM | Chatter group channel | SMS / Page | UI badge |
|----------|-------|------------|-----------------------|------------|----------|
| `info` | optional (per route) | no | optional | no | gray |
| `warn` | yes (owner only) | yes (owner DM) | optional (#alerts-warn) | no | amber |
| `error` | yes (owner + dstjohn CC) | yes (owner DM) | yes (#alerts-error) | no | orange |
| `critical` | yes (owner + dstjohn + postmaster) | yes (owner + on-call DM) | yes (#alerts-critical) | no | red |
| `page` | yes (everyone above) | yes (on-call DM, sticky) | yes (#alerts-page) | yes (on-call only) | red+pulse |

### 3.2 Source -> Owner mapping (default routing table seed)

| Source label | Default owner (AD UPN) | Backup owner | Group channel |
|--------------|------------------------|--------------|---------------|
| `cluster=mc1ks` | dstjohn@bthlcorp.local | (none yet) | #alerts-k8s |
| `cluster=mcaster1k8` | dstjohn@bthlcorp.local | (none yet) | #alerts-k8s |
| `team=mail` | dstjohn@bthlcorp.local | postmaster@bthlcorp.local | #alerts-mail |
| `team=infra` | dstjohn@bthlcorp.local | (none yet) | #alerts-infra |
| `source_kind=manual` (alerts.php) | the user who fired it | dstjohn | #alerts-manual |
| public mail (OVH) | davestj@mcaster1.com (email only) | — | — |

Owners are stored as AD UPNs because that's the stable identity we already issue. Chatter resolves the UPN -> Chatter user via the lookup in section 5.

### 3.3 On-call rotation

Decision D5 = local table (recommended). Rotation entry:

```json
{
  "schedule": "infra-primary",
  "starts_at": "2026-04-28T00:00:00Z",
  "ends_at": "2026-05-05T00:00:00Z",
  "user_upn": "dstjohn@bthlcorp.local",
  "fallback_upn": null
}
```

When severity = `page`, the routing engine:
1. Looks up the active rotation entry for the matching schedule (route table includes `schedule_name` column).
2. Resolves the AD UPN to a Chatter user.
3. Sends DM + email + (Phase 4) SMS.
4. Starts a 5-minute ack timer. If unacked, re-fires to fallback.

---

## 4. Email Transport — `mc1-mail` Postfix

### 4.1 Configuration

- **SMTP relay:** `mc1-mail.bthlcorp.local:25` (internal, no TLS required for LAN; switch to :587 STARTTLS later)
- **From address:** `alerts@bthlcorp.local`
- **Envelope sender:** same; configure SPF on the bthlcorp.local zone to authorize mc1-mail's IP
- **Reply-To:** `noreply@bthlcorp.local` (a black-hole alias — bouncing replies is fine)
- **PHP send path:** the existing `mc1-notify.php` uses `mail()` with hardcoded `notify@mcaster1.local`; for alerts we will use a new helper `ss_smtp_send()` that opens a direct SMTP connection to mc1-mail (cleaner than `mail()` which depends on local sendmail). Decision D1 affects whether this is a PHP class or a C++ helper in the daemon.

### 4.2 Templates (one per severity)

Stored in `mcaster1_stacksmith.alert_templates` (see schema). Plain text + HTML side-by-side. Variables from the alert shape are interpolated with `{{title}}`, `{{summary}}`, `{{host}}`, `{{generator_url}}`, `{{runbook_url}}`, `{{ack_url}}`, `{{repeat_count}}`, `{{since}}`.

Subject line convention:
```
[BTHL][{{severity_upper}}] {{source}} — {{title}}
```

Example subject:
```
[BTHL][CRITICAL] alertmanager.mc1ks — NodeNotReady: mc1ks-node-2
```

### 4.3 Postmaster CC behavior

Per Decision D4: CC `dstjohn@bthlcorp.local` for warn+, additional CC `postmaster@bthlcorp.local` for critical/page. Configurable per route.

---

## 5. Chatter Integration

### 5.1 AD identity -> Chatter user resolution

Decision D2 = add columns. Lookup procedure (in resolve order):

1. `SELECT id FROM mcaster1_chatter.users WHERE ad_upn = ? AND is_active = 1`
2. `SELECT id FROM mcaster1_chatter.users WHERE ad_samaccountname = ? AND is_active = 1`
3. `SELECT id FROM mcaster1_chatter.users WHERE email = ? AND is_active = 1` (legacy fallback)

If still not found, the alert is logged with `chatter_user_id = NULL` and the email path still fires. A `unresolved_chatter_user` counter increments — if >0 at midnight, a daily ops digest pings dstjohn.

### 5.2 DM send sequence

Chatter already has the right primitives. Looking at `web/app/api/channels/index.php` (`start_dm`) and `web/app/api/messages/index.php` (`send`):

1. **Get/create DM channel** between `alertbot` (decision D8 = new bot user) and the resolved target user:
   - `POST /api/channels/index.php?action=start_dm` body `{"other_user_id": <target_id>}` authenticated as alertbot
   - Returns `{ "channel_id": <int> }`
2. **Send the alert**:
   - `POST /api/messages/index.php?action=send` body `{"channel_id": <id>, "content": "<markdown body>", "content_type": "markdown"}`
   - Markdown payload includes severity emoji, title, runbook link, and an inline `/ack <fingerprint>` slash-command hint.

Cross-app HTTP: StackSmith calls Chatter on `https://chatter.bthlcorp.local:9560/...` using a service account session (alertbot logs in once, caches its session token in `mcaster1_stacksmith.settings`).

### 5.3 Sample DM payload

```json
{
  "action": "send",
  "channel_id": 482,
  "content_type": "markdown",
  "content": "**[CRITICAL]** NodeNotReady: mc1ks-node-2\n\nKubelet on 10.5.5.133 stopped reporting for 5m. Repeat #3 in last 5m.\n\nRunbook: https://stacksmith.bthlcorp.local/runbooks/node-not-ready\nAlert: https://stacksmith.bthlcorp.local/alerts.php?fp=9f3c...e21\n\nReply `/ack 9f3c...e21` to acknowledge.\nReply `/silence 9f3c...e21 1h` to silence for 1 hour."
}
```

### 5.4 Offline fallback

If the recipient `users.status = 'offline'` AND `last_seen > 30m ago`:
- DM still posts (it's persistent).
- Severity `error+` additionally fires email even if the route nominally said "Chatter only."
- For `page`, on-call rotation falls through to fallback UPN after 5m unacked.

### 5.5 Group channels for team alerts

Per the routing matrix, error+ also posts into a group channel. New seeded channels (org_id = 2 Mcaster1):

- `#alerts-warn`
- `#alerts-error`
- `#alerts-critical`
- `#alerts-page`
- `#alerts-k8s`
- `#alerts-mail`
- `#alerts-infra`
- `#alerts-manual`

Channels are public type but `is_read_only = 1` for non-admins (alertbot has `role = 'admin'` so it can post). Humans subscribe to whatever they want; muting is a Chatter feature already.

### 5.6 Ack-via-Chatter-reply

Per Phase 3 of rollout. Chatter messages API needs a small extension (a slash-command parser hook) — but not in this plan; it's a follow-up on the Chatter side. For now: ack-via-UI in StackSmith only. Chatter ack is a Phase 3 target.

---

## 6. Dedup, Throttling, Escalation

### 6.1 Fingerprint dedup window

- Default window: **5 minutes**.
- Within the window, a repeat fingerprint:
  - Increments `repeat_count`.
  - Updates `last_seen_at`.
  - Does NOT re-send notifications (email/Chatter) unless severity escalated.
- Exception: if severity escalates (warn -> critical mid-window), notifications re-fire at the new tier.

### 6.2 Per-route throttle

- Max 1 email per fingerprint per 5min.
- Max 1 Chatter DM per fingerprint per 5min.
- Group channel posts: 1 per fingerprint per 15min (chattier on first fire, quiet on repeats).

### 6.3 Escalation if not acked

| Severity | Escalation timer | Escalation action |
|----------|------------------|-------------------|
| warn | none | — |
| error | 30 min | re-DM owner, no new email |
| critical | 10 min | DM fallback owner, group channel re-post |
| page | 5 min | DM + email fallback, SMS fallback (Phase 4), then dstjohn |

### 6.4 Resolution

When AlertManager fires `status: resolved` (or any source posts `status: resolved`):
- Mark the row `resolved_at = NOW()`.
- Send a single resolution notification (email + Chatter DM) at the same severity, prefix `[RESOLVED]`.
- No group channel post for resolutions (avoids noise).

---

## 7. Acknowledgment & Resolution UX

### 7.1 In StackSmith UI (Phase 1)

Replace the iframe-only `alerts.php` with a real list:
- Filterable list of firing/recent alerts (severity, source, host, age).
- Click row -> detail drawer with timeline (first_seen, repeats, escalations).
- Buttons: **Ack** (records who/when), **Silence 1h / 24h / until manual**, **Resolve** (manual close).
- Keep an "AlertManager Live" tab alongside that retains the existing iframe.

### 7.2 Ack API

```
POST /api/v1/alerts/index.php?action=ack
{ "fingerprint": "9f3c...", "note": "looking at it", "silence_until": null }
```

```
POST /api/v1/alerts/index.php?action=silence
{ "fingerprint": "9f3c...", "duration": "1h" }
```

```
POST /api/v1/alerts/index.php?action=resolve
{ "fingerprint": "9f3c...", "note": "node rebooted" }
```

All three write to `alert_actions` (audit trail) and update `alerts.state`.

### 7.3 Via Chatter (Phase 3)

Reserved Phase 3 — needs a small slash-command listener in `Mcaster1Chatter/web/app/api/messages/index.php`. Out of scope for this plan to design; just noted.

---

## 8. Storage — Database Schema

All in `mcaster1_stacksmith`. **No FK constraints** per project rule (HARD RULE — see CLAUDE.md and `project_stacksmith.md`).

### 8.1 Core alerts table

```sql
CREATE TABLE IF NOT EXISTS alerts (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fingerprint         CHAR(64) NOT NULL,
    source              VARCHAR(100) NOT NULL,
    source_kind         ENUM('alertmanager','agent','cron','graylog','mail','manual','webhook','synthetic') NOT NULL,
    severity            ENUM('info','warn','error','critical','page') NOT NULL DEFAULT 'warn',
    state               ENUM('firing','acked','silenced','resolved','expired') NOT NULL DEFAULT 'firing',
    title               VARCHAR(255) NOT NULL,
    summary             TEXT,
    host                VARCHAR(255) DEFAULT NULL,
    labels_json         TEXT,
    generator_url       VARCHAR(500) DEFAULT NULL,
    runbook_url         VARCHAR(500) DEFAULT NULL,
    repeat_count        INT UNSIGNED NOT NULL DEFAULT 1,
    first_seen_at       DATETIME NOT NULL,
    last_seen_at        DATETIME NOT NULL,
    acked_at            DATETIME DEFAULT NULL,
    acked_by_user_id    INT UNSIGNED DEFAULT NULL,
    silenced_until      DATETIME DEFAULT NULL,
    resolved_at         DATETIME DEFAULT NULL,
    owner_upn           VARCHAR(255) DEFAULT NULL,
    schedule_name       VARCHAR(100) DEFAULT NULL,
    created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_fp (fingerprint),
    INDEX idx_state (state),
    INDEX idx_sev (severity),
    INDEX idx_source (source),
    INDEX idx_owner (owner_upn),
    INDEX idx_first_seen (first_seen_at),
    INDEX idx_last_seen (last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 8.2 Routing rules

```sql
CREATE TABLE IF NOT EXISTS alert_routing_rules (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name                VARCHAR(100) NOT NULL,
    priority            INT NOT NULL DEFAULT 100,    -- lower = matched first
    match_source        VARCHAR(100) DEFAULT NULL,
    match_severity_min  ENUM('info','warn','error','critical','page') DEFAULT 'info',
    match_label_key     VARCHAR(100) DEFAULT NULL,
    match_label_value   VARCHAR(255) DEFAULT NULL,
    owner_upn           VARCHAR(255) DEFAULT NULL,
    fallback_upn        VARCHAR(255) DEFAULT NULL,
    schedule_name       VARCHAR(100) DEFAULT NULL,
    email_enabled       TINYINT(1) NOT NULL DEFAULT 1,
    email_cc            TEXT DEFAULT NULL,           -- newline-separated
    chatter_enabled     TINYINT(1) NOT NULL DEFAULT 1,
    chatter_channel     VARCHAR(100) DEFAULT NULL,   -- group channel slug
    sms_enabled         TINYINT(1) NOT NULL DEFAULT 0,
    is_active           TINYINT(1) NOT NULL DEFAULT 1,
    created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_priority (priority),
    INDEX idx_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 8.3 Notification dispatch log

```sql
CREATE TABLE IF NOT EXISTS alert_notifications (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    alert_id            BIGINT UNSIGNED NOT NULL,
    fingerprint         CHAR(64) NOT NULL,
    channel             ENUM('email','chatter_dm','chatter_group','sms','webhook','notify_topic') NOT NULL,
    target              VARCHAR(255) NOT NULL,        -- email address, chatter user_id, channel slug, etc.
    status              ENUM('queued','sent','failed','suppressed') NOT NULL DEFAULT 'queued',
    error               TEXT DEFAULT NULL,
    attempt             INT UNSIGNED NOT NULL DEFAULT 1,
    sent_at             DATETIME DEFAULT NULL,
    created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_alert (alert_id),
    INDEX idx_fp (fingerprint),
    INDEX idx_status (status),
    INDEX idx_channel (channel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 8.4 Ack / silence / resolve audit

```sql
CREATE TABLE IF NOT EXISTS alert_actions (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    alert_id            BIGINT UNSIGNED NOT NULL,
    fingerprint         CHAR(64) NOT NULL,
    action              ENUM('ack','silence','unsilence','resolve','escalate','reroute') NOT NULL,
    actor_user_id       INT UNSIGNED DEFAULT NULL,
    actor_upn           VARCHAR(255) DEFAULT NULL,
    actor_source        ENUM('ui','chatter','api','auto') NOT NULL DEFAULT 'ui',
    note                TEXT DEFAULT NULL,
    duration_seconds    INT UNSIGNED DEFAULT NULL,
    created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_alert (alert_id),
    INDEX idx_fp (fingerprint),
    INDEX idx_actor (actor_upn),
    INDEX idx_action (action),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 8.5 On-call schedules

```sql
CREATE TABLE IF NOT EXISTS oncall_schedule (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    schedule_name       VARCHAR(100) NOT NULL,
    user_upn            VARCHAR(255) NOT NULL,
    fallback_upn        VARCHAR(255) DEFAULT NULL,
    starts_at           DATETIME NOT NULL,
    ends_at             DATETIME NOT NULL,
    note                TEXT DEFAULT NULL,
    created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_schedule (schedule_name),
    INDEX idx_window (starts_at, ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 8.6 Templates

```sql
CREATE TABLE IF NOT EXISTS alert_templates (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name                VARCHAR(100) NOT NULL UNIQUE,
    severity            ENUM('info','warn','error','critical','page') DEFAULT NULL,
    channel             ENUM('email','chatter_dm','chatter_group','sms') NOT NULL,
    subject_template    VARCHAR(255) DEFAULT NULL,
    body_template       TEXT NOT NULL,
    body_format         ENUM('text','html','markdown') NOT NULL DEFAULT 'text',
    is_active           TINYINT(1) NOT NULL DEFAULT 1,
    created_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 8.7 Daily rollup (retention companion)

```sql
CREATE TABLE IF NOT EXISTS alerts_daily_rollup (
    rollup_date         DATE NOT NULL,
    source              VARCHAR(100) NOT NULL,
    severity            ENUM('info','warn','error','critical','page') NOT NULL,
    fired_count         INT UNSIGNED NOT NULL DEFAULT 0,
    resolved_count      INT UNSIGNED NOT NULL DEFAULT 0,
    acked_count         INT UNSIGNED NOT NULL DEFAULT 0,
    mttr_seconds_avg    INT UNSIGNED DEFAULT NULL,
    PRIMARY KEY (rollup_date, source, severity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 8.8 Chatter-side AD link (target schema; lives in `mcaster1_chatter`, NOT mcaster1_stacksmith)

```sql
ALTER TABLE users
    ADD COLUMN ad_upn             VARCHAR(255) DEFAULT NULL AFTER email,
    ADD COLUMN ad_samaccountname  VARCHAR(64)  DEFAULT NULL AFTER ad_upn,
    ADD COLUMN ad_objectsid       VARCHAR(64)  DEFAULT NULL AFTER ad_samaccountname,
    ADD INDEX idx_ad_upn (ad_upn),
    ADD INDEX idx_ad_sam (ad_samaccountname);
```

Backfill source: `ad_status.yaml` already enumerates AD users and computer accounts. A new helper playbook can dump UPN/sAMAccountName/ObjectSID into a CSV and a one-shot SQL job fills these columns.

### 8.9 Retention policy (per Decision D9)

- `alerts`: rows in state=`resolved` older than 90 days are deleted nightly via the existing event scheduler, after rolling up into `alerts_daily_rollup`.
- `alert_notifications`: 90 days hard, then deleted.
- `alert_actions`: 1 year (audit trail value).
- `alerts_daily_rollup`: kept indefinitely (small).

---

## 9. Implementation Phases

### Phase 1 — Email-only with dedup (target: 1 week)

1. Add the 7 tables in section 8.1-8.7 to `mcaster1_stacksmith` via a new `sql/009-alerts.sql`.
2. Build `web/app/api/alerts/index.php` with actions: `ingest`, `list`, `get`, `ack`, `silence`, `resolve`.
3. Add `web/app/inc/smtp-client.php` (real SMTP to mc1-mail, not `mail()`).
4. Seed default `alert_routing_rules`: one catch-all (-> dstjohn email), one per cluster.
5. Seed default `alert_templates` for email at every severity.
6. Replace `alerts.php` body with the real list UI; keep an "AlertManager iframe" tab.
7. Configure AlertManager `alertmanager.yaml` on mc1ks to add a webhook receiver pointing at the StackSmith ingest URL with a pre-shared token.
8. Add a scheduled task (every 1m) that escalates unacked critical/page alerts and runs dedup-window cleanup.

**Exit criterion:** an AlertManager-fired alert reaches dstjohn's inbox, repeats are deduped, and the StackSmith UI can ack it.

### Phase 2 — Chatter wire-up (target: 1 week after Phase 1)

1. Add `ad_upn`, `ad_samaccountname`, `ad_objectsid` to `mcaster1_chatter.users`.
2. Backfill via Ansible playbook from AD.
3. Create `alertbot` Chatter user (org_id=2, role=admin, is_bot=1) and store its session in `mcaster1_stacksmith.settings`.
4. Create the 8 group channels.
5. Add `app/inc/chatter-client.php`: login-as-alertbot, start_dm, send.
6. Extend the dispatcher to fan out to chatter_dm and chatter_group per route.
7. Add a "Chatter delivery" panel to alert detail drawer in StackSmith UI (shows `alert_notifications` rows).

**Exit criterion:** an error+ alert lands as a Chatter DM to dstjohn AND in #alerts-error.

### Phase 3 — On-call rotations + Chatter ack (target: 1 week after Phase 2)

1. Add `oncall_schedule` UI (CRUD page in StackSmith).
2. Routing engine consults the schedule when a route specifies `schedule_name`.
3. Extend `Mcaster1Chatter/web/app/api/messages/index.php` with a slash-command parser for `/ack` and `/silence` that calls back into StackSmith API.
4. Add unack-escalation cron (already partly in Phase 1, now uses rotations).

**Exit criterion:** a `page` severity DM fires `/ack` from Chatter and the alert flips to acked in StackSmith UI.

### Phase 4 — SMS escalation (target: deferred, only after Phases 1-3 stable)

1. Decision D6 must be answered (Twilio? SNS? Email-to-SMS?).
2. Add `alert_notifications.channel = 'sms'` path.
3. Add SMS to `oncall_schedule` rotations only (never general).
4. Cost cap: 50 SMS/day, hard-stop after that with email fallback.

**Exit criterion:** dstjohn's phone buzzes when a `page`-severity alert is unacked for 5 minutes outside business hours.

---

## 10. Sample JSON Payloads

### 10.1 AlertManager -> StackSmith ingest (webhook receiver shape, normalized at ingest)

```json
{
  "version": "4",
  "groupKey": "{}:{alertname=\"NodeNotReady\"}",
  "status": "firing",
  "receiver": "stacksmith",
  "groupLabels": { "alertname": "NodeNotReady" },
  "commonLabels": { "cluster": "mc1ks", "severity": "critical" },
  "alerts": [
    {
      "status": "firing",
      "labels": {
        "alertname": "NodeNotReady",
        "cluster": "mc1ks",
        "host": "mc1ks-node-2",
        "namespace": "kube-system",
        "service": "kubelet",
        "severity": "critical"
      },
      "annotations": {
        "summary": "Kubelet on 10.5.5.133 stopped reporting for 5m",
        "runbook_url": "https://stacksmith.bthlcorp.local/runbooks/node-not-ready"
      },
      "startsAt": "2026-04-24T18:23:00Z",
      "endsAt": "0001-01-01T00:00:00Z",
      "generatorURL": "https://prom.mc1ks.bthlcorp.local/graph?..."
    }
  ]
}
```

### 10.2 Stacksmith-agent -> ingest (simple shape)

```json
{
  "source": "agent.mc1-kvm-1",
  "source_kind": "agent",
  "severity": "warn",
  "status": "firing",
  "title": "DiskUsageHigh: /var",
  "summary": "/var at 87% on mc1-kvm-1",
  "host": "mc1-kvm-1.bthlcorp.local",
  "labels": { "team": "infra", "mount": "/var" },
  "starts_at": "2026-04-24T18:00:00Z"
}
```

### 10.3 Manual fire from `alerts.php`

```json
{
  "source": "manual.dstjohn",
  "source_kind": "manual",
  "severity": "info",
  "status": "firing",
  "title": "Maintenance: rebooting mc1-monitor",
  "summary": "Patching kernel, expect 5m downtime",
  "host": "mc1-monitor.bthlcorp.local",
  "labels": { "team": "infra", "change_window": "yes" },
  "starts_at": "2026-04-24T19:00:00Z"
}
```

### 10.4 Chatter DM payload (alertbot -> dstjohn)

```json
{
  "action": "send",
  "channel_id": 482,
  "content_type": "markdown",
  "content": ":rotating_light: **[CRITICAL]** NodeNotReady: mc1ks-node-2\n\nKubelet on 10.5.5.133 stopped reporting for 5m.\nFingerprint: `9f3c...e21` | Repeat: #1\n\n[Open in StackSmith](https://stacksmith.bthlcorp.local/alerts.php?fp=9f3c...e21)\n[Runbook](https://stacksmith.bthlcorp.local/runbooks/node-not-ready)\n\n`/ack 9f3c...e21` to acknowledge.\n`/silence 9f3c...e21 1h` to silence."
}
```

### 10.5 Email body (markdown rendered to HTML)

Subject: `[BTHL][CRITICAL] alertmanager.mc1ks — NodeNotReady: mc1ks-node-2`

Body (text part):
```
SEVERITY:    CRITICAL
SOURCE:      alertmanager.mc1ks
HOST:        mc1ks-node-2.bthlcorp.local
FIRST SEEN:  2026-04-24 18:23:00 UTC
REPEAT:      #1

Kubelet on 10.5.5.133 stopped reporting for 5m.

Runbook: https://stacksmith.bthlcorp.local/runbooks/node-not-ready
Open:    https://stacksmith.bthlcorp.local/alerts.php?fp=9f3c...e21
Ack:     https://stacksmith.bthlcorp.local/alerts.php?ack=9f3c...e21&token=...

-- Mcaster1StackSmith Alerts (alerts@bthlcorp.local)
```

### 10.6 Resolution event

```json
{
  "source": "alertmanager.mc1ks",
  "source_kind": "alertmanager",
  "fingerprint": "9f3c...e21",
  "status": "resolved",
  "ends_at": "2026-04-24T18:35:00Z"
}
```

---

## 11. Bridge to Existing `mc1-notify.php`

Don't replace it — bridge it. Add a route option `notify_topic_id`. When a route hits `notify_topic_id = N`, the alert dispatcher also calls into mc1-notify's `publish` action under the hood. This lets people subscribe via the existing topic UI without rebuilding subscription management.

The existing `alerts.php` iframe stays accessible as a "Live AlertManager" tab. The new alerts list becomes the primary view.

---

## 12. Open Risks / Unknowns (BOTTOM)

1. **Chatter alertbot session lifetime.** Chatter sessions expire (`sessions.expires_at`). The dispatcher needs a re-login path. Not a blocker, but easy to forget.
2. **AD UPN domain consistency.** Some users in `mcaster1_chatter.users.email` are `@mcaster1.com` (CasterClub-side), while AD UPNs are `@bthlcorp.local`. Bridging accounts will require a one-time human-in-the-loop matching exercise. Cannot be fully automated.
3. **AlertManager `severity` label not standardized.** mc1ks rules might use `warn` while mcaster1k8 rules use `warning`. The ingest endpoint needs a normalization map and a default fallback to `warn`.
4. **No HA on mc1-mail.** Single Postfix host. If it's down, email fan-out fails open (alerts logged, retried). Chatter DMs still work because Chatter is independent. Plan for an SMTP backup later.
5. **mc1-monitor / mc1-graylog / mc1-logs are listed in settings but their concrete endpoints are placeholders.** The plan assumes they exist as alert *emitters*; if they don't yet, those routes are no-ops until they do.
6. **Public-side mail server (OVH) emit path.** It's not on the bthlcorp.local AD trust, so its alerts must use the webhook ingest with a pre-shared token. That token storage on a public host is a small attack surface — keep it scoped to ingest-only.
7. **No FK constraints means orphaned `alert_notifications` rows are possible** if alerts are deleted by retention before notifications are dispatched. Mitigation: retention job only deletes alerts that are `resolved` AND have no `queued` notifications.
8. **`mc1desktop` is the AD DC AND a workstation.** If `mc1desktop` reboots, AD lookups fail and Chatter user resolution falls through to email-only mode. This is acceptable but should be visible in the dashboard ("AD lookup failures" counter).
9. **Chatter slash-command parser doesn't exist yet.** Phase 3 ack-via-Chatter assumes a tiny addition to `messages/index.php` — that's a separate change request to the Chatter codebase, not part of this StackSmith plan.
10. **Time-zone sanity.** All timestamps stored UTC, displayed in user's TZ. The `web/app/inc/header.php` should already do this; verify before UI is built.
11. **Webhook ingest token rotation.** Pre-shared tokens never auto-rotate today. Document a manual rotation runbook.
12. **AlertManager -> StackSmith TLS.** StackSmith runs on 9580 (HTTPS via the BTHL CA). AlertManager pods need that CA in their trust store. Decision: bake into the AlertManager helm values when it's redeployed.

---

## Critical Files for Implementation

- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/web/alerts.php` (replace iframe-only body with real list UI; keep iframe as one tab)
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/sql/009-alerts.sql` (NEW — the seven tables in section 8)
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/web/app/api/alerts/index.php` (NEW — ingest, list, ack, silence, resolve)
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/web/app/inc/mail-agent.php` (extend pattern for `smtp-client.php` SMTP-to-mc1-mail helper)
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1Chatter/web/app/api/messages/index.php` (Phase 3 — add `/ack` and `/silence` slash-command hooks)
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1Chatter/sql/schema.sql` (add `ad_upn`, `ad_samaccountname`, `ad_objectsid` to `users`)
