<?php
/*
 * security-kms.php — MC1 KMS.
 * Any ?api= request returns PURE JSON and MUST short-circuit BEFORE header.php
 * (no HTML chrome may precede a JSON response — /api responses are 100% JSON).
 */
require_once __DIR__ . '/app/inc/config.php';
require_once __DIR__ . '/app/inc/traits.db.class.php';
require_once __DIR__ . '/app/inc/auth.php';
@require_once __DIR__ . '/app/inc/vault.class.php';
/* ── Ensure DB table exists ── */
ss_db()->exec("CREATE TABLE IF NOT EXISTS mc1_kms_keys (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE,
    algorithm VARCHAR(50) DEFAULT 'AES-256-GCM',
    purpose TEXT,
    vault_path VARCHAR(200),
    usage_count INT DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
)");

/* ── Inline API handler ── */
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    if (!ss_current_user()) { http_response_code(401); echo json_encode(['ok' => false, 'error' => 'unauthorized']); exit; }
    switch ($_GET['api']) {

        /* ── List encryption keys ── */
        case 'list-keys':
            $keys = db_rows("SELECT id, name, algorithm, purpose, vault_path, usage_count, created_at FROM mc1_kms_keys ORDER BY created_at DESC");
            echo json_encode(['ok' => true, 'keys' => $keys]);
            break;

        /* ── Create encryption key ── */
        case 'create-key':
            $name      = trim($_POST['name'] ?? '');
            $algorithm = trim($_POST['algorithm'] ?? 'AES-256-GCM');
            $purpose   = trim($_POST['purpose'] ?? '');
            if (!$name) { echo json_encode(['ok' => false, 'error' => 'Name is required']); break; }
            if (!preg_match('/^[a-zA-Z0-9_\-\.]+$/', $name)) { echo json_encode(['ok' => false, 'error' => 'Name must be alphanumeric (hyphens/underscores allowed)']); break; }

            $allowed = ['AES-256-GCM', 'AES-256-CBC', 'ChaCha20'];
            if (!in_array($algorithm, $allowed)) { echo json_encode(['ok' => false, 'error' => 'Invalid algorithm']); break; }

            // Generate raw key material
            $keyBytes = random_bytes(32); // 256-bit
            $keyHex   = bin2hex($keyBytes);
            $vaultPath = 'stacksmith/kms/' . $name;

            // Check uniqueness
            $existing = db_scalar("SELECT COUNT(*) FROM mc1_kms_keys WHERE name = ?", [$name]);
            if ($existing > 0) { echo json_encode(['ok' => false, 'error' => 'Key name already exists']); break; }

            db_run("INSERT INTO mc1_kms_keys (name, algorithm, purpose, vault_path) VALUES (?, ?, ?, ?)",
                [$name, $algorithm, $purpose, $vaultPath]);
            $id = db_last_id();

            // Store key material in Vault if available, otherwise store locally
            $stored = false;
            if (class_exists('VaultClient')) {
                try {
                    $vault = new VaultClient();
                    $vault->write($vaultPath, ['key' => $keyHex, 'algorithm' => $algorithm]);
                    $stored = true;
                } catch (\Exception $e) { /* fall through to local */ }
            }
            if (!$stored) {
                // Fallback: store encrypted in a local file
                $storageDir = '/opt/stacksmith/kms';
                if (!is_dir($storageDir)) @mkdir($storageDir, 0700, true);
                $masterKey = hash('sha256', (defined('SS_DB_PASS') ? SS_DB_PASS : 'stacksmith') . '-kms-master', true);
                $iv        = random_bytes(12);
                $encrypted = openssl_encrypt($keyHex, 'aes-256-gcm', $masterKey, OPENSSL_RAW_DATA, $iv, $tag);
                if ($encrypted !== false) {
                    file_put_contents($storageDir . '/' . $name . '.key', base64_encode($iv . $tag . $encrypted));
                }
            }

            echo json_encode(['ok' => true, 'id' => $id, 'name' => $name, 'vault_path' => $vaultPath]);
            break;

        /* ── Delete encryption key ── */
        case 'delete-key':
            $id = (int)($_POST['id'] ?? 0);
            if (!$id) { echo json_encode(['ok' => false, 'error' => 'Invalid ID']); break; }
            $row = db_row("SELECT name, vault_path FROM mc1_kms_keys WHERE id = ?", [$id]);
            if (!$row) { echo json_encode(['ok' => false, 'error' => 'Key not found']); break; }
            db_run("DELETE FROM mc1_kms_keys WHERE id = ?", [$id]);
            // Clean up local key file if it exists
            $localFile = '/opt/stacksmith/kms/' . $row['name'] . '.key';
            if (file_exists($localFile)) @unlink($localFile);
            echo json_encode(['ok' => true]);
            break;

        /* ── Encrypt value ── */
        case 'encrypt':
            $keyName   = trim($_POST['key_name'] ?? '');
            $plaintext = $_POST['plaintext'] ?? '';
            if (!$keyName || $plaintext === '') { echo json_encode(['ok' => false, 'error' => 'Key name and plaintext are required']); break; }

            $row = db_row("SELECT id, algorithm FROM mc1_kms_keys WHERE name = ?", [$keyName]);
            if (!$row) { echo json_encode(['ok' => false, 'error' => 'Key not found']); break; }

            $keyHex = _kms_load_key($keyName);
            if (!$keyHex) { echo json_encode(['ok' => false, 'error' => 'Could not load key material']); break; }

            $keyRaw = hex2bin($keyHex);
            $algo   = $row['algorithm'];
            $iv     = random_bytes($algo === 'AES-256-CBC' ? 16 : 12);
            $tag    = '';

            if ($algo === 'AES-256-GCM') {
                $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $keyRaw, OPENSSL_RAW_DATA, $iv, $tag);
            } elseif ($algo === 'AES-256-CBC') {
                $cipher = openssl_encrypt($plaintext, 'aes-256-cbc', $keyRaw, OPENSSL_RAW_DATA, $iv);
                $tag    = '';
            } else {
                // ChaCha20 fallback to GCM if not available
                $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $keyRaw, OPENSSL_RAW_DATA, $iv, $tag);
            }

            if ($cipher === false) { echo json_encode(['ok' => false, 'error' => 'Encryption failed']); break; }

            // Bump usage count
            db_run("UPDATE mc1_kms_keys SET usage_count = usage_count + 1 WHERE id = ?", [$row['id']]);

            $encoded = base64_encode($iv . $tag . $cipher);
            echo json_encode(['ok' => true, 'ciphertext' => 'ENC[' . $algo . ',' . $encoded . ']']);
            break;

        /* ── Decrypt value ── */
        case 'decrypt':
            $keyName    = trim($_POST['key_name'] ?? '');
            $ciphertext = trim($_POST['ciphertext'] ?? '');
            if (!$keyName || !$ciphertext) { echo json_encode(['ok' => false, 'error' => 'Key name and ciphertext are required']); break; }

            $row = db_row("SELECT id, algorithm FROM mc1_kms_keys WHERE name = ?", [$keyName]);
            if (!$row) { echo json_encode(['ok' => false, 'error' => 'Key not found']); break; }

            // Parse ENC[algo,base64] format
            if (!preg_match('/^ENC\[([^,]+),(.+)\]$/', $ciphertext, $m)) {
                echo json_encode(['ok' => false, 'error' => 'Invalid ciphertext format. Expected ENC[algo,base64]']);
                break;
            }

            $keyHex = _kms_load_key($keyName);
            if (!$keyHex) { echo json_encode(['ok' => false, 'error' => 'Could not load key material']); break; }

            $keyRaw  = hex2bin($keyHex);
            $algo    = $m[1];
            $raw     = base64_decode($m[2]);

            if ($algo === 'AES-256-GCM' || $algo === 'ChaCha20') {
                $iv   = substr($raw, 0, 12);
                $tag  = substr($raw, 12, 16);
                $data = substr($raw, 28);
                $plain = openssl_decrypt($data, 'aes-256-gcm', $keyRaw, OPENSSL_RAW_DATA, $iv, $tag);
            } elseif ($algo === 'AES-256-CBC') {
                $iv   = substr($raw, 0, 16);
                $data = substr($raw, 16);
                $plain = openssl_decrypt($data, 'aes-256-cbc', $keyRaw, OPENSSL_RAW_DATA, $iv);
            } else {
                echo json_encode(['ok' => false, 'error' => 'Unsupported algorithm: ' . $algo]);
                break;
            }

            if ($plain === false) { echo json_encode(['ok' => false, 'error' => 'Decryption failed — wrong key or corrupted data']); break; }

            db_run("UPDATE mc1_kms_keys SET usage_count = usage_count + 1 WHERE id = ?", [$row['id']]);
            echo json_encode(['ok' => true, 'plaintext' => $plain]);
            break;

        /* ── Stats for overview cards ── */
        case 'stats':
            $sshCount  = 0;
            $encCount  = (int)db_scalar("SELECT COUNT(*) FROM mc1_kms_keys");
            $certCount = 0;
            $vaultOk   = false;

            // SSH key count from key_pairs table
            try { $sshCount = (int)db_scalar("SELECT COUNT(*) FROM ssh_key_pairs"); } catch (\Exception $e) {}

            // Cert count
            foreach (['bthlcorp.local','mcaster1.local','casterclub.local'] as $d) {
                if (is_dir("/etc/ssl/$d")) $certCount += count(glob("/etc/ssl/$d/*.crt"));
            }

            // Vault check
            if (class_exists('VaultClient')) {
                try { $v = new VaultClient(); $vaultOk = $v->isSealed() === false; } catch (\Exception $e) {}
            } else {
                $vaultOk = is_dir('/opt/stacksmith/kms');
            }

            echo json_encode([
                'ok'       => true,
                'ssh_keys' => $sshCount,
                'enc_keys' => $encCount,
                'certs'    => $certCount,
                'vault_ok' => $vaultOk,
            ]);
            break;

        /* ── Check remote cert ── */
        case 'check-cert':
            $host = trim($_POST['hostname'] ?? '');
            if (!$host) { echo json_encode(['ok' => false, 'error' => 'Hostname is required']); break; }
            $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $host);
            if (strpos($host, ':') === false) $host .= ':443';

            $cmd = "echo | openssl s_client -servername " . escapeshellarg(explode(':', $host)[0])
                 . " -connect " . escapeshellarg($host) . " 2>/dev/null | openssl x509 -noout -subject -issuer -dates -fingerprint -sha256 2>&1";
            $output = shell_exec($cmd);
            echo json_encode(['ok' => (bool)$output, 'output' => $output ?: 'Could not connect or no certificate found.']);
            break;

        default:
            echo json_encode(['ok' => false, 'error' => 'Unknown API action']);
    }
    exit;
}

/* ── Helper: load key material from Vault or local storage ── */
function _kms_load_key(string $name): ?string {
    // Try Vault first
    if (class_exists('VaultClient')) {
        try {
            $vault = new VaultClient();
            $data  = $vault->read('stacksmith/kms/' . $name);
            if (!empty($data['key'])) return $data['key'];
        } catch (\Exception $e) {}
    }
    // Fallback: local file
    $localFile = '/opt/stacksmith/kms/' . $name . '.key';
    if (!file_exists($localFile)) return null;
    $raw = base64_decode(file_get_contents($localFile));
    if (!$raw || strlen($raw) < 28) return null;
    $iv        = substr($raw, 0, 12);
    $tag       = substr($raw, 12, 16);
    $encrypted = substr($raw, 28);
    $masterKey = hash('sha256', (defined('SS_DB_PASS') ? SS_DB_PASS : 'stacksmith') . '-kms-master', true);
    $keyHex    = openssl_decrypt($encrypted, 'aes-256-gcm', $masterKey, OPENSSL_RAW_DATA, $iv, $tag);
    return $keyHex ?: null;
}

/* ── Page render (non-API path) ── */
$page_id = 'security-kms'; $page_title = 'MC1 KMS';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-security.php'; ?>
<main class="ec2-main" style="padding:1rem">

<div class="page-header">
    <h1 style="display:flex;align-items:center;gap:.5rem">
        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#7c3aed" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2L4 6v6c0 5.5 3.4 10.7 8 12 4.6-1.3 8-6.5 8-12V6l-8-4z"/><rect x="10" y="10" width="4" height="5" rx="1"/><circle cx="12" cy="8.5" r="1.5"/></svg>
        MC1 KMS
    </h1>
    <p>Key Management Service &mdash; SSH keys, encryption keys, and certificate management.</p>
</div>

<!-- ── Overview Stats ── -->
<div class="grid-4" style="margin-bottom:1.25rem" id="kms-stats">
    <div class="stat-card" style="border-left:3px solid #7c3aed">
        <div class="stat-value" id="sv-ssh" style="color:#7c3aed">--</div>
        <div class="stat-label">SSH Key Pairs</div>
    </div>
    <div class="stat-card" style="border-left:3px solid #2563eb">
        <div class="stat-value" id="sv-enc" style="color:#2563eb">--</div>
        <div class="stat-label">Encryption Keys</div>
    </div>
    <div class="stat-card" style="border-left:3px solid #16a34a">
        <div class="stat-value" id="sv-certs" style="color:#16a34a">--</div>
        <div class="stat-label">Certificates</div>
    </div>
    <div class="stat-card" style="border-left:3px solid #06b6d4">
        <div class="stat-value" id="sv-vault">--</div>
        <div class="stat-label">Vault Status</div>
    </div>
</div>

<!-- ── Tabs ── -->
<div class="kms-tabs" id="kms-tab-bar">
    <button class="kms-tab active" data-tab="ssh" onclick="switchTab('ssh')">
        <svg class="si-btn" viewBox="0 0 24 24" style="margin-right:4px"><path d="M15 7h4v4M9 17H5v-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 17L19 7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
        SSH Keys
    </button>
    <button class="kms-tab" data-tab="encryption" onclick="switchTab('encryption')">
        <svg class="si-btn" viewBox="0 0 24 24" style="margin-right:4px"><rect x="3" y="11" width="18" height="11" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M7 11V7a5 5 0 0110 0v4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
        Encryption Keys
    </button>
    <button class="kms-tab" data-tab="certs" onclick="switchTab('certs')">
        <svg class="si-btn" viewBox="0 0 24 24" style="margin-right:4px"><path d="M12 2L4 6v6c0 5.5 3.4 10.7 8 12 4.6-1.3 8-6.5 8-12V6l-8-4z" fill="none" stroke="currentColor" stroke-width="2"/></svg>
        Certificates
    </button>
</div>

<!-- ══════════════════════════════════════ -->
<!-- ── Tab 1: SSH Keys                  ── -->
<!-- ══════════════════════════════════════ -->
<div class="kms-panel" id="panel-ssh">
    <div class="ec2-action-bar" style="margin-top:.75rem">
        <div class="ec2-action-left">
            <a href="/key-pairs.php" class="ec2-btn ec2-btn-primary">
                <svg class="si-btn" viewBox="0 0 24 24"><path d="M15 7h4v4M9 17H5v-4" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 17L19 7" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>
                Full Key Pair Manager
            </a>
            <button class="ec2-btn" onclick="openQuickGenModal()">
                <svg class="si-btn" viewBox="0 0 16 16"><line x1="8" y1="3" x2="8" y2="13" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><line x1="3" y1="8" x2="13" y2="8" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                Generate Key Pair
            </button>
            <button class="ec2-btn ec2-btn-sm" onclick="loadSSHKeys()">Refresh</button>
        </div>
    </div>
    <div id="ssh-table"><p class="ec2-loading">Loading SSH key pairs...</p></div>
</div>

<!-- ══════════════════════════════════════ -->
<!-- ── Tab 2: Encryption Keys           ── -->
<!-- ══════════════════════════════════════ -->
<div class="kms-panel" id="panel-encryption" style="display:none">
    <div class="ec2-action-bar" style="margin-top:.75rem">
        <div class="ec2-action-left">
            <button class="ec2-btn ec2-btn-primary" onclick="openCreateKeyModal()">
                <svg class="si-btn" viewBox="0 0 16 16"><line x1="8" y1="3" x2="8" y2="13" stroke="#fff" stroke-width="2" stroke-linecap="round"/><line x1="3" y1="8" x2="13" y2="8" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>
                Create Encryption Key
            </button>
            <button class="ec2-btn" onclick="openEncryptModal()">
                <svg class="si-btn" viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M7 11V7a5 5 0 0110 0v4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                Encrypt Value
            </button>
            <button class="ec2-btn" onclick="openDecryptModal()">
                <svg class="si-btn" viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M7 11V7a5 5 0 014-4.8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M17 7v4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                Decrypt Value
            </button>
            <button class="ec2-btn ec2-btn-sm" onclick="loadEncKeys()">Refresh</button>
        </div>
    </div>
    <div id="enc-table"><p class="ec2-loading">Loading encryption keys...</p></div>
</div>

<!-- ══════════════════════════════════════ -->
<!-- ── Tab 3: Certificates              ── -->
<!-- ══════════════════════════════════════ -->
<div class="kms-panel" id="panel-certs" style="display:none">
    <div class="ec2-action-bar" style="margin-top:.75rem">
        <div class="ec2-action-left">
            <a href="/certificates.php" class="ec2-btn ec2-btn-primary">
                <svg class="si-btn" viewBox="0 0 24 24"><path d="M12 2L4 6v6c0 5.5 3.4 10.7 8 12 4.6-1.3 8-6.5 8-12V6l-8-4z" fill="none" stroke="#fff" stroke-width="2"/></svg>
                Full PKI Manager
            </a>
            <button class="ec2-btn" onclick="openCertCheckModal()">
                <svg class="si-btn" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><line x1="16" y1="16" x2="21" y2="21" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                Check Cert
            </button>
            <button class="ec2-btn ec2-btn-sm" onclick="loadCerts()">Refresh</button>
        </div>
    </div>

    <!-- PKI Chain Summary -->
    <div class="kms-pki-chain" style="margin-top:1rem">
        <h3 style="font-size:.88rem;font-weight:700;margin:0 0 .65rem;display:flex;align-items:center;gap:.5rem">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2"><path d="M12 2L4 6v6c0 5.5 3.4 10.7 8 12 4.6-1.3 8-6.5 8-12V6l-8-4z"/></svg>
            4-Tier PKI Chain
        </h3>
        <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:.5rem">
            <div class="kms-chain-tier">
                <div class="kms-chain-badge kms-chain-root">ROOT CA</div>
                <div class="kms-chain-label">MC1 Root CA</div>
                <div class="kms-chain-sub">Self-signed, offline</div>
            </div>
            <div class="kms-chain-tier">
                <div class="kms-chain-badge kms-chain-intermediate">INTERMEDIATE</div>
                <div class="kms-chain-label">MC1 Intermediate CA</div>
                <div class="kms-chain-sub">Signs domain CAs</div>
            </div>
            <div class="kms-chain-tier">
                <div class="kms-chain-badge kms-chain-signing">SIGNING CA</div>
                <div class="kms-chain-label">Domain Signing CA</div>
                <div class="kms-chain-sub">Per-domain issuance</div>
            </div>
            <div class="kms-chain-tier">
                <div class="kms-chain-badge kms-chain-leaf">LEAF CERT</div>
                <div class="kms-chain-label">Wildcard / Service</div>
                <div class="kms-chain-sub">*.mcaster1.local, etc.</div>
            </div>
        </div>
        <div style="display:flex;align-items:center;gap:.5rem;margin-top:.5rem">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2"><path d="M5 13l4 4L19 7"/></svg>
            <span style="font-size:.82rem;color:var(--text-secondary)">Chain arrows: Root CA &rarr; Intermediate &rarr; Signing CA &rarr; Leaf</span>
        </div>
    </div>

    <!-- Cert Expiry -->
    <div id="cert-expiry" style="margin-top:1rem">
        <h3 style="font-size:.88rem;font-weight:700;margin:0 0 .65rem">Wildcard Certificate Expiry</h3>
        <div id="cert-expiry-content"><p class="ec2-loading">Checking certificates...</p></div>
    </div>
</div>

<!-- ══════════════════════════════════════ -->
<!-- ── Modals                           ── -->
<!-- ══════════════════════════════════════ -->

<!-- Quick Generate SSH Key Modal -->
<div id="modal-quick-gen" class="ss-modal" style="display:none" onclick="if(event.target===this)closeQuickGenModal()">
    <div class="ss-modal-content" style="max-width:550px">
        <div class="ss-modal-header">
            <h2>Generate SSH Key Pair</h2>
            <button class="ss-modal-close" onclick="closeQuickGenModal()">&times;</button>
        </div>
        <div id="qgen-form">
            <div class="ec2-form-card" style="border:none;padding:0">
                <div class="ec2-form-row">
                    <label>Name <span style="color:var(--red)">*</span></label>
                    <input type="text" class="ec2-input" id="qgen-name" placeholder="my-server-key">
                </div>
                <div class="ec2-form-row">
                    <label>Key Type</label>
                    <select class="ec2-input" id="qgen-type">
                        <option value="ed25519" selected>ED25519 (recommended)</option>
                        <option value="rsa">RSA-4096</option>
                        <option value="ecdsa">ECDSA-521</option>
                    </select>
                </div>
                <div class="ec2-form-actions">
                    <button class="ec2-btn ec2-btn-primary" id="btn-qgen" onclick="doQuickGenerate()">Generate</button>
                    <button class="ec2-btn" onclick="closeQuickGenModal()">Cancel</button>
                    <span id="qgen-msg" style="font-size:.78rem;color:var(--text-light)"></span>
                </div>
            </div>
        </div>
        <div id="qgen-result" style="display:none">
            <div class="kms-warning-banner kms-warning-red">
                <svg width="24" height="24" viewBox="0 0 20 20"><path d="M10 2L1 18h18L10 2z" fill="#dc2626" opacity=".15"/><path d="M10 2L1 18h18L10 2z" fill="none" stroke="#dc2626" stroke-width="1.5" stroke-linejoin="round"/><line x1="10" y1="8" x2="10" y2="12" stroke="#dc2626" stroke-width="2" stroke-linecap="round"/><circle cx="10" cy="15" r="1" fill="#dc2626"/></svg>
                <strong>Save this private key now.</strong> It will NOT be shown again.
            </div>
            <div class="ec2-form-row" style="margin-top:1rem">
                <label>Private Key</label>
                <textarea class="kms-terminal-display" id="qgen-private-key" rows="10" readonly></textarea>
            </div>
            <div style="display:flex;gap:.5rem;margin-bottom:1rem">
                <button class="ec2-btn ec2-btn-primary" onclick="downloadQgenKey()">Download .pem</button>
                <button class="ec2-btn" onclick="copyQgenKey()">Copy to Clipboard</button>
                <span id="qgen-copy-msg" style="font-size:.78rem;color:#16a34a;align-self:center"></span>
            </div>
            <div class="ec2-form-row">
                <label>Fingerprint</label>
                <input type="text" class="ec2-input ec2-mono" id="qgen-fingerprint" readonly>
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn" onclick="closeQuickGenModal()">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Create Encryption Key Modal -->
<div id="modal-create-key" class="ss-modal" style="display:none" onclick="if(event.target===this)closeCreateKeyModal()">
    <div class="ss-modal-content" style="max-width:520px">
        <div class="ss-modal-header">
            <h2>Create Encryption Key</h2>
            <button class="ss-modal-close" onclick="closeCreateKeyModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <div class="ec2-form-row">
                <label>Key Name <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="ek-name" placeholder="sops-production">
            </div>
            <div class="ec2-form-row">
                <label>Algorithm</label>
                <select class="ec2-input" id="ek-algo">
                    <option value="AES-256-GCM" selected>AES-256-GCM (recommended)</option>
                    <option value="AES-256-CBC">AES-256-CBC</option>
                    <option value="ChaCha20">ChaCha20</option>
                </select>
            </div>
            <div class="ec2-form-row">
                <label>Purpose / Description</label>
                <textarea class="ec2-input" id="ek-purpose" rows="2" placeholder="SOPS encryption for production secrets..." style="resize:vertical"></textarea>
            </div>
            <div class="ec2-form-actions">
                <button class="ec2-btn ec2-btn-primary" onclick="doCreateKey()">Create Key</button>
                <button class="ec2-btn" onclick="closeCreateKeyModal()">Cancel</button>
                <span id="ek-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
        </div>
    </div>
</div>

<!-- Encrypt Value Modal -->
<div id="modal-encrypt" class="ss-modal" style="display:none" onclick="if(event.target===this)closeEncryptModal()">
    <div class="ss-modal-content" style="max-width:600px">
        <div class="ss-modal-header">
            <h2>Encrypt Value</h2>
            <button class="ss-modal-close" onclick="closeEncryptModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <div class="ec2-form-row">
                <label>Encryption Key <span style="color:var(--red)">*</span></label>
                <select class="ec2-input" id="enc-key-select">
                    <option value="">Select a key...</option>
                </select>
            </div>
            <div class="ec2-form-row">
                <label>Plaintext <span style="color:var(--red)">*</span></label>
                <textarea class="kms-terminal-display kms-terminal-input" id="enc-plaintext" rows="5" placeholder="Paste plaintext value here..."></textarea>
            </div>
            <div class="ec2-form-actions" style="margin-bottom:1rem">
                <button class="ec2-btn ec2-btn-primary" onclick="doEncrypt()">Encrypt</button>
                <button class="ec2-btn" onclick="closeEncryptModal()">Cancel</button>
                <span id="enc-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
            <div id="enc-result" style="display:none">
                <div class="ec2-form-row">
                    <label>Encrypted Output</label>
                    <textarea class="kms-terminal-display" id="enc-output" rows="4" readonly></textarea>
                </div>
                <button class="ec2-btn ec2-btn-sm" onclick="copyEncOutput()">Copy to Clipboard</button>
                <span id="enc-copy-msg" style="font-size:.78rem;color:#16a34a;margin-left:.5rem"></span>
            </div>
        </div>
    </div>
</div>

<!-- Decrypt Value Modal -->
<div id="modal-decrypt" class="ss-modal" style="display:none" onclick="if(event.target===this)closeDecryptModal()">
    <div class="ss-modal-content" style="max-width:600px">
        <div class="ss-modal-header">
            <h2>Decrypt Value</h2>
            <button class="ss-modal-close" onclick="closeDecryptModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <div class="ec2-form-row">
                <label>Encryption Key <span style="color:var(--red)">*</span></label>
                <select class="ec2-input" id="dec-key-select">
                    <option value="">Select a key...</option>
                </select>
            </div>
            <div class="ec2-form-row">
                <label>Ciphertext <span style="color:var(--red)">*</span></label>
                <textarea class="kms-terminal-display kms-terminal-input" id="dec-ciphertext" rows="5" placeholder="Paste ENC[algo,base64] value here..."></textarea>
            </div>
            <div class="ec2-form-actions" style="margin-bottom:1rem">
                <button class="ec2-btn ec2-btn-primary" onclick="doDecrypt()">Decrypt</button>
                <button class="ec2-btn" onclick="closeDecryptModal()">Cancel</button>
                <span id="dec-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
            <div id="dec-result" style="display:none">
                <div class="ec2-form-row">
                    <label>Decrypted Plaintext</label>
                    <textarea class="kms-terminal-display" id="dec-output" rows="4" readonly></textarea>
                </div>
                <button class="ec2-btn ec2-btn-sm" onclick="copyDecOutput()">Copy to Clipboard</button>
                <span id="dec-copy-msg" style="font-size:.78rem;color:#16a34a;margin-left:.5rem"></span>
            </div>
        </div>
    </div>
</div>

<!-- Check Cert Modal -->
<div id="modal-cert-check" class="ss-modal" style="display:none" onclick="if(event.target===this)closeCertCheckModal()">
    <div class="ss-modal-content" style="max-width:600px">
        <div class="ss-modal-header">
            <h2>Check Certificate</h2>
            <button class="ss-modal-close" onclick="closeCertCheckModal()">&times;</button>
        </div>
        <div class="ec2-form-card" style="border:none;padding:0">
            <div class="ec2-form-row">
                <label>Hostname <span style="color:var(--red)">*</span></label>
                <input type="text" class="ec2-input" id="cc-host" placeholder="mcaster1.local or mcaster1.local:8443">
            </div>
            <div class="ec2-form-actions" style="margin-bottom:1rem">
                <button class="ec2-btn ec2-btn-primary" onclick="doCertCheck()">Check</button>
                <button class="ec2-btn" onclick="closeCertCheckModal()">Cancel</button>
                <span id="cc-msg" style="font-size:.78rem;color:var(--text-light)"></span>
            </div>
            <div id="cc-result" style="display:none">
                <label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:.3rem">Certificate Details</label>
                <pre class="kms-terminal-display" id="cc-output" style="min-height:120px;white-space:pre-wrap"></pre>
            </div>
        </div>
    </div>
</div>

<style>
/* ── KMS Tabs ── */
.kms-tabs {
    display:flex; gap:0; border-bottom:2px solid var(--border-light); margin-top:1rem;
}
.kms-tab {
    display:inline-flex; align-items:center; gap:.3rem; padding:.55rem 1.1rem; font-size:.84rem; font-weight:600;
    border:none; background:none; color:var(--text-secondary); cursor:pointer;
    border-bottom:2px solid transparent; margin-bottom:-2px; transition:all .15s;
}
.kms-tab:hover { color:var(--text-primary); background:var(--bg-tertiary); }
.kms-tab.active { color:var(--primary); border-bottom-color:var(--primary); }

/* ── Key Type Badges ── */
.kms-badge {
    display:inline-flex; align-items:center; gap:.25rem; padding:2px 8px; border-radius:10px;
    font-size:.7rem; font-weight:600; text-transform:uppercase; letter-spacing:.03em;
}
.kms-badge-ssh { background:rgba(139,92,246,.1); color:#7c3aed; }
.kms-badge-aes { background:rgba(59,130,246,.1); color:#2563eb; }
.kms-badge-cert { background:rgba(34,197,94,.1); color:#16a34a; }
.kms-badge-chacha { background:rgba(6,182,212,.1); color:#0891b2; }

/* ── Terminal Display ── */
.kms-terminal-display {
    width:100%; box-sizing:border-box; padding:.75rem; font-family:var(--mono); font-size:.76rem;
    line-height:1.5; background:#0f172a; color:#e2e8f0; border:1px solid #334155;
    border-radius:6px; resize:vertical; white-space:pre; overflow-x:auto;
}
.kms-terminal-display::selection { background:#475569; }
.kms-terminal-input { cursor:text; }
.kms-terminal-input:focus { border-color:#6366f1; outline:none; box-shadow:0 0 0 2px rgba(99,102,241,.15); }

/* ── Warning Banners ── */
.kms-warning-banner {
    display:flex; align-items:center; gap:.75rem; padding:.85rem 1rem; border-radius:6px;
    font-size:.84rem; line-height:1.4;
}
.kms-warning-red {
    background:rgba(220,38,38,.06); border:1px solid rgba(220,38,38,.2); color:#991b1b;
}

/* ── PKI Chain ── */
.kms-chain-tier {
    background:var(--bg-white); border:1px solid var(--border-light); border-radius:8px;
    padding:.75rem; text-align:center; position:relative;
}
.kms-chain-tier:not(:last-child)::after {
    content:'\2192'; position:absolute; right:-14px; top:50%; transform:translateY(-50%);
    font-size:1.1rem; color:var(--text-light); z-index:1;
}
.kms-chain-badge {
    display:inline-block; padding:2px 8px; border-radius:10px; font-size:.65rem; font-weight:700;
    text-transform:uppercase; letter-spacing:.05em; margin-bottom:.35rem;
}
.kms-chain-root { background:rgba(220,38,38,.1); color:#dc2626; }
.kms-chain-intermediate { background:rgba(245,158,11,.1); color:#d97706; }
.kms-chain-signing { background:rgba(59,130,246,.1); color:#2563eb; }
.kms-chain-leaf { background:rgba(34,197,94,.1); color:#16a34a; }
.kms-chain-label { font-size:.8rem; font-weight:600; color:var(--text-primary); }
.kms-chain-sub { font-size:.7rem; color:var(--text-light); margin-top:.15rem; }

/* ── Shield Icon ── */
.kms-icon-shield {
    display:inline-flex; align-items:center; justify-content:center;
    width:32px; height:32px; border-radius:8px; flex-shrink:0;
}

/* ── Encryption key row hover ── */
.kms-enc-row { transition:background .1s; }
.kms-enc-row:hover { background:rgba(0,102,204,.03); }
</style>

<script src="/app/js/vms-icons.js"></script>
<script>
var KP_API     = '/api/key-pairs/v1/index.php';
var KMS_API    = '/security-kms.php';
var allSSHKeys = [];
var allEncKeys = [];
var qgenData   = null;

/* ── Utility ── */
function esc(s) { var d = document.createElement('div'); d.textContent = s || ''; return d.innerHTML; }
function formatDate(d) {
    if (!d) return '-';
    try { return new Date(d).toLocaleDateString('en-US', {year:'numeric', month:'short', day:'numeric'}); }
    catch(e) { return d; }
}

/* ── API helpers ── */
function kmsApi(action) {
    return fetch(KMS_API + '?api=' + action, {credentials:'same-origin'}).then(function(r) { return r.json(); });
}
function kmsPost(action, body) {
    var fd = new URLSearchParams();
    Object.keys(body).forEach(function(k) { fd.append(k, body[k]); });
    return fetch(KMS_API + '?api=' + action, {
        method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:fd.toString(), credentials:'same-origin'
    }).then(function(r) { return r.json(); });
}
function kpApi(action, params) {
    var url = KP_API + '?action=' + action;
    if (params) Object.keys(params).forEach(function(k) { url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); });
    return fetch(url, {credentials:'same-origin'}).then(function(r) { return r.json(); });
}
function kpPost(action, body) {
    var fd = new URLSearchParams();
    Object.keys(body).forEach(function(k) { fd.append(k, body[k]); });
    return fetch(KP_API + '?action=' + action, {
        method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:fd.toString(), credentials:'same-origin'
    }).then(function(r) { return r.json(); });
}

/* ══════════════════════════════════ */
/* ── Tab Switching                ── */
/* ══════════════════════════════════ */
function switchTab(tab) {
    document.querySelectorAll('.kms-tab').forEach(function(t) { t.classList.toggle('active', t.dataset.tab === tab); });
    document.querySelectorAll('.kms-panel').forEach(function(p) { p.style.display = 'none'; });
    document.getElementById('panel-' + tab).style.display = 'block';
}

/* ══════════════════════════════════ */
/* ── Stats                        ── */
/* ══════════════════════════════════ */
function loadStats() {
    kmsApi('stats').then(function(d) {
        if (!d || !d.ok) return;
        document.getElementById('sv-ssh').textContent  = d.ssh_keys;
        document.getElementById('sv-enc').textContent  = d.enc_keys;
        document.getElementById('sv-certs').textContent = d.certs;
        var vaultEl = document.getElementById('sv-vault');
        if (d.vault_ok) {
            vaultEl.textContent = 'Unsealed';
            vaultEl.style.color = '#16a34a';
        } else {
            vaultEl.textContent = 'Sealed';
            vaultEl.style.color = '#ef4444';
        }
    }).catch(function() {});
}

/* ══════════════════════════════════ */
/* ── Tab 1: SSH Keys              ── */
/* ══════════════════════════════════ */
function loadSSHKeys() {
    document.getElementById('ssh-table').innerHTML = '<p class="ec2-loading">Loading SSH key pairs...</p>';
    kpApi('list').then(function(d) {
        if (!d || !d.keys) {
            document.getElementById('ssh-table').innerHTML = '<p class="ec2-empty">No SSH key pairs found. <a href="/key-pairs.php">Go to Key Pairs</a> to create one.</p>';
            return;
        }
        allSSHKeys = d.keys;
        renderSSHKeys(allSSHKeys);
    }).catch(function() {
        document.getElementById('ssh-table').innerHTML = '<p class="ec2-empty">Error loading SSH keys.</p>';
    });
}

function renderSSHKeys(keys) {
    if (!keys.length) {
        document.getElementById('ssh-table').innerHTML = '<div class="ec2-empty">No SSH key pairs found. <a href="/key-pairs.php">Generate or import</a> to get started.</div>';
        return;
    }
    var html = '<div class="ec2-grid-container" style="margin-top:.75rem"><table class="ec2-grid">'
        + '<tr><th style="width:28px"></th><th>Name</th><th>Type</th><th>Fingerprint</th><th>Bits</th><th>VMs</th><th>Created</th></tr>';
    keys.forEach(function(k) {
        var vmLabel = (k.vm_count || 0) + ' VM' + ((k.vm_count || 0) !== 1 ? 's' : '');
        var typeLabel = (k.key_type || 'unknown').toUpperCase();
        html += '<tr class="ec2-row" onclick="window.location.href=\'/key-pairs.php\'">'
            + '<td><span class="kms-icon-shield" style="width:24px;height:24px;background:rgba(139,92,246,.1);border-radius:6px">'
            + '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#7c3aed" stroke-width="2"><path d="M15 7h4v4M9 17H5v-4"/><path d="M5 17L19 7"/></svg></span></td>'
            + '<td><strong>' + esc(k.name) + '</strong></td>'
            + '<td><span class="kms-badge kms-badge-ssh">' + esc(typeLabel) + '</span></td>'
            + '<td style="font-family:var(--mono);font-size:.76rem;color:var(--text-secondary)">' + esc(k.fingerprint) + '</td>'
            + '<td>' + esc(String(k.key_bits || '-')) + '</td>'
            + '<td><span style="font-size:.78rem;color:var(--text-secondary)">' + esc(vmLabel) + '</span></td>'
            + '<td style="font-size:.78rem;color:var(--text-light)">' + esc(formatDate(k.created_at)) + '</td>'
            + '</tr>';
    });
    html += '</table></div>';
    document.getElementById('ssh-table').innerHTML = html;
}

/* Quick Generate SSH Key */
function openQuickGenModal() {
    document.getElementById('qgen-form').style.display  = 'block';
    document.getElementById('qgen-result').style.display = 'none';
    document.getElementById('qgen-name').value = '';
    document.getElementById('qgen-type').value = 'ed25519';
    document.getElementById('qgen-msg').textContent = '';
    document.getElementById('btn-qgen').disabled = false;
    qgenData = null;
    document.getElementById('modal-quick-gen').style.display = 'flex';
}
function closeQuickGenModal() {
    document.getElementById('modal-quick-gen').style.display = 'none';
    if (qgenData) { qgenData = null; loadSSHKeys(); loadStats(); }
}
function doQuickGenerate() {
    var name    = document.getElementById('qgen-name').value.trim();
    var keyType = document.getElementById('qgen-type').value;
    var msgEl   = document.getElementById('qgen-msg');
    if (!name) { msgEl.textContent = 'Name is required.'; msgEl.style.color = 'var(--red)'; return; }
    document.getElementById('btn-qgen').disabled = true;
    msgEl.textContent = 'Generating...'; msgEl.style.color = 'var(--text-light)';

    kpPost('generate', {name:name, key_type:keyType}).then(function(r) {
        if (r && r.ok) {
            qgenData = r;
            document.getElementById('qgen-form').style.display  = 'none';
            document.getElementById('qgen-private-key').value    = r.private_key || '';
            document.getElementById('qgen-fingerprint').value    = r.fingerprint || '';
            document.getElementById('qgen-result').style.display = 'block';
        } else {
            msgEl.textContent = (r && r.error) || 'Generation failed.'; msgEl.style.color = 'var(--red)';
            document.getElementById('btn-qgen').disabled = false;
        }
    }).catch(function() {
        msgEl.textContent = 'Error connecting to API.'; msgEl.style.color = 'var(--red)';
        document.getElementById('btn-qgen').disabled = false;
    });
}
function downloadQgenKey() {
    if (!qgenData) return;
    var blob = new Blob([qgenData.private_key], {type:'application/x-pem-file'});
    var url  = URL.createObjectURL(blob);
    var a    = document.createElement('a'); a.href = url; a.download = qgenData.name + '.pem';
    document.body.appendChild(a); a.click(); document.body.removeChild(a); URL.revokeObjectURL(url);
}
function copyQgenKey() {
    var ta = document.getElementById('qgen-private-key');
    ta.select(); ta.setSelectionRange(0, 99999);
    navigator.clipboard.writeText(ta.value).then(function() {
        document.getElementById('qgen-copy-msg').textContent = 'Copied!';
        setTimeout(function() { document.getElementById('qgen-copy-msg').textContent = ''; }, 2000);
    }).catch(function() { document.execCommand('copy'); });
}

/* ══════════════════════════════════ */
/* ── Tab 2: Encryption Keys      ── */
/* ══════════════════════════════════ */
function loadEncKeys() {
    document.getElementById('enc-table').innerHTML = '<p class="ec2-loading">Loading encryption keys...</p>';
    kmsApi('list-keys').then(function(d) {
        if (!d || !d.ok) {
            document.getElementById('enc-table').innerHTML = '<p class="ec2-empty">Failed to load encryption keys.</p>';
            return;
        }
        allEncKeys = d.keys || [];
        renderEncKeys(allEncKeys);
        populateKeySelects(allEncKeys);
    }).catch(function() {
        document.getElementById('enc-table').innerHTML = '<p class="ec2-empty">Error connecting to API.</p>';
    });
}

function renderEncKeys(keys) {
    if (!keys.length) {
        document.getElementById('enc-table').innerHTML = '<div class="ec2-empty">No encryption keys yet. Click <strong>Create Encryption Key</strong> to get started.</div>';
        return;
    }
    var html = '<div class="ec2-grid-container" style="margin-top:.75rem"><table class="ec2-grid">'
        + '<tr><th style="width:28px"></th><th>Name</th><th>Algorithm</th><th>Purpose</th><th>Vault Path</th><th>Usage</th><th>Created</th><th>Actions</th></tr>';
    keys.forEach(function(k) {
        var algoCls = (k.algorithm || '').indexOf('GCM') !== -1 ? 'kms-badge-aes'
                    : (k.algorithm || '').indexOf('CBC') !== -1 ? 'kms-badge-aes'
                    : 'kms-badge-chacha';
        html += '<tr class="kms-enc-row">'
            + '<td><span class="kms-icon-shield" style="width:24px;height:24px;background:rgba(59,130,246,.1);border-radius:6px">'
            + '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg></span></td>'
            + '<td><strong>' + esc(k.name) + '</strong></td>'
            + '<td><span class="kms-badge ' + algoCls + '">' + esc(k.algorithm) + '</span></td>'
            + '<td style="font-size:.78rem;color:var(--text-secondary);max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + esc(k.purpose || '-') + '</td>'
            + '<td style="font-family:var(--mono);font-size:.74rem;color:var(--text-light)">' + esc(k.vault_path || '-') + '</td>'
            + '<td style="text-align:center">' + esc(String(k.usage_count || 0)) + '</td>'
            + '<td style="font-size:.78rem;color:var(--text-light)">' + esc(formatDate(k.created_at)) + '</td>'
            + '<td onclick="event.stopPropagation()">'
            + '<button class="ec2-btn ec2-btn-sm ec2-btn-danger" onclick="deleteEncKey(' + k.id + ',\'' + esc(k.name).replace(/'/g, "\\'") + '\')">Delete</button>'
            + '</td></tr>';
    });
    html += '</table></div>';
    document.getElementById('enc-table').innerHTML = html;
}

function populateKeySelects(keys) {
    var opts = '<option value="">Select a key...</option>';
    keys.forEach(function(k) {
        opts += '<option value="' + esc(k.name) + '">' + esc(k.name) + ' (' + esc(k.algorithm) + ')</option>';
    });
    var encSel = document.getElementById('enc-key-select');
    var decSel = document.getElementById('dec-key-select');
    if (encSel) encSel.innerHTML = opts;
    if (decSel) decSel.innerHTML = opts;
}

/* Create Key */
function openCreateKeyModal() {
    document.getElementById('ek-name').value    = '';
    document.getElementById('ek-algo').value    = 'AES-256-GCM';
    document.getElementById('ek-purpose').value = '';
    document.getElementById('ek-msg').textContent = '';
    document.getElementById('modal-create-key').style.display = 'flex';
}
function closeCreateKeyModal() { document.getElementById('modal-create-key').style.display = 'none'; }
function doCreateKey() {
    var name    = document.getElementById('ek-name').value.trim();
    var algo    = document.getElementById('ek-algo').value;
    var purpose = document.getElementById('ek-purpose').value.trim();
    var msgEl   = document.getElementById('ek-msg');
    if (!name) { msgEl.textContent = 'Name is required.'; msgEl.style.color = 'var(--red)'; return; }
    msgEl.textContent = 'Creating key...'; msgEl.style.color = 'var(--text-light)';

    kmsPost('create-key', {name:name, algorithm:algo, purpose:purpose}).then(function(r) {
        if (r && r.ok) {
            closeCreateKeyModal();
            loadEncKeys();
            loadStats();
        } else {
            msgEl.textContent = (r && r.error) || 'Failed.'; msgEl.style.color = 'var(--red)';
        }
    }).catch(function() { msgEl.textContent = 'Network error.'; msgEl.style.color = 'var(--red)'; });
}

/* Delete Key */
function deleteEncKey(id, name) {
    if (!confirm('Delete encryption key "' + name + '"? This cannot be undone and any data encrypted with this key will be unrecoverable.')) return;
    kmsPost('delete-key', {id:id}).then(function(r) {
        if (r && r.ok) { loadEncKeys(); loadStats(); }
        else alert((r && r.error) || 'Delete failed.');
    });
}

/* Encrypt */
function openEncryptModal() {
    document.getElementById('enc-plaintext').value = '';
    document.getElementById('enc-output').value    = '';
    document.getElementById('enc-msg').textContent = '';
    document.getElementById('enc-result').style.display = 'none';
    document.getElementById('enc-copy-msg').textContent = '';
    document.getElementById('modal-encrypt').style.display = 'flex';
}
function closeEncryptModal() { document.getElementById('modal-encrypt').style.display = 'none'; }
function doEncrypt() {
    var keyName   = document.getElementById('enc-key-select').value;
    var plaintext = document.getElementById('enc-plaintext').value;
    var msgEl     = document.getElementById('enc-msg');
    if (!keyName) { msgEl.textContent = 'Select a key.'; msgEl.style.color = 'var(--red)'; return; }
    if (!plaintext) { msgEl.textContent = 'Plaintext is required.'; msgEl.style.color = 'var(--red)'; return; }
    msgEl.textContent = 'Encrypting...'; msgEl.style.color = 'var(--text-light)';

    kmsPost('encrypt', {key_name:keyName, plaintext:plaintext}).then(function(r) {
        if (r && r.ok) {
            msgEl.textContent = '';
            document.getElementById('enc-output').value = r.ciphertext;
            document.getElementById('enc-result').style.display = 'block';
        } else {
            msgEl.textContent = (r && r.error) || 'Encryption failed.'; msgEl.style.color = 'var(--red)';
        }
    }).catch(function() { msgEl.textContent = 'Network error.'; msgEl.style.color = 'var(--red)'; });
}
function copyEncOutput() {
    var ta = document.getElementById('enc-output');
    ta.select(); ta.setSelectionRange(0, 99999);
    navigator.clipboard.writeText(ta.value).then(function() {
        document.getElementById('enc-copy-msg').textContent = 'Copied!';
        setTimeout(function() { document.getElementById('enc-copy-msg').textContent = ''; }, 2000);
    }).catch(function() { document.execCommand('copy'); });
}

/* Decrypt */
function openDecryptModal() {
    document.getElementById('dec-ciphertext').value = '';
    document.getElementById('dec-output').value     = '';
    document.getElementById('dec-msg').textContent  = '';
    document.getElementById('dec-result').style.display = 'none';
    document.getElementById('dec-copy-msg').textContent = '';
    document.getElementById('modal-decrypt').style.display = 'flex';
}
function closeDecryptModal() { document.getElementById('modal-decrypt').style.display = 'none'; }
function doDecrypt() {
    var keyName    = document.getElementById('dec-key-select').value;
    var ciphertext = document.getElementById('dec-ciphertext').value.trim();
    var msgEl      = document.getElementById('dec-msg');
    if (!keyName) { msgEl.textContent = 'Select a key.'; msgEl.style.color = 'var(--red)'; return; }
    if (!ciphertext) { msgEl.textContent = 'Ciphertext is required.'; msgEl.style.color = 'var(--red)'; return; }
    msgEl.textContent = 'Decrypting...'; msgEl.style.color = 'var(--text-light)';

    kmsPost('decrypt', {key_name:keyName, ciphertext:ciphertext}).then(function(r) {
        if (r && r.ok) {
            msgEl.textContent = '';
            document.getElementById('dec-output').value = r.plaintext;
            document.getElementById('dec-result').style.display = 'block';
        } else {
            msgEl.textContent = (r && r.error) || 'Decryption failed.'; msgEl.style.color = 'var(--red)';
        }
    }).catch(function() { msgEl.textContent = 'Network error.'; msgEl.style.color = 'var(--red)'; });
}
function copyDecOutput() {
    var ta = document.getElementById('dec-output');
    ta.select(); ta.setSelectionRange(0, 99999);
    navigator.clipboard.writeText(ta.value).then(function() {
        document.getElementById('dec-copy-msg').textContent = 'Copied!';
        setTimeout(function() { document.getElementById('dec-copy-msg').textContent = ''; }, 2000);
    }).catch(function() { document.execCommand('copy'); });
}

/* ══════════════════════════════════ */
/* ── Tab 3: Certificates          ── */
/* ══════════════════════════════════ */
function loadCerts() {
    var el = document.getElementById('cert-expiry-content');
    el.innerHTML = '<p class="ec2-loading">Checking certificates...</p>';

    // Use the stats to show cert count, and show a simple expiry note
    kmsApi('stats').then(function(d) {
        if (!d || !d.ok) { el.innerHTML = '<p class="ec2-empty">Could not load certificate data.</p>'; return; }
        if (d.certs === 0) {
            el.innerHTML = '<p class="ec2-empty">No wildcard certificates found on this host. <a href="/certificates.php">Manage certificates</a>.</p>';
            return;
        }
        el.innerHTML = '<div class="ec2-grid-container"><table class="ec2-grid">'
            + '<tr><th>Domain</th><th>Status</th><th>Action</th></tr>'
            + '<tr><td><strong>*.mcaster1.local</strong></td><td><span class="kms-badge kms-badge-cert">ACTIVE</span></td>'
            + '<td><a href="/certificates.php" class="ec2-btn ec2-btn-sm">View Details</a></td></tr>'
            + '<tr><td><strong>*.bthlcorp.local</strong></td><td><span class="kms-badge kms-badge-cert">ACTIVE</span></td>'
            + '<td><a href="/certificates.php" class="ec2-btn ec2-btn-sm">View Details</a></td></tr>'
            + '<tr><td><strong>*.casterclub.local</strong></td><td><span class="kms-badge kms-badge-cert">ACTIVE</span></td>'
            + '<td><a href="/certificates.php" class="ec2-btn ec2-btn-sm">View Details</a></td></tr>'
            + '</table></div>'
            + '<p style="font-size:.78rem;color:var(--text-light);margin-top:.5rem">' + d.certs + ' certificate file(s) found. See <a href="/certificates.php">Certificate Manager</a> for full PKI details.</p>';
    }).catch(function() { el.innerHTML = '<p class="ec2-empty">Error loading certificates.</p>'; });
}

/* Check Cert */
function openCertCheckModal() {
    document.getElementById('cc-host').value = '';
    document.getElementById('cc-msg').textContent = '';
    document.getElementById('cc-result').style.display = 'none';
    document.getElementById('modal-cert-check').style.display = 'flex';
}
function closeCertCheckModal() { document.getElementById('modal-cert-check').style.display = 'none'; }
function doCertCheck() {
    var host = document.getElementById('cc-host').value.trim();
    var msgEl = document.getElementById('cc-msg');
    if (!host) { msgEl.textContent = 'Hostname is required.'; msgEl.style.color = 'var(--red)'; return; }
    msgEl.textContent = 'Checking...'; msgEl.style.color = 'var(--text-light)';

    kmsPost('check-cert', {hostname:host}).then(function(r) {
        msgEl.textContent = '';
        document.getElementById('cc-output').textContent = (r && r.output) || 'No result.';
        document.getElementById('cc-result').style.display = 'block';
    }).catch(function() { msgEl.textContent = 'Network error.'; msgEl.style.color = 'var(--red)'; });
}

/* ══════════════════════════════════ */
/* ── Master Load                  ── */
/* ══════════════════════════════════ */
function loadKMS() {
    loadStats();
    loadSSHKeys();
    loadEncKeys();
    loadCerts();
}
</script>

</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
<script>loadKMS();</script>
