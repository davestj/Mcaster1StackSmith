# Mcaster1Webmail — Phase 2 Implementation Plan

**Author:** Claude (planning agent)
**Date:** 2026-04-24
**Status:** DRAFT — not for execution. Review required before any code is written.
**Maintainer:** Dave St. John <davestj@gmail.com>
**Project codename:** `Mcaster1Webmail`
**Dependencies shipped today:** StackSmith MC1 Mail admin pages (`web/cloud-mail.php`, `web/mail-*.php`), agent endpoints (`agent/mail*.go`, `agent-public/mail*.go`) on `mc1-mail` (10.3.3.30:9590) and `ovh-us-east` (135.148.27.174:9590).

> Read this whole plan before pulling any trigger. Section 1 (Decisions) gates everything else.

---

## DECISIONS LOCKED — 2026-04-24 (Dave)

| ID | Locked answer |
|---|---|
| **D1** | **Custom build, no 3rd-party integration.** No Roundcube/SOGo/Mailcow. Internal homelab + cloud ecosystem with public and private areas; homelab and public cloud share the codebase but are separately deployed. |
| **D2** | C++17 daemon (Celenite parity). |
| **D5** | Server-side GnuPG with per-user homedirs. |
| **D11** | **MULTI-TENANT PER-DOMAIN HOSTING** — every domain is its own org, with its own user base, settings, audit log, storage quota, and theme overrides. Cross-org isolation is enforced at DB-row level via mandatory `org_id` on every table. Behaves like a mail-hosting platform. Realm kinds per org: `ad` (homelab default for bthlcorp.local) / `local` (cloud default, mariadb users) / `oidc` (later). |
| **D16** | Ports: homelab 9595 (HTTPS), cloud 9596 (HTTPS), WSS 9597 (homelab), 9598 (cloud). |
| **D18** | New schema `mcaster1_webmail` (separate from `mcaster1_chatter`, `mcaster1_stacksmith`, `mcaster1_samurai`). NO foreign keys per project rule. Same schema deployed in both homelab MariaDB and cloud MariaDB — real data only, no fake/seed users beyond the bootstrap admin. |
| **All "Additional features"** | Approved en bloc — JMAP, ActiveSync, IMAP IDLE push, BIMI, DMARC reports UI, send-later/undo-send, calendar invite parsing, RSVP, read receipts, mailing-list automation, resource booking, DKIM rotation, smart attachments → S3, burn-after-reading, encrypted thread chains, unified inbox, i18n + RTL, plus all AI features (TL;DR, smart reply, tone, translate, scheduling, action-items, triage, follow-up, meeting prep, federated semantic search, Whisper voice-to-text on SPIRITWALKER, alt-text, risk explainer, sentiment alerts, delivery diagnostic narrator, auto-decline, knowledge-base, expense extractor, travel-itinerary aggregator, smart vacation, send-anomaly detector, smart Cc/Bcc). |
| **OpenCTI on-prem** | Approved — Helm install on mc1ks K8s cluster in `opencti` namespace. Wired into Samurai as a STIX2 feed source (Phase S2.5 of SAMURAI_PLAN). |

**Multi-tenant invariants (now ENFORCED):**

1. Every row in every domain table has `org_id INT UNSIGNED NOT NULL` and an index on it.
2. Every API handler resolves `org_id` from session FIRST and `WHERE org_id = ?` is mandatory in every query (linter-enforced).
3. Per-org Maildir root: `/var/vmail/<org_slug>/<user>/Maildir/`.
4. Per-org GnuPG home: `/var/vmail/<org_slug>/<user>/.gnupg/`.
5. Per-org branding override: `mcaster1_webmail.org_themes.css_override` is loaded after the base theme.
6. Per-org quota enforcement at DB + filesystem (`org_id`-scoped sum of message bytes vs `orgs.quota_mb`).
7. Cross-org reads/writes are `403 cross_org` at the API layer.
8. Bootstrap-admin is its own special row: `org_id = 0` (the meta-org "system"), invisible to other orgs.

---

## Executive summary

Mcaster1Webmail is the Phase 2 end-user webmail + groupware platform that fronts the MC1 Mail homelab and the public US-East cloud stack from a single Celenite-stack codebase: C++17 daemon owns HTTPS/TLS/auth/business logic, PHP 8.2 FPM renders the UI, Qt6 desktop client deferred to last. Recommended ports: 9595 (homelab) and 9596 (cloud), with WebSocket on 9597/9598 — no nginx, no ingress, no reverse proxy in front, per the BackDraft lesson. Library picks: **Vmime** (C++ MIME/IMAP), **Horde Imap_Client** (PHP), **GnuPG-shell with per-user homedirs** for PGP plus OpenPGP.js as an adjunct for non-PGP-recipient cases, and **SabreDAV embedded** for CalDAV/CardDAV/tasks/notes. Threat scanning leans on the rspamd ML/neural already running on both mail VMs and adds a Sublime-Security-style rule editor. IRC is the existing Chatter `irc_client`/`irc_manager` vendored as a static library; team channels (**MC1 Channels** — never the S-word) reuse Chatter's schema and a new WSS server. External-account aggregation reuses the `stacksmith-agent` `/mail/fetch` endpoints already shipped today. Auth: AD/LDAPS bind to mc1desktop for homelab, local users for cloud, WebAuthn first-class with TOTP/SMS/Email OTP step-ups; per-message encryption supports password / hash-link / JWT modes. Build phases run 2a→2i with explicit ship gates. Section 1 lists 20 propose-only decisions Dave must sign off on before any code is written, per the "never decide infra alone" rule.

---

## 1. Decisions needed from Dave (before any code)

These are the only places this plan deliberately leaves ambiguity. Each item lists the recommendation and the alternative(s) so we can knock them out one-by-one.

| # | Decision | Recommendation | Alternative(s) | Why it matters |
|---|----------|----------------|----------------|----------------|
| D1 | **Build vs fork** | Build custom on Celenite stack — C++ daemon + PHP-FPM UI | Fork Roundcube; Fork SOGo; Wrap Mailcow | Fork = faster but inherits 3rd-party theming + perf assumptions that fight Celenite. Custom = matches every other MC1 app. |
| D2 | **C++ webmail core OR Go core?** | C++ daemon (Celenite parity with Chatter, BackDraft, DSPEncoder) | Go daemon (consistent with `stacksmith-agent`) | The agent is Go because it's a fleet binary. The webmail is an *app*. App = C++. |
| D3 | **PHP IMAP library** | Horde Imap_Client (RFC-strict, async, modern, no PECL ext) | Roundcube `rcube_imap_generic` (battle-tested but coupled to RC); `php-imap` ext (ancient C-IMAP wrapper, no TLS pinning) | Horde compiles cleanly into a vendor bundle, supports PREAUTH, SASL, GSSAPI, no global state. |
| D4 | **C++ MIME library (parse/build, S/MIME, PGP wrap)** | Vmime (active, MIT, S/MIME + PGP hooks, modern C++17) | libetpan (still used by Claws — proven but C-style, harder to integrate); mailcore2 (Apple-leaning, harder cross-build) | Vmime fits Celenite C++17 + OpenSSL pattern already in Chatter. |
| D5 | **PGP integration mode** | GnuPG via shell + per-user homedir (`~vmail/<user>/.gnupg`) for sign/encrypt; OpenPGP.js in browser ONLY for "encrypt for recipient who has no PGP" + draft-time previews. Keys never leave the daemon. | libgpgme bindings (cleaner API but adds dep + libassuan IPC); OpenPGP.js for everything (private key in browser = unacceptable per Dave's security posture) | Server-side keys = server can sign on cron, search encrypted bodies via decrypted index, and replay. Browser-only PGP can't do those. |
| D6 | **Calendar/Contacts backend** | SabreDAV (PHP CalDAV/CardDAV server, embedded into our PHP-FPM pool, MariaDB-backed) | Radicale (Python, separate process — wrong stack); Baikal (a SabreDAV wrapper — fine but adds a UI we don't want); custom (12+ months of RFC work) | SabreDAV is what Nextcloud and ownCloud use under the hood. We embed the library, not Baikal's UI. |
| D7 | **Threat scanning topology** | Lean on existing rspamd ML + neural on mc1-mail and ovh-us-east. The webmail does NOT re-scan — it surfaces rspamd verdicts and adds a Sublime-Security-style **rule editor UI** for power users. | Add ClamAV-side detonation sandbox (heavy); add a third-party API (Sublime, Cloudflare Email Sec) — paid + external dep | rspamd already does the work. We expose what's there + let Dave write detection rules in the UI. |
| D8 | **IRC client engine** | Reuse Chatter's existing C++ `IrcClient`/`IrcManager` as a static library linked into the webmail daemon (or call Chatter over its API) | libpurple (heavy, GTK deps, C); irssi-proxy (means running irssi alongside — extra moving piece); custom from scratch | Chatter is already RFC 2812 + IRCv3 + 30 slash commands. Don't rewrite. |
| D9 | **Chatter merge vs wrap** | **Wrap** Chatter via its existing API; Mcaster1Webmail's UI embeds Chatter's chat panel and DM interfaces; Chatter daemon stays separate. | Merge — fork Chatter source into the webmail repo (kills Chatter as a standalone product); Iframe embed (ugly, breaks SSO and theme parity) | Chatter is a shipped product on its own port (9560). Merging breaks its independent users. Wrapping = thin proxy in the webmail PHP layer + shared session token. |
| D10 | **Team-channels feature name** | **MC1 Channels** (consumer-facing) / `mc1_channels` (code) — leveraging existing Chatter channel tables | Alternatives: "MC1 Comms", "Squads", "Rooms", "Crew" — pick one. NEVER use the S-word per Dave's directive. | Locked-in naming up front avoids rename churn. |
| D11 | **Auth realms — homelab vs cloud** | Homelab: AD/LDAPS bind to `mc1desktop` (`bthlcorp.local`). Cloud: local DB users (mariadb) + optional OIDC/Keycloak later. Same code path; realm picked by config. | Single AD realm for both (cloud users would need VPN to mc1desktop — unacceptable); only OIDC (no AD homelab integration — fails the spec) | Per the project memo: "Real users authenticate against AD on mc1desktop … separate auth realm but same UI." |
| D12 | **Maintenance-user model** | Separate AD security group (`MC1Webmail-Maintainers`) on bthlcorp.local; cloud equivalent = a `role='maintainer'` flag on local users table. UI gates "raw payload viewer / queue dump / log stream" behind this. | Per-user `is_maintainer` flag with no group (harder to audit); split UI on a different port (more infra, more decisions) | Group-based delegation is how every other AD-aware app in the org works. |
| D13 | **Per-message encryption mode default** | All three modes available: password, hash-link (one-time), JWT-token. Default = password. | Default to JWT (more "modern" but breaks for non-tech recipients) | Spec calls for all three; default = path of least friction. |
| D14 | **Second-factor primary** | WebAuthn / FIDO2 first-class; TOTP is fallback; SMS OTP is opt-in only (carrier risk); Email OTP for account-recovery only. | Make TOTP primary (matches most user expectation but weaker); SMS first (Dave already noted he wants away from SMS) | Matches Dave's Teleport WebAuthn pattern. |
| D15 | **External-account storage** | Per-user IMAP source CRUD lives in `Mcaster1Webmail` UI (NOT in StackSmith admin). The webmail PHP backend calls the existing `stacksmith-agent` `/mail/fetch` endpoints over the agent's TLS API. mbsync runs on the mail VM, NOT in the webmail container. | Move mbsync into the webmail daemon (would break the homelab/cloud separation) | The plumbing already exists in `agent/mail_fetch.go` — reuse, don't rebuild. |
| D16 | **Ports — homelab + cloud** | Homelab webmail: **9595** (HTTPS, daemon owns TLS). Cloud webmail: **9596** (HTTPS). Both deliberately adjacent to StackSmith (9580/9581) and agent (9590) for fleet-mental-model coherence. Avoids 9560 (Chatter) and 9570 (DSPEncoder). Optional WebSocket: 9597/9598. | 8443 (collision risk with everything); 443 (requires root + hard collision with anything else on port 443); pick anything else | Stays inside the 95xx Mcaster1 reservation pattern. **Dave: confirm.** |
| D17 | **TLS cert source** | Reuse BTHL CA wildcard (`*.bthlcorp.local`) for homelab; reuse Let's Encrypt wildcard already on ovh-us-east for cloud. | mTLS only (overkill for browser-facing); split certs per app (more cert mgmt) | Already paid-for and rotated. |
| D18 | **Session/storage DB** | New MariaDB schema `mcaster1_webmail` (separate from `mcaster1_chatter` and `mcaster1_stacksmith`). NO foreign keys per Dave standard. | Reuse `mcaster1_chatter` (couples lifecycles); SQLite (won't survive multi-instance) | App isolation matches every other Celenite app. |
| D19 | **Qt6 desktop client — phase or skip?** | Phase 2e (last) — same C++ API, native macOS/Win/Linux client. Use Mcaster1AMP's Qt6 patterns. | Skip entirely — only ship web. | Spec doesn't demand it for v1, but Celenite stack is "C++ core + interchangeable UIs." |
| D20 | **CalDAV/CardDAV port — embedded vs separate** | Embedded into the same PHP-FPM under the same daemon (paths `/dav/cal/*`, `/dav/card/*`) so clients (Apple Calendar, Thunderbird, DAVx⁵) point to `https://webmail.bthlcorp.local:9595/dav/...`. | Separate Sabre listener on its own port (extra moving piece) | One TLS endpoint = one cert, one auth realm, one log stream. |

**Hard rule:** none of D1–D20 gets implemented before Dave signs off. Per `feedback_never_decide_infra_alone.md` this is propose-only.

---

## 2. Repo & directory layout

Top-level path: `~/dev/01_mcaster1.com/Mcaster1Webmail/`. Mirrors Celenite stack apps (Chatter, StackSmith, BackDraft).

```
Mcaster1Webmail/
├── CLAUDE.md                     # Project context (mirrors Chatter/StackSmith pattern)
├── README.md                     # Public docs
├── CHANGELOG.md
├── LICENSE.md
├── VERSION.txt
├── Makefile                      # build all C++ targets, package web/, run tests
├── Jenkinsfile                   # 9-stage pipeline (deps/build/test/SAST/DAST/package/archive)
├── .gitlab-ci.yml                # mirror of Jenkinsfile
├── docker-compose.yml            # local dev: daemon + php-fpm + mariadb + redis
├── Dockerfile                    # multi-stage: build daemon -> runtime image
├── src/                          # C++17 daemon
│   ├── main.cpp                  # entry, signals, lifecycle, HTTPS bring-up
│   ├── http/                     # HTTPS server (OpenSSL + epoll, Chatter pattern)
│   │   ├── server.cpp/.h
│   │   ├── tls.cpp/.h
│   │   ├── fastcgi_proxy.cpp/.h  # to per-app PHP-FPM Unix socket
│   │   └── static_serve.cpp/.h
│   ├── auth/
│   │   ├── ldap_bind.cpp/.h      # LDAPS to mc1desktop (homelab)
│   │   ├── local_db.cpp/.h       # MariaDB users (cloud)
│   │   ├── webauthn.cpp/.h       # FIDO2 server-side (libfido2)
│   │   ├── totp.cpp/.h           # RFC 6238
│   │   ├── otp_sms.cpp/.h        # Twilio adapter (or whatever D-decides)
│   │   ├── otp_email.cpp/.h
│   │   ├── session.cpp/.h        # token mgmt
│   │   └── realm.cpp/.h          # homelab vs cloud strategy switch
│   ├── mail/
│   │   ├── imap_client.cpp/.h    # Vmime wrapper, IMAPS only
│   │   ├── smtp_client.cpp/.h    # Submission via :587 STARTTLS
│   │   ├── mime_builder.cpp/.h
│   │   ├── mime_parser.cpp/.h
│   │   ├── thread_index.cpp/.h   # JWZ threading
│   │   ├── search.cpp/.h         # full-text via SQLite FTS5 cache
│   │   └── attachment.cpp/.h
│   ├── crypto/
│   │   ├── pgp_engine.cpp/.h     # GnuPG shell wrapper (per-user homedir)
│   │   ├── smime.cpp/.h          # via Vmime + OpenSSL
│   │   ├── per_msg_password.cpp  # mode 1
│   │   ├── per_msg_hashlink.cpp  # mode 2
│   │   ├── per_msg_jwt.cpp       # mode 3
│   │   └── keyserver_proxy.cpp   # WKD + hkps://keys.openpgp.org proxy
│   ├── dav/
│   │   ├── caldav_proxy.cpp/.h   # SabreDAV runs in PHP; this only enforces auth + audit
│   │   └── carddav_proxy.cpp/.h
│   ├── chat/
│   │   ├── chatter_bridge.cpp/.h # talks to Chatter daemon API on :9560
│   │   └── irc_link.cpp/.h       # optional direct link to Chatter's IrcManager (D8)
│   ├── threat/
│   │   ├── rspamd_client.cpp/.h  # /history, /scan, /symbols
│   │   ├── rule_engine.cpp/.h    # Sublime-style YAML rule applier
│   │   └── verdict.cpp/.h        # combined score across rspamd + local rules
│   ├── fetch/
│   │   └── agent_proxy.cpp/.h    # talks to stacksmith-agent /mail/fetch (D15)
│   ├── api/                      # REST handler dispatch
│   │   ├── routes.cpp/.h
│   │   └── handlers/             # one cpp per resource (mail, contacts, cal, chat, …)
│   ├── db/
│   │   ├── mariadb.cpp/.h        # PDO-equivalent (no FKs)
│   │   ├── migrate.cpp/.h
│   │   └── models/               # users, sessions, messages-cache, contacts, events…
│   ├── util/
│   │   ├── worker_pool.cpp/.h    # hardware-aware (Chatter pattern)
│   │   ├── ring_buffer.cpp/.h    # SPSC lock-free
│   │   ├── logger.cpp/.h
│   │   └── config.cpp/.h         # YAML loader
│   └── external/                 # vendored headers (json, vmime, libfido2, etc.)
├── web/                          # PHP 8.2 web client (FastCGI)
│   ├── login.php
│   ├── inbox.php
│   ├── compose.php
│   ├── message.php
│   ├── contacts.php
│   ├── calendar.php
│   ├── tasks.php
│   ├── notes.php
│   ├── chat.php                  # embeds Chatter UI via API
│   ├── channels.php              # MC1 Channels (D10)
│   ├── irc.php                   # IRC tab
│   ├── settings.php              # PGP keys, 2FA, accounts, prefs
│   ├── maintenance.php           # gated by D12 group; raw payload, queue dump, log stream
│   ├── public/                   # one-time-link landing pages (per-msg encrypted reads)
│   │   ├── decrypt-password.php
│   │   ├── decrypt-hash.php
│   │   └── decrypt-token.php
│   ├── app/
│   │   ├── inc/                  # mirrors Chatter/StackSmith pattern
│   │   │   ├── config.php
│   │   │   ├── db.php
│   │   │   ├── auth.php
│   │   │   ├── api_client.php    # talks to local C++ daemon via FastCGI loopback
│   │   │   ├── pgp.php           # thin wrapper that calls daemon's /api/v1/pgp/*
│   │   │   ├── header.php        # CSS design system + topbar + sidebar (matches StackSmith)
│   │   │   └── footer.php
│   │   └── api/                  # PHP-side endpoints for browser AJAX (JSON-only)
│   │       ├── mail/
│   │       ├── contacts/
│   │       ├── calendar/
│   │       ├── tasks/
│   │       ├── chat/
│   │       ├── auth/
│   │       └── pgp/
│   ├── static/
│   │   ├── css/                  # design tokens + theme parity with cloud-mail.php
│   │   ├── js/                   # vanilla JS modules; no React for parity
│   │   └── img/
│   └── uploads/                  # attachments staging
├── desktop/                      # Qt6 native client (Phase 2e)
│   ├── api/
│   ├── platform/
│   ├── widgets/
│   └── resources/
├── ansible/                      # standard Mcaster1 playbook layout
│   ├── ansible.cfg
│   ├── inventory/hosts.yml
│   ├── roles/
│   │   ├── webmail-homelab/
│   │   └── webmail-cloud/
│   ├── deploy-homelab.yml
│   ├── deploy-cloud.yml
│   ├── diff-site.yml
│   ├── pull-site.yml
│   ├── push-site.yml
│   └── ping.yml
├── docker/
│   ├── Dockerfile.daemon
│   ├── Dockerfile.fpm
│   ├── docker-compose.dev.yml
│   └── entrypoint.sh
├── etc/
│   ├── Mcaster1Webmail.yaml.example   # config: ports, TLS, DB, AD bind, realm, GnuPG, Chatter URL
│   ├── webmail-fpm.conf               # dedicated PHP-FPM pool (Unix socket)
│   ├── webmail-php.ini
│   ├── mcaster1-webmail.service       # systemd unit
│   └── logrotate.conf
├── sql/
│   ├── schema.sql
│   └── migrations/
│       └── 001_initial.sql
├── scripts/
│   ├── build.sh
│   ├── package.sh
│   ├── make-self-signed.sh
│   └── seed-admin.sh
├── docs/
│   ├── architecture.md
│   ├── auth-flows.md
│   ├── pgp-design.md
│   ├── api.md
│   └── deployment.md
└── test/
    ├── unit/        # C++ Catch2
    ├── integration/ # IMAP/SMTP/CalDAV harness
    └── e2e/         # Codeception (PHP UI)
```

This layout is **identical in shape** to `Mcaster1Chatter/` and `Mcaster1StackSmith/` — the org has muscle memory for it.

---

## 3. Library choices — concrete pros/cons

### 3.1 PHP IMAP/SMTP

| Library | Pros | Cons | Verdict |
|---------|------|------|---------|
| **Horde Imap_Client** | Pure PHP, RFC-strict, async-friendly via Horde's Stream layer, no PECL deps, supports SASL/GSSAPI/PREAUTH/CONDSTORE/QRESYNC, MIT-ish license, vendorable. | Documentation is sparse; Horde mainline development is slower than 5 yrs ago. | **Recommended for the PHP layer's lightweight IMAP needs (e.g. account-validation pings, settings UI).** |
| Roundcube `rcube_imap_generic` | Battle-tested across millions of installs. | Tightly coupled to Roundcube's `rcube_db`, `rcube_session`, etc. — extracting it is messy. | Skip — fork-or-nothing. |
| `php-imap` (c-client) | Convenient. | Wraps the unmaintained UW c-client; TLS pinning is impossible; PHP team has been signaling deprecation for years. | **Reject** (fails Dave's TLS-mandate). |

### 3.2 C++ MIME / IMAP / SMTP

| Library | Pros | Cons | Verdict |
|---------|------|------|---------|
| **Vmime** | Active, MIT, modern C++17, supports IMAPS/POP3S/SMTPS, S/MIME hooks via OpenSSL, MIME parser/builder, strong character-set handling. | Smaller community than libetpan. | **Recommended for the C++ daemon.** |
| libetpan | Proven (Claws Mail uses it). | C-style API; harder to bind to modern C++ idioms; threading model is dated. | Fallback only if Vmime fails on any specific RFC corner. |
| mailcore2 | Apple-leaning, async patterns. | macOS bias, harder cross-build to Debian; brings dispatch_queue dependencies. | Reject. |

### 3.3 PGP / GnuPG / OpenPGP

| Approach | Pros | Cons | Verdict |
|----------|------|------|---------|
| **GnuPG via shell + per-user `~vmail/<user>/.gnupg`** | Battle-tested, RFC-perfect, supports keyservers, WKD, web-of-trust, smartcards. Dave's daemon controls everything. | Subprocess overhead; argument-injection requires careful escaping. | **Recommended for sign/encrypt/decrypt/verify on server.** |
| OpenPGP.js (browser-side) | Truly E2E (private key never touches server). | Private key in browser localStorage = single-bug == catastrophic; no server-side index of encrypted bodies; no cron sign. | **Adjunct only:** use for "encrypt to recipient who has no PGP" + draft preview. |
| libgpgme bindings | Cleaner API. | Adds libassuan IPC dep, a third runtime per request, and we'd still call gpg-agent. | Skip — gain doesn't justify added moving part. |

Web-of-trust UI: visualize signatures (D3.js force graph) but we **do not** implement WoT-validity logic ourselves — we use `gpg --check-signatures` and surface the result.

### 3.4 Calendar / Contacts / Tasks

| Option | Pros | Cons | Verdict |
|--------|------|------|---------|
| **SabreDAV (library, embedded in our PHP-FPM)** | Powers Nextcloud, ownCloud, Baikal. CalDAV/CardDAV/WebDAV-class compliance. MIT. | PHP-only; means CalDAV traffic flows through PHP-FPM (fine — DAV is low-RPS). | **Recommended.** Embed library; we own the routing + auth via the C++ daemon's auth middleware. |
| Radicale | Lightweight Python. | Wrong language stack; separate process; auth integration messy. | Reject. |
| Baikal | Drop-in SabreDAV+SQLite app. | Comes with a UI we don't want and an auth realm we'd have to disable. | Reject. |
| Custom | Full control. | 12+ months of RFC4791/RFC6352 work. | Reject. |

### 3.5 Threat scanning

| Approach | Pros | Cons | Verdict |
|----------|------|------|---------|
| **Surface rspamd ML + neural verdicts already running on mc1-mail / ovh-us-east** | Zero new infra. rspamd already does Bayes, neural, fuzzy, DKIM/SPF/DMARC, DNSBLs. Webmail just reads `/history` + `/symbols`. | Doesn't add anything new for "cutting edge" claim. | **Recommended baseline.** |
| **Sublime-Security-style rule editor (additive)** | Power-user feature: write YAML/JSON rules ("subject contains X AND from-domain != reply-to-domain") on top of rspamd. We host the editor + execute rules in C++ daemon at delivery-time using IMAP IDLE on the maintenance user's view. | Some implementation work. | **Recommended addition.** Differentiator. |
| Snyk-style scanner | Snyk is for code, not email. | N/A | Reject (mis-applied analogy). |
| External commercial API (e.g. Cloudflare Email Sec, Proofpoint) | Cutting edge. | Paid, external dep, telemetry to vendor. | Reject unless Dave wants it. |

### 3.6 Real IRC client (D8)

Reuse Chatter's existing `src/irc_client.cpp` + `src/irc_manager.cpp` as a **vendored static library** linked into the webmail daemon. The Chatter team (Dave) already RFC-2812 + IRCv3 compliant, has 30 slash commands, MySQL-queue inbound/outbound flow, dangerous-command blocklist (OPER/KILL/DIE/etc.). Linking-not-rewriting saves 6+ weeks.

Alternative if Dave wants Chatter to remain unmodified: webmail PHP layer talks to Chatter's existing API on :9560 — a thinner integration but introduces inter-app latency and a second auth handshake. **Recommendation: vendor as a library**, open D8 for sign-off.

---

## 4. Both-instance topology

Single codebase. Two deploys. Configuration-only differences. Theme parity 100% (same `static/css/`, same `header.php`, same brand assets).

```
┌─────────────────────────── HOMELAB ───────────────────────────┐
│ webmail.bthlcorp.local:9595 (HTTPS, daemon TLS, no proxy)     │
│  ├── auth realm = "homelab"  → LDAPS bind to mc1desktop       │
│  ├── IMAP/SMTP target = mc1-mail (10.3.3.30:993/587)          │
│  ├── agent backend = stacksmith-agent on 10.3.3.30:9590       │
│  ├── chatter URL = chatter.bthlcorp.local:9560                │
│  ├── DB = mariadb on mc1-mail or mc1desktop, schema mcaster1_webmail │
│  └── TLS cert = BTHL CA wildcard *.bthlcorp.local             │
└────────────────────────────────────────────────────────────────┘
                              │  (shared image, shared theme)
┌─────────────────────────── CLOUD ────────────────────────────┐
│ webmail.mcaster1.com:9596 (HTTPS, daemon TLS, no proxy)       │
│  ├── auth realm = "cloud" → local mariadb users + WebAuthn    │
│  ├── IMAP/SMTP target = ovh-us-east (135.148.27.174:993/587)  │
│  ├── agent backend = stacksmith-agent-public on :9590          │
│  ├── chatter URL = chatter.mcaster1.com:9560 (if reused)      │
│  ├── DB = mariadb on ovh-us-east, schema mcaster1_webmail      │
│  └── TLS cert = Let's Encrypt wildcard *.mcaster1.com          │
└────────────────────────────────────────────────────────────────┘
```

**Config-driven realm switch.** `etc/Mcaster1Webmail.yaml`:

```yaml
realm: homelab          # or "cloud"
http:
  bind: 0.0.0.0
  port: 9595
  tls_cert: /etc/ssl/bthl/fullchain.pem
  tls_key:  /etc/ssl/bthl/privkey.pem
auth:
  ldap:
    enabled: true
    url: ldaps://mc1desktop.bthlcorp.local
    base_dn: DC=bthlcorp,DC=local
    bind_dn_template: "{user}@bthlcorp.local"
    maintainer_group: CN=MC1Webmail-Maintainers,...
  local:
    enabled: false
mail:
  imap_host: mc1-mail.bthlcorp.local
  imap_port: 993
  smtp_host: mc1-mail.bthlcorp.local
  smtp_port: 587
agent:
  url: https://10.3.3.30:9590
  token_env: STACKSMITH_AGENT_TOKEN
chatter:
  url: https://chatter.bthlcorp.local:9560
  shared_session_secret_env: CHATTER_SHARED_SECRET
threat:
  rspamd_controller: http://127.0.0.1:11334
  rspamd_password_env: RSPAMD_CTRL_PW
pgp:
  homedir_template: "/var/vmail/{domain}/{user}/.gnupg"
encryption:
  per_message_default: password   # password|hash|jwt
```

The cloud config is identical-shaped, just realm-flipped. **No code branches on realm beyond auth.realm strategy injection.**

**No reverse proxy. No nginx/ingress in front.** Per `feedback_backdraft_is_the_httpd.md` the daemon owns 9595/9596 from `accept()` to `response`. (Re-reading that memory was the trigger for me writing this paragraph.)

---

## 5. Auth design

### 5.1 Realm strategies (D11)

```
auth/realm.cpp dispatches to one of:
  - LDAPRealm   (homelab; LDAPS to mc1desktop, bthlcorp.local)
  - LocalRealm  (cloud; mariadb users + bcrypt/argon2id)
  - OIDCRealm   (later; cloud Keycloak when D-decided)
```

All realms produce the same `Principal { uid, dn-or-email, groups[], realm }` and the rest of the code is realm-blind.

### 5.2 First-factor preference (D14)

WebAuthn FIDO2 → TOTP → password+EmailOTP, in that order. Configurable per-user, opt-up encouraged. Server-side credential storage uses **libfido2** (already used in Teleport-style orgs).

### 5.3 Second-factor / step-up

Triggered for: changing PGP keys, exporting maildir, changing forwarding rules, viewing the maintenance pages, decrypting any per-message-encrypted content.

Methods (from spec): TOTP, SMS OTP, Email OTP, WebAuthn re-prompt. Per-user preference; admin can force-set.

### 5.4 Maintenance access (D12)

Group membership check on every maintenance-route request. UI components are **server-rendered hidden**, not just CSS-hidden — `web/maintenance.php` 403s without group membership. Maintenance features:

- Raw RFC822 payload viewer (per-message)
- Live IMAP IDLE wire dump
- Rspamd `/history` + `/symbols` raw JSON
- Postfix queue dump (via stacksmith-agent `/mail/queue`)
- Mail.log live tail (via agent `/mail/logs`)
- Per-account fetch logs (agent `/mail/fetch/log`)
- GnuPG keyring dumps for any user (with audit trail)
- Session/token list with revoke

### 5.5 PGP per-user mgmt

`web/settings.php#pgp` calls C++ daemon endpoints:

```
POST   /api/v1/pgp/key/generate       (uid, passphrase)  # gpg --batch --gen-key in user's homedir
POST   /api/v1/pgp/key/import         (armored)
GET    /api/v1/pgp/key/export         (uid, format=ascii|binary, secret=false)
DELETE /api/v1/pgp/key/{fingerprint}
GET    /api/v1/pgp/keys               (list user's own keys)
GET    /api/v1/pgp/contacts/keys      (cached recipient keys)
POST   /api/v1/pgp/keyserver/lookup   (email)            # WKD first, then hkps
POST   /api/v1/pgp/keyserver/upload   (fingerprint)
POST   /api/v1/pgp/sign               (text|message_id)
POST   /api/v1/pgp/encrypt            (recipients[], text|attachment)
POST   /api/v1/pgp/verify             (message_id)
POST   /api/v1/pgp/decrypt            (message_id, passphrase)
```

Key server: WKD first (RFC draft-koch-openpgp-webkey-service) → fallback `hkps://keys.openpgp.org` (verifying keyserver). No SKS pool — broken since 2019.

### 5.6 Per-message encryption (D13)

Three modes. All produce a one-time public URL on the cloud realm; URL recipient page lives at `web/public/decrypt-{password|hash|token}.php`.

| Mode | Wire format | UX |
|------|-------------|----|
| **Password** | Body encrypted with AES-256-GCM, key = PBKDF2(SHA-256, recipient-known shared password). Server stores ciphertext + salt; password is OOB. | Recipient enters password → page decrypts client-side via SubtleCrypto. |
| **Hash-link** | One-time URL with random 256-bit hash; server stores ciphertext keyed by hash; URL is single-use, expires after read or N hours. | Recipient just clicks. Server burns the row on first GET. |
| **JWT-token** | Server signs a JWT containing `kid` + `exp`; ciphertext keyed by kid; signature verified at landing page. | Recipient clicks link with `?t=<jwt>`. Server validates + decrypts. |

All three modes stack atop TLS 1.3. None of them are the same as PGP; user picks PGP **or** one of these three when composing.

---

## 6. Messaging integration

### 6.1 Direct messaging (Chatter wrap, D9)

`web/chat.php` mounts an iframe-less embed of Chatter via shared session secret + cross-origin token grant. C++ daemon calls Chatter's `/api/auth/exchange` endpoint to convert Mcaster1Webmail session → Chatter session. UX presents a unified sidebar: Mail / Channels / DMs / IRC / Calendar / Tasks / Notes — all in same shell.

### 6.2 Real IRC (D8)

Vendored Chatter `irc_client` + `irc_manager` static lib. UI = port of Chatter's `chat.php` IRC tab. MariaDB tables `user_irc_networks`, `user_irc_channels`, `user_irc_ignores`, `user_irc_messages`, `user_irc_outbound` — copy schema verbatim.

### 6.3 Team channels — MC1 Channels (D10)

Conceptually = group channels with persistent history, mentions, threads, file attachments, presence. Implementation:

- DB = same `channels`, `channel_members`, `messages` tables as Chatter (vendored schema).
- Real-time = WebSocket on port 9597 (homelab) / 9598 (cloud) via the C++ daemon's WS server.
- UI = `web/channels.php` with sidebar of channels + thread pane.
- Slash commands re-use Chatter's command set.
- **Naming forbidden words**: do not use "Slack" anywhere — code identifiers, doc strings, commit msgs, UI strings, route paths. Use `mc1_channels` / `MC1 Channels`.

---

## 7. Calendar + groupware

All on SabreDAV (D6) embedded into PHP-FPM.

| Feature | RFC | Path | Storage |
|---------|-----|------|---------|
| Calendar | RFC 4791 (CalDAV) | `/dav/cal/<user>/...` | mariadb `calendars`, `calendar_objects` |
| Contacts | RFC 6352 (CardDAV) | `/dav/card/<user>/...` | mariadb `addressbooks`, `cards` |
| Tasks | RFC 4791 (VTODO) | inside CalDAV | same as calendar |
| Shared folders | WebDAV ACL | `/dav/shared/...` | mariadb sharing_acl table |
| Notes | iCalendar VJOURNAL or custom | `/dav/notes/<user>/...` | mariadb `notes` |
| Free/busy | RFC 4791 §7.10 | `/dav/cal/<user>/freebusy` | computed |

External clients (Apple Calendar, Thunderbird, DAVx⁵) configure once: `https://webmail.bthlcorp.local:9595/dav/` and the app discovers the rest via PROPFIND.

Auth on `/dav/*` is HTTP Basic over TLS — required for desktop CalDAV clients. Server enforces step-up where needed (changing calendar = no step-up; sharing = step-up).

---

## 8. External account aggregation (D15)

**Reuse the agent's existing `/mail/fetch` endpoints** (`agent/mail_fetch.go`). Mcaster1Webmail's PHP layer talks to the local agent over its TLS API for per-user IMAP source CRUD. Per-user UI in `web/settings.php#accounts`:

- Add IMAP source (manual creds → encrypted at rest by agent)
- Add Gmail (OAuth2 → token stored)
- Add Microsoft 365 (Microsoft Graph OAuth2)
- List sources, edit, delete, run-now, view last-run log
- Schedule (cron-equivalent, agent-driven)

**OAuth2 plumbing** is new. Add to webmail daemon:

```
src/oauth/
  ├── google.cpp/.h         # PKCE + offline_access
  ├── microsoft.cpp/.h      # MS Graph
  └── token_store.cpp/.h    # encrypted (libsodium secretstream)
```

Outbound from those accounts: respect each account's configured SMTP (Gmail SMTP, M365 SMTP, custom). Fallback per spec: relay through mc1-mail (homelab) or ovh-us-east (cloud).

---

## 9. Transport & ports (D16)

| Where | Port | Proto | Purpose |
|-------|------|-------|---------|
| Webmail daemon (homelab) | **9595** | HTTPS | UI + REST API + DAV |
| Webmail daemon (cloud) | **9596** | HTTPS | UI + REST API + DAV |
| Webmail WebSocket (homelab) | **9597** | WSS | MC1 Channels, IRC live, mail-new push |
| Webmail WebSocket (cloud) | **9598** | WSS | same |
| StackSmith (existing) | 9580/9581 | HTTPS | not touched |
| stacksmith-agent (existing) | 9590 | HTTPS | not touched |
| Chatter (existing) | 9560 | HTTPS | reused via API |
| mc1-mail / ovh-us-east SMTP/IMAP | 25/465/587/993/143 | SMTP/IMAPS | not changed |

**No reverse proxy.** Daemon binds 9595/9596 directly. TLS terminates in C++. Port 80/443 untouched.

---

## 10. Phased build order

| Phase | Scope | Duration estimate (Dave-time) | Dependencies |
|-------|-------|-------------------------------|--------------|
| **2a** | Skeleton: repo bootstrap, CLAUDE.md, Makefile, Dockerfile, docker-compose, schema.sql, etc/yaml. C++ daemon stub serving `/health`. PHP-FPM pool + `login.php` placeholder. | 1 week | D1-D4, D11, D16, D17, D18 |
| **2b** | Auth: LDAPS realm + local realm; session mgmt; WebAuthn enrolment; TOTP; Email OTP. **Maintenance group** wired. `inbox.php` read-only via Vmime IMAPS to mc1-mail. | 2 weeks | 2a + D11, D12, D14 |
| **2c** | Compose + send via SMTP submission. PGP key gen / import / export / sign / encrypt / verify / decrypt. Per-message encryption modes (D13). One-time-link landing pages. | 3 weeks | 2b + D5, D13 |
| **2d** | Threading, search (FTS5 cache), filters, drafts, folders, attachments. mbsync external accounts UI (D15). OAuth2 Gmail + M365. | 2 weeks | 2c + D15 |
| **2e** | SabreDAV calendar/contacts/tasks/notes; CalDAV/CardDAV `/dav/*` mount; web UI for cal/contacts/tasks/notes. | 3 weeks | 2d + D6, D20 |
| **2f** | Chatter wrap (D9); MC1 Channels (D10) — DB + WS server + UI; IRC tab via vendored Chatter lib. | 2 weeks | 2e + D8, D9, D10 |
| **2g** | Threat scanning surfacing: rspamd `/history` reader, symbol display, allow/block UI; Sublime-style rule editor. | 1 week | 2f + D7 |
| **2h** | Cloud realm rollout: deploy on ovh-us-east, separate auth, public DNS, LE cert, smoke tests. Theme parity verification. | 1 week | 2g |
| **2i** | Qt6 desktop client (D19), if greenlit. | 4 weeks | 2h + D19 |

**Critical path:** 2a → 2b → 2c. Everything else can branch.

**Ship gate per phase:** Dave reviews + manual smoke + Codeception E2E green + SAST/DAST clean (Jenkinsfile) before next phase opens.

---

## 11. Observability, packaging, deploy

### 11.1 Systemd

`etc/mcaster1-webmail.service` (mirrors Chatter pattern):

```
[Unit]
After=network.target mariadb.service php8.2-fpm-webmail.service
Requires=mariadb.service

[Service]
Type=simple
User=mediacast1
ExecStart=/var/www/.../Mcaster1Webmail/build/mcaster1-webmail -c etc/Mcaster1Webmail.yaml
Restart=always
RestartSec=10s
```

PHP-FPM has its own pool: `etc/webmail-fpm.conf` → `/run/php/php8.2-fpm-webmail.sock`.

### 11.2 Logs

- `/var/log/mcaster1-webmail/daemon.log` — C++ daemon (rotated)
- `/var/log/mcaster1-webmail/access.log` — HTTP access (Combined log + request id)
- `/var/log/mcaster1-webmail/audit.log` — every auth event, every PGP op, every maintenance action
- `journalctl -u mcaster1-webmail -f` for live tail
- Maintenance UI exposes audit log slice with filtering

### 11.3 Ansible

`ansible/deploy-homelab.yml` and `ansible/deploy-cloud.yml`:

- pull from git tag
- compile daemon (or pull pre-built artifact from CI)
- rsync `web/` to webroot
- render `etc/Mcaster1Webmail.yaml` from template using vault'd secrets
- `systemctl daemon-reload && systemctl restart mcaster1-webmail`
- smoke `curl https://localhost:9595/health`

### 11.4 SAST/DAST

Mirror Chatter's Jenkinsfile: cppcheck + clang-tidy + flawfinder + semgrep on PHP + npm-audit + ZAP DAST against a docker-compose'd test stack. Same 9 stages.

### 11.5 Migrations

Schema migrations under `sql/migrations/NNN_<name>.sql`. Daemon refuses to start if `migrate.cpp` finds an unapplied migration unless `--auto-migrate` is set.

---

## 12. Theme parity with cloud-mail.php

The StackSmith MC1 Mail admin pages already define the visual language: `web/cloud-mail.php`, `web/mail-aliases.php`, `web/mail-domains.php`, `web/mail-fetch.php`, `web/mail-logs.php`, plus shared `web/app/inc/header.php` + `web/static/css/`. Mcaster1Webmail copies:

- The CSS design tokens (colors, spacing, typography) byte-for-byte
- The topbar + sidebar shell layout
- The card / table / form patterns
- The AJAX-only POST handler pattern at the top of every page (the StackSmith mail pages all do this — see `cloud-mail.php` lines 4-30)
- The `cloudAgent()`-style helper in `web/app/inc/cloud-agent.php` becomes `webmailDaemon()` for our local C++ API calls

End-user webmail extends the design system — it does **not** invent a new one.

---

## 13. Security posture (default-on)

- TLS 1.3 only, TLS 1.2 fallback explicitly opt-in.
- HSTS `max-age=31536000; includeSubDomains; preload`.
- CSP: `default-src 'self'; script-src 'self' 'wasm-unsafe-eval'; img-src 'self' data:; connect-src 'self' wss://...; frame-ancestors 'none';`
- All cookies: `Secure; HttpOnly; SameSite=Strict; __Host-` prefix.
- Rate limit per IP and per session (token bucket: 10 logins/min, 100 API calls/min, 5 password resets/hour).
- Argon2id for any password storage (cloud realm only).
- No `exit()` / `die()` in PHP per Mcaster1 standard.
- No FK constraints in MariaDB per Mcaster1 standard.
- Prepared statements only; `h()` for all HTML output.
- All API responses JSON-only (per `feedback_ajax_json_only.md`).
- Audit log is append-only with hash-chain (each row references previous row's SHA-256).
- DKIM/SPF/DMARC enforced inbound (rspamd already does this); outbound signed (existing DKIM keys on mc1-mail and ovh-us-east).

---

## 14. Open risks / unknowns

| # | Risk | Mitigation | Severity |
|---|------|------------|----------|
| R1 | **Calendar sync conflicts** between SabreDAV's CalDAV view and external clients (Apple Calendar gets aggressive about ETags). | Implement CalDAV-Sync (RFC 6578) early in 2e; test with three clients (Apple, Thunderbird, DAVx⁵). | High |
| R2 | **PGP UX is famously bad.** Users won't use it if it's three-clicks-deep. | Default-on auto-decrypt for messages addressed to keys the user owns. Inline key icons in headers. WKD on first compose. | High |
| R3 | **Chatter wrap auth handshake** could drift if Chatter changes its session model. | Pin Chatter version in webmail config; CI smoke against a Chatter container. | Medium |
| R4 | **Per-message hashlink revocation race** — recipient bookmarks the URL after first view. | Server burns the row atomically on first GET; stash a "burned-at" timestamp; subsequent GETs return 410 Gone. | Medium |
| R5 | **WebAuthn cross-device migration.** Users replace phones. | Allow N enrolled credentials per user; recovery via Email OTP gated by step-up. | Medium |
| R6 | **mbsync delta on large external accounts** (50k Gmail messages) hammers IMAP. | Initial sync uses `Maxmessages` cap + `Sync Pull` only (already in place); paginated catch-up. | Medium |
| R7 | **AD bind latency** from cloud to homelab if anyone tries to do cross-realm. | Realms are explicitly separate per D11; refuse cross-realm bind in code. | Low |
| R8 | **GnuPG passphrase prompt** in non-interactive C++ subprocess. | Use `--pinentry-mode loopback --passphrase-fd 0` and pass passphrase via stdin pipe; never argv. | Medium |
| R9 | **Sublime-style rule engine becomes a cron-job parser hell.** | Cap rule complexity (max 5 conditions per rule, max 50 rules per user), rule run timeout 200ms. | Medium |
| R10 | **Cloud realm without AD = weaker default for self-serve signups.** | Cloud disables open signup by default; Dave provisions accounts via UI. | Low |
| R11 | **Theme drift** between StackSmith admin pages and Mcaster1Webmail end-user pages over time. | Move shared CSS to a vendored package versioned in both repos; CI fails if hashes drift without a coordinated bump. | Low |
| R12 | **C++ HTTPS server bug surface** vs nginx. | Reuse Chatter/BackDraft battle-tested HTTPS code as a vendored static lib instead of starting fresh. | High |
| R13 | **WebSocket port (9597/9598) blocked by corporate firewalls** when homelab users VPN in from elsewhere. | Add fallback long-poll endpoint at `/api/v1/poll` for chat/IRC; HTTPS-only path. | Low |
| R14 | **Two-runtime debugging** (C++ + PHP) per Celenite trade-off. | Same mitigations as other Celenite apps: ASAN/UBSAN builds, cross-stack request-id propagation, audit log includes request_id. | Medium |
| R15 | **CalDAV authentication must accept HTTP Basic** — this fights modern security defaults. | Restrict `/dav/*` to the same TLS realm; enforce app-passwords (per-device tokens) generated in `settings.php#devices`; never use the user's main login. | High |

---

## 15. Out of scope (for v1)

- Mobile apps (use DAVx⁵ + a generic IMAP app for now)
- E2E encrypted contacts / calendar (CalDAV doesn't support it portably)
- Multi-tenant white-labeling beyond the 2 deploys
- ActiveSync / EWS gateways (Microsoft proprietary; could come later)
- Built-in video/voice calls
- Built-in document editor (defer to whatever Dave wires for `cloud.*`)

---

## 16. UX layout, accessibility, composer, attachments

### 16.1 Three-pane layout (Thunderbird-like, more polished)

Reference UX from the screenshot Dave provided (Thunderbird with vertical 3-pane: Account/Folder list | Message list | Reading pane). Mcaster1Webmail ships at least these layouts, user-switchable per session and persisted per account:

| View mode | Description | Use case |
|---|---|---|
| **Vertical 3-pane** (default) | Folders left · message list center · reader right | Wide displays |
| **Horizontal 3-pane** | Folders left · message list top right · reader bottom right | Tall message previews |
| **Stacked** | Folders left · message list full width · reader as overlay drawer | Narrow displays / tablets |
| **Compact list** | Single message-list column; click row to open in modal | Triage mode |
| **Conversation / threaded** | Group by thread, collapsible, JWZ algorithm | Long email chains |
| **Calendar split** | Mail list + inline day/week calendar strip | Quick scheduling |

Reading-pane variants (chosen independently): rich HTML + quoted-collapse, plain text, raw RFC822 (maintenance only), source view, "card" mode (subject + preview + attachments at a glance).

### 16.2 Accessibility (blind-friendly, low-vision, motor)

Hard requirements baked into the design system:

- **WCAG 2.2 AA minimum, AAA for color contrast on body text.**
- All interactive controls reachable by keyboard; focus rings always visible (no `outline: none` ever).
- Skip-to-content links at the top of every page.
- ARIA landmarks on nav/main/aside/footer; ARIA live regions for "new mail arrived" announcements.
- Screen-reader–friendly message list: each row is a `role="article"` with semantic header.
- High-contrast theme (true black on white, true white on black) toggle.
- **Font controls in user preferences** — apply globally:
  - Family: System default, Inter, Atkinson Hyperlegible (dyslexia-friendly), JetBrains Mono, OpenDyslexic, Lexend.
  - Size: 12 / 14 / 16 / 18 / 20 / 24 px base; line-height auto-scales.
  - Weight: 300 / 400 / 500 / 600 / 700.
  - Letter-spacing + line-spacing sliders for low-vision users.
  - Per-pane override (smaller font in folder list, larger in reader, etc.).
- Reduced-motion mode (`prefers-reduced-motion` honored + manual override).
- Screen-reader-only labels on every icon-only button.
- VoiceOver / NVDA / JAWS smoke-tested per release in `test/a11y/`.
- Captioned shortcuts overlay (`?` to bring up keyboard cheat sheet — Gmail-style).

### 16.3 Notes manager (Dave: "I need a note manager in my webmail area")

New first-class app inside the webmail shell — `web/notes.php`. Persistence in `mcaster1_webmail.notes` (id, user_id, parent_id, title, body_md, body_html, tags_json, color, pinned, encrypted, created_at, updated_at) plus full-text index in `notes_fts` (FTS5).

Features:

- Markdown WYSIWYG editor (same engine as composer — see 16.4).
- Folder tree (parent_id self-ref, no FK).
- Tags + colors + pinning.
- Per-note encryption (PGP for the user's own key) — optional, marked with a lock icon.
- Notes can attach to mail messages (link from message detail → "Save as note" + back-reference).
- CalDAV VJOURNAL export so Apple Notes / DAVx⁵ can sync.
- Search via FTS5; filter by tag/color/pinned.
- Quick-capture global hotkey (`n` from anywhere).

### 16.4 WYSIWYG composer + attachments

| Concern | Choice | Reasoning |
|---|---|---|
| Editor | **TipTap** (ProseMirror-based) | MIT, modular, accessible, supports collaborative cursors later, no Slack-vibes default theme |
| Alternative considered | Squire (Fastmail's editor) | Smaller but less ecosystem |
| Rejected | TinyMCE / CKEditor | License/weight + dated UX |
| Output | HTML + matching plain-text alternative auto-generated (turndown) | Multipart/alternative on send |
| Drag-drop attachments | yes, with progress + per-file ClamAV scan before attachment is accepted | See 16.5 |
| Inline images | drag-drop or paste-from-clipboard, stored as `cid:` parts | Not as base64 in body |
| Templates | per-user signature library, snippet manager, scheduled send | All persisted in `mcaster1_webmail` |
| Smart-paste | strips MS Office cruft, sanitizes pasted HTML | Mandatory for security |

Composer features (must-have):
- Reply / Reply-all / Forward with quote-folding.
- Send Later (queued in DB, dispatched by cron).
- Encrypt: PGP-to-recipient · password · hash-link · JWT (per D5/D13).
- Attach from local · from previous-message · from cloud storage (later).
- Attachment preview pane.
- Markdown ↔ rich toggle.
- Spelling/grammar via browser-native APIs (no third-party telemetry).

### 16.5 Attachment & inline-content scanning

Every inbound attachment AND every outbound user-attached file MUST be scanned before being delivered, displayed, or sent. Multi-engine pipeline:

```
Attachment → tmp/upload/<uuid>
              │
              ├── ClamAV (clamscan + clamd, signatures via freshclam)        [primary, real-time]
              ├── YARA rules (open-source rule packs: Florian Roth, ReversingLabs OS)  [pattern]
              ├── libmagic / file(1) sanity check (detect mismatched extensions)        [type]
              ├── ssdeep / TLSH fuzzy hash → check against historical bad hashes        [recurrence]
              ├── VirusTotal free public API (4 req/min cap, env-keyed)               [reputation]
              ├── MalwareBazaar API (abuse.ch — free, no auth needed)                 [reputation]
              ├── URLhaus API (abuse.ch) for any URL extracted from body              [URL reputation]
              ├── Spamhaus DNSBL/DBL (already in rspamd path)                         [DNSBL]
              ├── Office macro detector (oletools / olevba)                           [doc-borne]
              └── PDF JS detector (pdfid.py / peepdf — open source)                   [pdf-borne]
              ↓
         Verdict aggregator → score 0..100
              ↓
         Decision: accept · quarantine · reject
              ↓ (if accepted)
         Stored with ESET-grade threat-score badge
```

Hard wired to use **only free / open-source / no-paid-key engines** unless Dave provisions a key. Each engine is an independent worker — one slow engine doesn't block the others. Total scan budget: 30 s with timeout-per-engine.

### 16.6 Threat-score rating system (ESET-grade)

Every message gets a 0–100 threat score plus a letter grade displayed in the message list and reader:

| Grade | Score | Color | Behavior |
|---|---|---|---|
| **A+** | 0–4 | green | All clean signals, DKIM+SPF+DMARC pass, known-good sender |
| **A** | 5–14 | green | Clean, minor noise |
| **B** | 15–29 | lime | Probably fine, but one factor wobbles |
| **C** | 30–49 | amber | Be careful — spammy markers or unverified sender |
| **D** | 50–69 | orange | High suspicion — likely phish/spam |
| **F** | 70–100 | red | Quarantined — block by default, recoverable from Spam |

Score components (each contributes weighted points, surfaced in a "why" tooltip):

- ClamAV / YARA detection (any hit = auto F)
- VirusTotal positives (per-engine ratio)
- MalwareBazaar / URLhaus reputation hits
- rspamd score + symbols (already calculated per `/mail/spam`)
- DKIM / SPF / DMARC pass/fail
- Sender history (first contact = +15; repeat known-good = -10)
- Body signals: external image trackers, urgency phrases, mismatch between display-name and From, IDN homograph, lookalike domain
- URL signals: URL count, redirect depth, shortener usage, freshly-registered domain, mismatch between visible text and href
- Attachment signals: macros enabled, encrypted ZIP, double extension, executable in archive
- Hash recurrence: same fuzzy hash seen in known-bad corpus
- Maintenance-user override (manual upvote/downvote feedback loop; trains a per-user model)

UI surface:

- Message list: small letter badge next to subject (color-coded) + score on hover.
- Reader pane: full breakdown — engines that fired, contributing factors, links to runbook.
- Maintenance view: raw JSON of every engine response, ability to re-scan, ability to upvote/downvote so future similar messages get adjusted.
- Per-domain trust list (manage in `settings.php#trust`).
- Nightly export to `mcaster1_webmail.threat_history` for trend graphs.

Storage: `mcaster1_webmail.message_threat_score` row per message_id with `score`, `grade`, `engines_json`, `verdict_at`, `reviewed_by_user_id`, `override_grade`. No FK constraints (per project rule).

### 16.7 Phase impact

These additions extend phase 2c (composer + attachments) and add a new **phase 2g+** for the multi-engine threat pipeline (was previously rspamd-only). Note manager slots into phase 2e alongside CalDAV/notes (already lists `notes.php`).

---

## 17. Critical Files for Implementation

The five files most critical to standing this up correctly — these are the load-bearing references the implementing agent must read first:

- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1Chatter/CLAUDE.md`
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1Chatter/src/main.cpp`
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/agent/mail_fetch.go`
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/web/cloud-mail.php`
- `/Users/dstjohn/dev/01_mcaster1.com/Mcaster1StackSmith/web/app/inc/header.php`
