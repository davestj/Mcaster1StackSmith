# Mcaster1Webmail — WebAuthn Implementation Plan

**Phase:** 2b.3.C (split into 2b.3.C.A skeleton and 2b.3.C.B production)
**Owner:** Dave St. John
**Last updated:** 2026-04-25
**Status:** **2b.3.C.A SHIPPED.** 2b.3.C.B reduced — see §9.2 update.

> **AUTH MODEL (Dave 2026-04-25, locked):**
> Primary auth is **password** (LDAPS for AD realm, argon2id for local realm).
> MFA is **opt-in by the user**, set up via `settings.php`. No factor is mandatory.
> WebAuthn is a **step-up factor only** — it does NOT replace password and does NOT
> become primary auth. Passkey / passwordless / discoverable-credential flows are
> **out of scope** for the entire 2b.3.C arc. Do not propose them again.

> Spec source: PHASE_2_WEBMAIL_PLAN.md D14 — "WebAuthn / FIDO2 first-class;
> TOTP is fallback; SMS OTP opt-in only; Email OTP for account-recovery only."
> "First-class" here means: WebAuthn is the preferred step-up factor, **not**
> a passwordless replacement for password+LDAPS in 2b.3. Passwordless / resident
> keys / passkeys are 2b.3.C.B work; the A skeleton is step-up only.

---

## 0. Why this matters

The two webmail deploys both terminate TLS 1.3 directly on the C++ daemon
(no nginx, no ingress). The browser attests to `origin` and `rpId` via the
WebAuthn ceremony, and we either pass or fail it server-side. We have no
proxy to outsource this to. There is also no Node/Python service to lean on:
this is C++17 + OpenSSL + a vendored CBOR decoder, full stop. The choices
below are made under that constraint.

---

## 1. Library choice

### Option A — vendor a minimal CBOR decoder, do crypto on OpenSSL ourselves *(RECOMMENDED for 2b.3.C.A)*

- **What we write:** ~400 LOC of C++ across `src/auth/webauthn.{h,cpp}`,
  `src/auth/cbor.{h,cpp}` (single-header decoder, vendored from
  `intel/tinycbor` or written from scratch — the subset we need is
  ~150 LOC: array, map, byte-string, text-string, unsigned, negative).
- **Crypto we use:** OpenSSL `EVP_DigestVerify` for ES256 (P-256 + SHA-256)
  and RS256 (RSA + SHA-256). Both already linked.
- **Attestation:** **NOT verified.** We require
  `attestation: "none"` in the creation options and ignore the
  `attStmt` field of `attestationObject`. We still parse `authData`
  to extract `credentialId`, `credentialPublicKey`, `signCount`, `aaguid`.
- **Build cost:** zero new deps. Adds two files plus the vendored CBOR header.
- **Dep weight on Trixie:** zero — only the existing `openssl` package.
- **Attestation depth:** **none** (intentional for A; see §9).
- **Risk:** if a future browser ships a non-COSE public key shape we miss
  it; mitigation is the COSE alg whitelist (only -7 ES256, -257 RS256).
- **Decision:** ship **2b.3.C.A** on this. Simpler, no new transitive deps,
  matches "no third-party SDKs that send data to vendors" rule (CLAUDE.md §2).

### Option B — link libfido2 *(RECOMMENDED for 2b.3.C.B)*

- **What it gives us:** full server-side WebAuthn ceremony (`fido_cred_*`,
  `fido_assert_*`), CBOR built in, attestation verification including
  packed/tpm/android-key/apple/fido-u2f formats, AAGUID metadata service
  parsing if we want it.
- **Build cost:** add `pkg-config --cflags libfido2`, `--libs libfido2`
  to the Makefile; on Trixie `apt install libfido2-dev` (already in the
  Debian Trixie main repo as `libfido2-1` + `libfido2-dev`). Brew
  on macOS: `brew install libfido2`.
- **Dep weight on Trixie:** transitive deps are libcbor, libudev, libpcsclite
  for client-side smartcard glue. Server-side we only use the credential/
  assertion verifier paths so the smartcard transitive is dead code at
  runtime. **All ~2 MB on disk.**
- **Attestation depth:** full (incl. AAGUID metadata-service hooks if the
  daemon has outbound connectivity).
- **Decision:** add libfido2 in **2b.3.C.B**, replace the hand-rolled CBOR
  + alg-whitelist verifier with `fido_cred_verify` / `fido_assert_verify`.
  Keep the storage layer untouched — only the parse/verify guts swap.

### Option C — `libwebauthn` (Solokeys / Yubico)

Multiple projects ship under that name; none are stable on Trixie main.
**Rejected** — we don't pull from non-distro sources for core auth.

### Option D — write our own CBOR + ES256/RS256 verify, **also** validate attestation

This is Option A plus 600 more LOC for the packed/none/fido-u2f attestation
formats. Worse than libfido2 (we'd be re-implementing it badly) and worse
than Option A (no shipping benefit until 2b.3.C.B). **Rejected.**

### Library decision matrix

| Option | New deps | Attestation | LOC we own | Phase |
|--------|----------|-------------|-----------|-------|
| A: vendored CBOR + OpenSSL | none | none (att="none" only) | ~400 | **2b.3.C.A** |
| B: libfido2 via pkg-config | libfido2 | full | ~150 (thinner) | **2b.3.C.B** |
| C: libwebauthn | non-distro | varies | ? | rejected |
| D: hand-roll attestation | none | full | ~1000 | rejected |

---

## 2. Endpoint shape

Mirrors the TOTP pattern (`mfa_handlers.cpp`) one-for-one. Wired into
`src/http/server.cpp` dispatch alongside the existing `mfa_` block.

### 2.1 `POST /api/v1/auth/webauthn/enroll/begin`

Auth: requires an authenticated session (post-login, step-up enrollment).

Server:
1. `auth(...)` to resolve `(Principal, session_token)`.
2. Generate 32 random bytes via `RAND_bytes` → b64url challenge.
3. Stash in `CredCache::put("webauthn_enroll:" + session_token, challenge_bytes)`.
   Note: CredCache values currently are `std::string`; raw bytes are fine
   because it's an `std::string` with `\0` allowed (see TOTP usage). Add a
   5-minute logical TTL by storing `<challenge>|<expires_unix>` and
   checking on `finish`.
4. Build the `PublicKeyCredentialCreationOptions` JSON:
   ```json
   {
     "ok": true,
     "publicKey": {
       "rp":   { "id": "<webauthn.rp_id from config>", "name": "Mcaster1Webmail" },
       "user": { "id": "<b64url of user_id>", "name": "<email>", "displayName": "<email>" },
       "challenge": "<b64url 32 bytes>",
       "pubKeyCredParams": [
         { "type": "public-key", "alg": -7   },
         { "type": "public-key", "alg": -257 }
       ],
       "timeout": 60000,
       "attestation": "none",
       "authenticatorSelection": {
         "userVerification": "preferred",
         "residentKey": "discouraged"
       },
       "excludeCredentials": [<rows from webauthn_credentials WHERE user_id=?>]
     }
   }
   ```
5. Return.

### 2.2 `POST /api/v1/auth/webauthn/enroll/finish`

Body shape (browser → server):
```json
{
  "id": "<b64url credential id>",
  "rawId": "<b64url same>",
  "type": "public-key",
  "response": {
    "clientDataJSON":    "<b64url>",
    "attestationObject": "<b64url>",
    "transports": ["usb","nfc","ble","internal"]
  },
  "nickname": "Yubikey 5C nano"
}
```

Server validation (in this exact order):
1. Resolve session & pull stash; reject `400 no_pending_enrollment` if missing
   or expired (>5 min).
2. b64url-decode `clientDataJSON`. Parse JSON. Verify:
   - `type == "webauthn.create"`
   - `challenge` (b64url) equals stash
   - `origin` ∈ `expected_origins[]` (config — see §7)
   - if `tokenBinding` present, ignore (legacy)
3. b64url-decode `attestationObject`. CBOR-decode the outer map. Take
   `authData` (byte-string). In 2b.3.C.A we **ignore** `fmt` and `attStmt`.
4. Parse `authData` (byte layout, RFC8152 + WebAuthn §6.1):
   - `[0..32)`   rpIdHash (verify: SHA-256 of `webauthn.rp_id`)
   - `[32]`      flags (require AT bit; verify UP bit; UV bit advisory)
   - `[33..37)`  signCount (uint32be)
   - `[37..53)`  AAGUID
   - `[53..55)`  credentialIdLength (uint16be)
   - `[55..55+L)` credentialId
   - rest: COSE_Key for credentialPublicKey (CBOR map)
5. Decode COSE_Key. Reject anything not in `{ -7 (ES256), -257 (RS256) }`.
   Reconstruct an OpenSSL `EVP_PKEY`:
   - ES256: build `EC_KEY` on `NID_X9_62_prime256v1` from `x`/`y`, wrap.
   - RS256: build `RSA` from modulus `n` and exponent `e`, wrap.
   Serialize the public key in **SubjectPublicKeyInfo DER** (`i2d_PUBKEY`)
   for storage — that's what we'll feed to `EVP_DigestVerifyInit` later.
6. INSERT into `webauthn_credentials`:
   ```sql
   INSERT INTO webauthn_credentials
     (org_id, user_id, credential_id, public_key, sign_count, aaguid,
      transports, nickname, created_at)
   VALUES (?,?,?,?,?,?,?,?, UTC_TIMESTAMP());
   ```
   - `credential_id`  raw bytes
   - `public_key`     SPKI DER bytes
   - `sign_count`     from authData
   - `aaguid`         hex string of 16-byte AAGUID
   - `transports`     CSV from request (`usb,nfc,ble,internal`)
   - `nickname`       sanitized 1..64 chars from request
7. `CredCache::erase("webauthn_enroll:" + token)`. Audit-log
   `action='webauthn.enroll'`. Return `{ ok: true, credential_id_b64u, nickname }`.

### 2.3 `POST /api/v1/auth/webauthn/verify/begin`

Auth: see §6 — depends on whether step-up requires existing session or
allows post-password mid-login flow.

Server:
1. Resolve user (either from session, or from a *pending-login* token —
   see §6).
2. Generate 32-byte challenge, stash under
   `webauthn_verify:<session_or_pending_token>` with 5-min TTL.
3. Pull credential rows: `SELECT credential_id, transports
    FROM webauthn_credentials WHERE org_id=? AND user_id=?`.
4. Build `PublicKeyCredentialRequestOptions`:
   ```json
   {
     "ok": true,
     "publicKey": {
       "challenge": "<b64url>",
       "rpId": "<webauthn.rp_id>",
       "timeout": 60000,
       "userVerification": "preferred",
       "allowCredentials": [
         { "type":"public-key", "id":"<b64url credId>", "transports":["usb","nfc"] }
       ]
     }
   }
   ```

### 2.4 `POST /api/v1/auth/webauthn/verify/finish`

Body:
```json
{
  "id":    "<b64url>",
  "rawId": "<b64url>",
  "type":  "public-key",
  "response": {
    "clientDataJSON":    "<b64url>",
    "authenticatorData": "<b64url>",
    "signature":         "<b64url>",
    "userHandle":        "<b64url or null>"
  }
}
```

Server validation:
1. Pull stash. Reject if missing/expired.
2. clientDataJSON: type==`"webauthn.get"`, challenge matches, origin in allowlist.
3. Lookup `(org_id, user_id, public_key, sign_count)` by `credential_id`.
4. Parse `authenticatorData` (first 37 bytes — same layout as enroll, no AT bit).
   Verify rpIdHash, UP flag.
5. Compute `signedData = authenticatorData || SHA-256(clientDataJSON)`.
6. `EVP_DigestVerifyInit(ctx, NULL, EVP_sha256(), NULL, pkey)` →
   `EVP_DigestVerify(ctx, signature, sig_len, signedData, signedData_len)`.
   For ES256 the signature is a DER SEQUENCE of two INTEGERs r,s — exactly
   what OpenSSL ECDSA_verify expects.
7. Verify `new_sign_count > stored_sign_count` *or* both are zero (some
   authenticators never increment — log a warning, do **not** reject in A).
   In B, expose a config flag `webauthn.strict_sign_count`.
8. UPDATE `webauthn_credentials SET sign_count=?, last_used_at=UTC_TIMESTAMP()
    WHERE id=?`.
9. `CredCache::erase`. Audit-log `action='webauthn.verify'`. Return `{ ok:true }`.

### 2.5 Aux endpoints (free, mirror TOTP)

- `GET /api/v1/auth/webauthn/credentials` → list `(id, nickname, aaguid,
  created_at, last_used_at, transports)` for the current user.
- `DELETE /api/v1/auth/webauthn/credential/<id>` → delete one credential
  (with `WHERE user_id = ? AND id = ?` to prevent cross-user delete).

### 2.6 `mfa_status` extension

Already counts WebAuthn credentials. No change needed.

---

## 3. Crypto

### 3.1 Algorithms in scope

WebAuthn allows many COSE algs. The conformance-targeted minimal set is:

| COSE alg | Name | OpenSSL recipe |
|----------|------|----------------|
| -7  | ES256 | `EVP_PKEY` over `EC_KEY` on `prime256v1`; `EVP_DigestVerify` with `EVP_sha256()` |
| -257 | RS256 | `EVP_PKEY` over `RSA`; `EVP_DigestVerify` with `EVP_sha256()` |

We **whitelist only those two** in 2b.3.C.A. Everything else → 400 with
`alg_unsupported`.

In 2b.3.C.B we'll add `-8 (EdDSA)` for Apple platform passkeys (some
Android passkeys also use it). EdDSA via OpenSSL ≥ 1.1.1 with `EVP_PKEY_ED25519`.

### 3.2 ES256 signature wire format

The browser sends an **ASN.1 DER SEQUENCE { INTEGER r, INTEGER s }**.
OpenSSL's `EVP_DigestVerify` expects exactly that. Do **not** reformat.
(This is the trap most hand-rolled WebAuthn impls hit — they raw-concat
r||s for JWS-style ES256, which is wrong for WebAuthn.)

### 3.3 RS256

PKCS#1 v1.5 padding, NOT PSS. `EVP_DigestVerify` with `EVP_sha256()` is correct.

### 3.4 b64url

Standard base64 minus padding, with `+/` → `-_`. Already used in JWKS code
(`src/auth/jwks.cpp` likely has it — confirm before duplicating). If not
present, add `b64url_encode/decode` in `src/util/base64.{h,cpp}`.

### 3.5 CBOR decoder (for 2b.3.C.A)

We only need to decode (not encode) and only need types 0 (uint), 1 (negint),
2 (byte string), 3 (text string), 4 (array), 5 (map). No tags, no floats,
no indefinite-length encoding (WebAuthn never uses them in attestationObject
or COSE_Key). Single-header `src/external/cbor_min.h`, ~150 LOC, with one
class `CborReader { peek_type, read_uint, read_bytes, enter_map, ... }`.
Vendor from `intel/tinycbor` reading subset, or write fresh.

### 3.6 What we vendor

1. `src/external/cbor_min.h` — the decoder above. (No corresponding `.cpp`.)
2. Nothing else. `json.hpp` already vendored.

---

## 4. DB schema — confirmation

The existing `webauthn_credentials` table (sql/migrations/001_initial.sql
line 131) is correct. Specifically:

- `credential_id VARBINARY(512)`  ✓ (raw, can be 16–256 bytes typical)
- `public_key VARBINARY(2048)`    ✓ (we store SPKI DER, ~91 bytes ES256, ~294 bytes RS256-2048)
- `sign_count INT UNSIGNED`        ✓
- `aaguid VARCHAR(64)`             ✓ (we store hex repr of 16 bytes = 32 chars + dashes)
- `transports VARCHAR(255)`        ✓ (CSV)
- `nickname VARCHAR(128)`          ✓
- `last_used_at DATETIME`          ✓
- `KEY idx_org_user (org_id, user_id)` ✓

Need to add **one** index for the verify flow — `KEY idx_credential_id
(credential_id(64))`. That's a 002 migration, single ALTER. Add it in
2b.3.C.A.

We should also clarify the lookup pattern for verify/begin: we need to
return `allowCredentials[]` for the *current authenticated user* (step-up)
or for the *user about to log in* (passwordless / 2b.3.C.B). A is step-up
only, so `WHERE user_id = ?` is enough.

---

## 5. Browser-side glue (`web/settings.php`)

### 5.1 New section beneath the TOTP section

```html
<section class="card settings-section" aria-labelledby="webauthn-title">
  <div class="card-header">
    <span id="webauthn-title">Security keys / Passkeys (WebAuthn)</span>
  </div>
  <div class="card-body">
    <p class="notice">FIDO2 hardware key, platform authenticator (Touch ID,
      Windows Hello), or roaming passkey. WebAuthn is the preferred step-up
      factor for sensitive actions (key management, admin operations).</p>
    <div id="webauthn-list">…populated from API…</div>
    <button class="btn-primary" onclick="enrollWebauthn()">Add a security key</button>
  </div>
</section>
```

### 5.2 JavaScript (sketch — under 80 LOC)

```js
function b64uToBuf(s) {
  s = s.replace(/-/g,'+').replace(/_/g,'/');
  while (s.length % 4) s += '=';
  return Uint8Array.from(atob(s), c => c.charCodeAt(0)).buffer;
}
function bufToB64u(b) {
  const a = new Uint8Array(b);
  let s = '';
  for (const c of a) s += String.fromCharCode(c);
  return btoa(s).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
}

async function enrollWebauthn() {
  const r = await api('POST', '/api/v1/auth/webauthn/enroll/begin');
  if (!r.ok) { /* show error */ return; }
  const opts = r.json.publicKey;
  opts.challenge = b64uToBuf(opts.challenge);
  opts.user.id   = b64uToBuf(opts.user.id);
  (opts.excludeCredentials || []).forEach(c => c.id = b64uToBuf(c.id));

  const cred = await navigator.credentials.create({ publicKey: opts });
  const nickname = prompt('Name for this key?', 'Security key');
  const r2 = await api('POST', '/api/v1/auth/webauthn/enroll/finish', {
    id:    cred.id,
    rawId: bufToB64u(cred.rawId),
    type:  cred.type,
    response: {
      clientDataJSON:    bufToB64u(cred.response.clientDataJSON),
      attestationObject: bufToB64u(cred.response.attestationObject),
      transports: cred.response.getTransports ? cred.response.getTransports() : []
    },
    nickname
  });
  if (r2.ok) refreshStatus();
}

async function verifyWebauthn() {
  const r = await api('POST', '/api/v1/auth/webauthn/verify/begin');
  if (!r.ok) return false;
  const opts = r.json.publicKey;
  opts.challenge = b64uToBuf(opts.challenge);
  (opts.allowCredentials || []).forEach(c => c.id = b64uToBuf(c.id));
  const a = await navigator.credentials.get({ publicKey: opts });
  const r2 = await api('POST', '/api/v1/auth/webauthn/verify/finish', {
    id:    a.id,
    rawId: bufToB64u(a.rawId),
    type:  a.type,
    response: {
      clientDataJSON:    bufToB64u(a.response.clientDataJSON),
      authenticatorData: bufToB64u(a.response.authenticatorData),
      signature:         bufToB64u(a.response.signature),
      userHandle:        a.response.userHandle ? bufToB64u(a.response.userHandle) : null
    }
  });
  return r2.ok;
}
```

The key thing: the page `web/settings.php` runs over the same TLS origin
the daemon listens on (9595/9596). RP-ID is the bare hostname — the
browser will reject WebAuthn in any `http://` context except `localhost`.
So WebAuthn enrolment works in dev only when reaching `https://localhost:9595/`,
not `http://`.

### 5.3 Step-up usage outside settings.php

A separate JS module `web/static/js/mc1-stepup.js` exposes
`mc1StepUp({ purpose })`. Callers (PGP key export, admin actions) call
it; it tries WebAuthn first, falls back to TOTP if no credentials, falls
back to Email OTP if neither. UI is a tiny modal.

---

## 6. Step-up vs primary auth — recommendation

**Recommendation: step-up only in 2b.3.C.A. Primary/passwordless deferred to 2b.3.C.B.**

Rationale:
- D14 says "first-class" not "primary." First-class = preferred when present,
  required for sensitive actions (PGP key export, admin endpoints, user
  management). Primary auth flow is still password+LDAPS/local.
- Passwordless WebAuthn requires **resident keys / discoverable credentials**
  + `userHandle` round-tripping. That changes the verify flow (you can't
  pre-fetch `allowCredentials` because you don't know the user yet — you
  resolve them from the returned `userHandle`). That is materially more
  surface area, and it interacts with the `principals`/`principal_identities`
  table because a single credential might map to multiple linked identities.
  Don't try to do that in A.
- Step-up uses the same crypto and the same DB table. Adding passwordless
  later is purely an additional code path: a new `POST /api/v1/auth/webauthn/login/begin`
  endpoint that omits `allowCredentials`, plus user-handle resolution
  in `login/finish`.

**Step-up triggers in 2b.3.C.A:**
- PGP key export (`/api/v1/pgp/key/<id>/export` with secret material)
- Admin endpoints (`/api/v1/admin/users/*`, `/api/v1/admin/orgs/*`)
- Disenroll a credential (`DELETE /api/v1/auth/webauthn/credential/<id>`)
- Disenroll TOTP (re-policy `DELETE /api/v1/auth/totp` to require step-up)
- Password change

Implementation hook: an `ensure_step_up(req, allowed_factors)` helper in
`src/auth/session.{h,cpp}`. It checks for a `step_up_passed_at` column
on `sessions` (new in migration 002). If `NULL` or older than 5 minutes,
return 401 `step_up_required` with the JSON `{ allowed: ["webauthn","totp","email_otp"] }`.

---

## 7. RP-ID and origin handling

### 7.1 Recommendation: **platform-wide config, with per-org override slot reserved.**

Why platform-wide:
- The two deploys have **distinct hostnames**: `webmail.bthlcorp.local` (homelab)
  vs `webmail.mcaster1.com` (cloud). Each daemon runs once per host.
- Per-org WebAuthn would require subdomain-per-org (e.g.
  `acme.webmail.mcaster1.com`) which we don't do — orgs are distinguished
  by the email-domain in the login form, not by URL.
- The RP-ID **must** match the registrable-domain of the origin. For homelab
  that's `bthlcorp.local`, for cloud `mcaster1.com`. One per daemon
  instance. No per-org variance.

### 7.2 Config keys — add to `Mcaster1Webmail.yaml.example`

```yaml
webauthn:
  rp_id: webmail.bthlcorp.local        # cloud: webmail.mcaster1.com
  rp_name: Mcaster1Webmail
  expected_origins:
    - https://webmail.bthlcorp.local:9595
    - https://localhost:9595            # dev only — gated on deployment != prod
  challenge_ttl_seconds: 300
  strict_sign_count: false              # flip to true in 2b.3.C.B
```

Add corresponding accessors to `src/util/config.{h,cpp}`:
- `const std::string& webauthn_rp_id() const`
- `const std::string& webauthn_rp_name() const`
- `const std::vector<std::string>& webauthn_origins() const`
- `int webauthn_challenge_ttl() const`
- `bool webauthn_strict_sign_count() const`

### 7.3 Per-org override (deferred)

Reserve table `org_webauthn_overrides` (org_id PK, rp_id, rp_name) for the
hypothetical case a tenant wants their own domain branding. Don't ship it.

### 7.4 The localhost dev case

Browsers permit `http://localhost` for WebAuthn but only with `rp_id=localhost`.
For dev work `Mcaster1Webmail.dev.yaml` should set `rp_id: localhost` and
`expected_origins: [http://localhost:9595, https://localhost:9595]`. Don't
mix dev and prod origins in the same config.

---

## 8. Decisions for Dave

Before any C++ is written, Dave needs to sign off on these. Each
decision is binary unless noted.

1. **D-WA-1 — Library for 2b.3.C.A.** Vendor CBOR + OpenSSL, no libfido2.
   *(Recommend YES — matches no-vendor-SDK rule.)*

2. **D-WA-2 — Library for 2b.3.C.B.** Add libfido2 via pkg-config.
   *(Recommend YES — full attestation, ~2 MB on disk, distro package.)*

3. **D-WA-3 — Step-up only in A, no passwordless.**
   *(Recommend YES — passwordless is 2b.3.C.B work.)*

4. **D-WA-4 — Algorithm whitelist.** ES256 + RS256 only in A; add EdDSA in B.
   *(Recommend YES.)*

5. **D-WA-5 — Attestation level.** `attestation: "none"` only in A.
   *(Recommend YES — A intentionally has zero attestation guarantees.)*

6. **D-WA-6 — RP-ID scope.** Platform-wide (one per daemon host), not per-org.
   *(Recommend YES.)*

7. **D-WA-7 — Sign-count strictness.** Warn-only in A, enforce in B (config flag).
   *(Recommend YES.)*

8. **D-WA-8 — Step-up-required actions list.** PGP key export, admin
   endpoints, password change, MFA disenroll, WebAuthn disenroll. Anything
   else? E.g. *should reading high-threat-score messages require step-up?*
   *(Need Dave's call on the action list.)*

9. **D-WA-9 — Step-up grace window.** 5 minutes of "trusted" window
   after a successful step-up before re-prompting.
   *(Recommend 5 min.)*

10. **D-WA-10 — Audit log shape.** Log on every enroll, verify success,
    verify failure, disenroll. Hash-chained per existing audit_log rules
    (`feedback_audit_chain.md`). Include `aaguid` and `nickname` in
    `detail_json`. Do **not** log `credential_id` raw — log
    `sha256(credential_id)[:16]` for correlation.
    *(Recommend YES.)*

---

## 9. Phase split

### 9.1 Phase 2b.3.C.A — Skeleton (target: 1 week)

Scope:
- Add `src/auth/webauthn.{h,cpp}` (~400 LOC) with:
  - `webauthn_make_creation_options(...)` — build the JSON
  - `webauthn_verify_attestation(...)` — parse clientDataJSON +
    attestationObject, return COSE pubkey + credentialId + signCount
    + AAGUID. **Ignores attStmt** (fmt="none" only).
  - `webauthn_make_request_options(...)` — build the JSON
  - `webauthn_verify_assertion(...)` — verify ES256/RS256 signature
    over `authData || SHA256(clientDataJSON)`.
  - `cose_to_pkey(...)` — COSE_Key → `EVP_PKEY` (ES256/RS256 only).
  - `pkey_to_spki_der(...)` and `spki_der_to_pkey(...)` — round-trip
    for storage.
- Add `src/external/cbor_min.h` (~150 LOC, decoder only).
- Add `src/util/base64url.{h,cpp}` if not present.
- Add `src/api/webauthn_handlers.{h,cpp}` mirroring `mfa_handlers`:
  `handle_enroll_begin`, `handle_enroll_finish`, `handle_verify_begin`,
  `handle_verify_finish`, `handle_credentials_list`, `handle_credential_delete`.
- Wire into `src/http/server.{h,cpp}` — add `webauthn_` member, dispatch
  6 routes.
- Add `Config` accessors per §7.2.
- Add `step_up_passed_at` column to `sessions` (migration 002).
- Add `idx_credential_id` to `webauthn_credentials` (migration 002).
- Add `ensure_step_up()` helper in `src/auth/session.cpp`.
- Wire step-up guards on PGP key export and admin endpoints.
- `web/settings.php` — WebAuthn section, enroll/list/delete UI.
- `web/static/js/mc1-stepup.js` — step-up modal.
- Tests (Catch2, in `test/unit/`):
  - `test_webauthn_clientdata.cpp` — known-good clientDataJSON parse.
  - `test_webauthn_authdata.cpp` — known-good authData byte-layout decode.
  - `test_webauthn_cose.cpp` — known-good ES256 + RS256 COSE_Key → SPKI.
  - `test_webauthn_assert.cpp` — known-good signature verify (golden vector).
  - Use the WebAuthn test vectors from W3C webauthn-3 spec or
    `MicrosoftEdge/WebAuthnSamples`.
- Audit log entries per D-WA-10.

What 2b.3.C.A explicitly does **not** include:
- libfido2.
- Attestation verification (fmt other than "none" is rejected).
- Passwordless / discoverable credentials.
- EdDSA.
- Strict sign-count enforcement.
- Per-org RP-ID overrides.
- Cross-device authentication / hybrid transport.

### 9.2 Phase 2b.3.C.B — Production hardening (revised 2026-04-25)

**Scope was reduced** when Dave locked the auth model: WebAuthn stays
step-up-only, never replaces password. Passkey / passwordless /
discoverable-credential work is OUT OF SCOPE permanently.

Scope (revised):
- Add libfido2 to Makefile via pkg-config.
- Replace the hand-rolled CBOR/COSE/verify with `fido_cred_*` and
  `fido_assert_*`. Keep our endpoint + DB layer unchanged.
- Enable attestation verification: `packed`, `tpm`, `apple`, `android-key`,
  `fido-u2f`. Configurable via `webauthn.required_attestation_level`
  (`none|indirect|direct|enterprise` — match WebAuthn-3 vocabulary).
- AAGUID metadata: optional FIDO Alliance MDS3 ingestion at startup
  (cached locally, refreshed daily). Surfaces vendor + model in
  `webauthn_credentials.nickname` default.
- Add EdDSA (-8).
- Strict sign-count enforcement (config flag flips to true).
- Cross-device hybrid transport (CTAP 2.2 — phone-as-roaming): no
  daemon work needed beyond `transports: ["hybrid"]` in
  `allowCredentials`; libfido2 handles it.
- Recovery: see R5 in PHASE_2 plan — recovery is gated by Email OTP
  step-up (since by definition the user has lost their WebAuthn key).

OUT OF SCOPE (do not implement):
- `POST /api/v1/auth/webauthn/login/begin` / `login/finish` (passwordless).
- "Sign in with a passkey" button on the login page.
- `residentKey: "preferred"|"required"` enrol flows.
- userHandle resolution paths.

---

## 10. Risks and mitigations

| Risk | Mitigation |
|------|-----------|
| Browser changes COSE_Key shape we miss | Alg whitelist + reject unknown; add a metric `webauthn.unknown_alg.total` |
| TLS terminated on the daemon means cert rotation breaks RP-ID? | RP-ID is the *hostname*, not the cert. Cert rotation is irrelevant. Document this. |
| User clears authenticator / loses key | Recovery flow R5 (Email OTP) — already in PHASE_2 plan |
| Sign-count rollover | uint32 — at 1 op/sec it takes 136 years. Not a real concern. |
| Phishing-resistance vs. our localhost dev origin | Disallow `localhost` in prod config validation: at startup, if `deployment=prod` and any `expected_origins` entry contains `localhost`, refuse to start |
| Cross-org credential confusion | All queries WHERE org_id=? AND user_id=? — same as every other table |
| AAGUID privacy concern | We only log AAGUID hex, not raw |

---

## 11. Files to add / modify

**New (under `src/`):**
- `src/auth/webauthn.h` — public API
- `src/auth/webauthn.cpp` — implementation
- `src/util/base64url.h` / `.cpp` — if not already present in `src/util`
- `src/external/cbor_min.h` — vendored CBOR decoder
- `src/api/webauthn_handlers.h` / `.cpp` — HTTP handlers

**Modified:**
- `src/http/server.h` — add `std::unique_ptr<WebAuthnHandlers> webauthn_;`
- `src/http/server.cpp` — instantiate, dispatch 6 routes
- `src/util/config.h` / `.cpp` — add `webauthn.*` keys
- `src/auth/session.h` / `.cpp` — add `ensure_step_up()` + `step_up_passed_at`
- `src/api/mfa_handlers.cpp` — use `ensure_step_up()` for `handle_totp_delete`
- `src/api/pgp_handlers.cpp` — use `ensure_step_up()` for key export
- `etc/Mcaster1Webmail.yaml.example` — `webauthn:` block
- `web/settings.php` — WebAuthn section + JS
- `web/static/js/mc1-stepup.js` — new
- `sql/migrations/002_webauthn_indexes_and_stepup.sql` — new migration

**Makefile:** no change in 2b.3.C.A. In 2b.3.C.B, add `libfido2` to the
pkg-config block alongside openssl/mariadb/argon2/ldap.

---

## 12. Test plan summary

C++ unit (Catch2):
- COSE_Key round-trip: ES256, RS256.
- clientDataJSON parse + origin/challenge/type checks.
- authData byte-layout parse (with and without AT bit).
- CBOR decoder: array, map, byte-string, text-string, uint, negint.
- Full end-to-end with a stored Yubico golden vector (FIDO Alliance
  ships test vectors).

PHP (Codeception):
- Settings page renders the WebAuthn section.
- Enrollment + verify flow against a virtual authenticator
  (Codeception webdriver supports `webauthn` virtual auth).

Integration (pytest):
- Daemon up + browser-via-Playwright + a virtual authenticator.

Manual:
- Yubikey 5C nano on macOS Safari + Chrome.
- Touch ID on macOS Safari (platform authenticator path).
- Windows Hello on Edge.
- Android phone-as-passkey via QR (only in 2b.3.C.B).

---

## 13. Open questions for follow-up

- Should StackSmith's `webmail-users.php` admin page show enrolled WebAuthn
  credentials per user, with admin-disenroll? Probably yes — track as
  Phase 2b.4 (StackSmith integration phase).
- Telemetry: do we feed WebAuthn enroll/verify counts into Samurai's
  authentication-anomaly model? Yes — emit Prometheus metrics
  `mc1webmail_webauthn_enroll_total{org_id,outcome}` and
  `mc1webmail_webauthn_verify_total{org_id,outcome}`. Alert on high
  failure rate.
- Does the Qt6 desktop client (Phase 2i) support WebAuthn? Qt has
  no native WebAuthn API; the client would either embed a webview
  for the auth ceremony, or use libfido2 directly. Defer.

---

End of plan.
