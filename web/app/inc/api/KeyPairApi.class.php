<?php
/**
 * KeyPairApi — SSH Key Pair management
 * Endpoint: /api/key-pairs/v1/
 * Generates SSH keys, stores private key in Vault, public key in DB.
 * JSON-only.
 */
require_once __DIR__ . '/ApiBase.class.php';

class KeyPairApi extends ApiBase {

    protected function handle(): void {
        match ($this->action) {
            'list'           => $this->listKeys(),
            'get'            => $this->getKey(),
            'generate'       => $this->generateKey(),
            'import'         => $this->importKey(),
            'delete'         => $this->deleteKey(),
            'download'       => $this->downloadPrivateKey(),
            'assignments'    => $this->listAssignments(),
            default          => $this->error('unknown action: ' . $this->action),
        };
    }

    private function listKeys(): void {
        $rows = db_rows("
            SELECT id, name, fingerprint, key_type, key_bits, vault_path, created_at,
                   (SELECT COUNT(*) FROM vm_key_assignments WHERE key_pair_id = ssh_key_pairs.id) AS vm_count
            FROM ssh_key_pairs ORDER BY name
        ");
        $this->json(['keys' => $rows, 'total' => count($rows)]);
    }

    private function getKey(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $key = db_row("SELECT id, name, fingerprint, public_key, key_type, key_bits, vault_path, created_at FROM ssh_key_pairs WHERE id = ?", [$id]);
        if (!$key) { $this->error('key pair not found', 404); return; }
        $assignments = db_rows("SELECT * FROM vm_key_assignments WHERE key_pair_id = ?", [$id]);
        $key['assignments'] = $assignments;
        $this->json($key);
    }

    private function generateKey(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $keyType = $this->param('key_type', 'ed25519');
        $bits = $this->paramInt('key_bits', 0);

        // Validate name uniqueness
        if (db_row("SELECT id FROM ssh_key_pairs WHERE name = ?", [$name])) {
            $this->error("key pair '$name' already exists", 409);
            return;
        }

        // Generate SSH key pair
        $tmpDir = sys_get_temp_dir() . '/mc1-keygen-' . uniqid();
        mkdir($tmpDir, 0700, true);
        $keyFile = $tmpDir . '/id_' . $keyType;

        $cmd = match ($keyType) {
            'ed25519' => "ssh-keygen -t ed25519 -f " . escapeshellarg($keyFile) . " -N '' -C " . escapeshellarg("$name@stacksmith") . " 2>&1",
            'ecdsa'   => "ssh-keygen -t ecdsa -b 521 -f " . escapeshellarg($keyFile) . " -N '' -C " . escapeshellarg("$name@stacksmith") . " 2>&1",
            'rsa'     => "ssh-keygen -t rsa -b " . ($bits ?: 4096) . " -f " . escapeshellarg($keyFile) . " -N '' -C " . escapeshellarg("$name@stacksmith") . " 2>&1",
            default   => null,
        };

        if (!$cmd) { $this->error('unsupported key type'); return; }

        $output = shell_exec($cmd);
        if (!file_exists($keyFile) || !file_exists($keyFile . '.pub')) {
            $this->error('key generation failed: ' . $output);
            $this->cleanup($tmpDir);
            return;
        }

        $privateKey = file_get_contents($keyFile);
        $publicKey = trim(file_get_contents($keyFile . '.pub'));

        // Get fingerprint
        $fpOutput = trim(shell_exec("ssh-keygen -lf " . escapeshellarg($keyFile . '.pub') . " 2>&1"));
        $fingerprint = explode(' ', $fpOutput)[1] ?? $fpOutput;

        // Store private key in Vault
        $vaultPath = "stacksmith/keypairs/$name";
        $vault = \VaultClient::instance();
        $stored = $vault->write($vaultPath, [
            'private_key' => $privateKey,
            'public_key' => $publicKey,
            'fingerprint' => $fingerprint,
            'type' => $keyType,
        ]);

        if (!$stored) {
            // Vault unavailable — store fingerprint only, warn user
            $vaultPath = 'vault-unavailable';
        }

        // Store in DB (public key + fingerprint only, private key in Vault)
        $actualBits = match ($keyType) {
            'ed25519' => 256,
            'ecdsa' => 521,
            'rsa' => $bits ?: 4096,
            default => 0,
        };
        db_run("INSERT INTO ssh_key_pairs (name, fingerprint, public_key, key_type, key_bits, vault_path, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$name, $fingerprint, $publicKey, $keyType, $actualBits, $vaultPath, $this->user['id'] ?? 0]);
        $keyId = db_last_id();

        // Return private key for ONE-TIME download (user must save it now)
        $this->audit('keypair.generate', 'key_pair', $name, "type=$keyType fingerprint=$fingerprint");

        // Clean up temp files
        $this->cleanup($tmpDir);

        $this->json([
            'ok' => true,
            'message' => "Key pair '$name' generated. Download the private key now — it won't be shown again.",
            'id' => $keyId,
            'name' => $name,
            'fingerprint' => $fingerprint,
            'public_key' => $publicKey,
            'private_key' => $privateKey, // ONE-TIME — only returned on generate
            'key_type' => $keyType,
            'vault_path' => $vaultPath,
        ]);
    }

    private function importKey(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $publicKey = $this->paramRequired('public_key'); if (!$publicKey) return;

        if (db_row("SELECT id FROM ssh_key_pairs WHERE name = ?", [$name])) {
            $this->error("key pair '$name' already exists", 409);
            return;
        }

        // Write pubkey to temp file for fingerprinting
        $tmpFile = tempnam(sys_get_temp_dir(), 'mc1key');
        file_put_contents($tmpFile, $publicKey);
        $fpOutput = trim(shell_exec("ssh-keygen -lf " . escapeshellarg($tmpFile) . " 2>&1"));
        unlink($tmpFile);
        $fingerprint = explode(' ', $fpOutput)[1] ?? 'unknown';

        // Detect key type
        $keyType = 'rsa';
        if (str_contains($publicKey, 'ssh-ed25519')) $keyType = 'ed25519';
        elseif (str_contains($publicKey, 'ecdsa-sha2')) $keyType = 'ecdsa';

        db_run("INSERT INTO ssh_key_pairs (name, fingerprint, public_key, key_type, key_bits, vault_path, created_by) VALUES (?, ?, ?, ?, 0, 'imported', ?)",
            [$name, $fingerprint, trim($publicKey), $keyType, $this->user['id'] ?? 0]);

        $this->audit('keypair.import', 'key_pair', $name, "type=$keyType");
        $this->ok(['message' => "Public key '$name' imported", 'id' => db_last_id()]);
    }

    private function deleteKey(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $key = db_row("SELECT name, vault_path FROM ssh_key_pairs WHERE id = ?", [$id]);
        if (!$key) { $this->error('not found', 404); return; }

        // Check if assigned to any VMs
        $vms = db_scalar("SELECT COUNT(*) FROM vm_key_assignments WHERE key_pair_id = ?", [$id]);
        if ($vms > 0) { $this->error("key is assigned to $vms VM(s) — unassign first"); return; }

        db_run("DELETE FROM ssh_key_pairs WHERE id = ?", [$id]);
        $this->audit('keypair.delete', 'key_pair', $key['name'], '');
        $this->ok(['message' => "Key pair '{$key['name']}' deleted"]);
    }

    private function downloadPrivateKey(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $key = db_row("SELECT name, vault_path FROM ssh_key_pairs WHERE id = ?", [$id]);
        if (!$key) { $this->error('not found', 404); return; }

        if ($key['vault_path'] === 'imported' || $key['vault_path'] === 'vault-unavailable') {
            $this->error('private key not available — was imported without private key or Vault was unavailable');
            return;
        }

        // Read from Vault
        $vault = \VaultClient::instance();
        $data = $vault->read($key['vault_path']);
        $privateKey = $data['private_key'] ?? '';

        if (!$privateKey) {
            $this->error('private key not found in Vault');
            return;
        }

        $this->json(['name' => $key['name'], 'private_key' => $privateKey]);
    }

    private function listAssignments(): void {
        $keyId = $this->param('key_id', '');
        $vmName = $this->param('vm_name', '');
        $where = [];
        $params = [];
        if ($keyId) { $where[] = "a.key_pair_id = ?"; $params[] = $keyId; }
        if ($vmName) { $where[] = "a.vm_name = ?"; $params[] = $vmName; }
        $whereStr = $where ? "WHERE " . implode(' AND ', $where) : "";

        $rows = db_rows("
            SELECT a.*, k.name as key_name, k.fingerprint
            FROM vm_key_assignments a
            JOIN ssh_key_pairs k ON k.id = a.key_pair_id
            $whereStr ORDER BY a.injected_at DESC
        ", $params);
        $this->json(['assignments' => $rows, 'total' => count($rows)]);
    }

    private function cleanup(string $dir): void {
        $files = glob($dir . '/*');
        foreach ($files as $f) { unlink($f); }
        @rmdir($dir);
    }
}
