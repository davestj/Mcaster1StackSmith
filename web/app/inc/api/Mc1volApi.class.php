<?php
/**
 * Mc1volApi — MC1Vol loopback volume management with encryption support
 * Endpoint: /api/mc1vol/v1/
 *
 * JSON-only. No HTML. Content-Type: application/json.
 * Table: mc1_volumes
 */
require_once __DIR__ . '/ApiBase.class.php';

class Mc1volApi extends ApiBase {

    private const AGENT_PORT = 9590;

    protected function handle(): void {
        match ($this->action) {
            // Volumes
            'list'        => $this->listVolumes(),
            'get'         => $this->getVolume(),
            'create'      => $this->createVolume(),
            'delete'      => $this->deleteVolume(),
            'resize'      => $this->resizeVolume(),

            // Instance attachment
            'attach'      => $this->attachToInstance(),
            'detach'      => $this->detachFromInstance(),

            // Encryption
            'encrypt'     => $this->encryptVolume(),

            // Query
            'by-instance' => $this->byInstance(),

            // Hypervisor storage
            'storage-disks'  => $this->storageDisks(),
            'create-volume'  => $this->createVolumeOnHost(),

            default => $this->error('unknown action: ' . $this->action),
        };
    }

    // ── Agent REST client ──

    private function agentToken(): string {
        static $token = null;
        if ($token === null) {
            $tokenFile = '/opt/stacksmith/agent-token';
            $token = file_exists($tokenFile) ? trim(file_get_contents($tokenFile)) : '';
            if (!$token) $token = $this->vault('stacksmith/agent', 'token');
        }
        return $token;
    }

    private function agentGet(array $host, string $path): ?array {
        $scheme = $host['agent_scheme'] ?? 'https';
        $ip = $host['ip_address'] ?? $host['ip'] ?? '';
        $url = "$scheme://$ip:" . self::AGENT_PORT . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['X-Agent-Token: ' . $this->agentToken()],
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($code !== 200 || !$resp) return null;
        return json_decode($resp, true);
    }

    private function agentPost(array $host, string $path, array $body = []): ?array {
        $scheme = $host['agent_scheme'] ?? 'https';
        $ip = $host['ip_address'] ?? $host['ip'] ?? '';
        $url = "$scheme://$ip:" . self::AGENT_PORT . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_POSTFIELDS     => json_encode($body),
            CURLOPT_HTTPHEADER     => [
                'X-Agent-Token: ' . $this->agentToken(),
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!$resp) return null;
        return json_decode($resp, true);
    }

    // ── Volumes ──

    private function listVolumes(): void {
        $rows = db_rows("
            SELECT v.*,
                   CONCAT('vol-', LPAD(v.id, 5, '0')) AS volume_id
            FROM mc1_volumes v
            ORDER BY v.created_at DESC
        ");
        $this->json(['volumes' => $rows, 'total' => count($rows)]);
    }

    private function getVolume(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $vol = db_row("SELECT *, CONCAT('vol-', LPAD(id, 5, '0')) AS volume_id FROM mc1_volumes WHERE id = ?", [$id]);
        if (!$vol) { $this->error('volume not found', 404); return; }
        $this->json($vol);
    }

    private function createVolume(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $sizeGb = $this->paramInt('size_gb', 10);

        if ($sizeGb < 1 || $sizeGb > 16384) {
            $this->error('size_gb must be between 1 and 16384', 400); return;
        }

        $encrypted  = $this->param('encrypted', false) ? 1 : 0;
        $filesystem = $this->param('filesystem', 'ext4');
        $allowed_fs = ['ext4', 'xfs', 'ntfs'];
        if (!in_array($filesystem, $allowed_fs, true)) {
            $this->error('filesystem must be one of: ' . implode(', ', $allowed_fs), 400); return;
        }

        $existing = db_row("SELECT id FROM mc1_volumes WHERE name = ?", [$name]);
        if ($existing) { $this->error('volume name already exists', 409); return; }

        db_run("INSERT INTO mc1_volumes (name, size_gb, encrypted, filesystem, status, created_at, updated_at)
                VALUES (?, ?, ?, ?, 'available', NOW(), NOW())",
            [$name, $sizeGb, $encrypted, $filesystem]
        );
        $id = ss_db()->lastInsertId();

        $this->audit('create', 'volume', (string)$id, "Created volume: $name ({$sizeGb}GB, $filesystem" . ($encrypted ? ', encrypted' : '') . ")");
        $this->ok(['id' => (int)$id, 'volume_id' => 'vol-' . str_pad($id, 5, '0', STR_PAD_LEFT), 'name' => $name]);
    }

    private function deleteVolume(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;

        $vol = db_row("SELECT * FROM mc1_volumes WHERE id = ?", [$id]);
        if (!$vol) { $this->error('volume not found', 404); return; }

        if (!empty($vol['instance_id'])) {
            $this->error('cannot delete: volume is attached to instance ' . $vol['instance_id'], 409); return;
        }

        db_run("DELETE FROM mc1_volumes WHERE id = ?", [$id]);

        $this->audit('delete', 'volume', (string)$id, "Deleted volume: {$vol['name']}");
        $this->ok(['deleted' => (int)$id]);
    }

    private function resizeVolume(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $newSize = $this->paramInt('size_gb', 0);

        $vol = db_row("SELECT * FROM mc1_volumes WHERE id = ?", [$id]);
        if (!$vol) { $this->error('volume not found', 404); return; }

        if ($newSize <= (int)$vol['size_gb']) {
            $this->error('new size must be larger than current size (' . $vol['size_gb'] . ' GB)', 400); return;
        }
        if ($newSize > 16384) {
            $this->error('maximum volume size is 16384 GB', 400); return;
        }

        db_run("UPDATE mc1_volumes SET size_gb = ?, updated_at = NOW() WHERE id = ?", [$newSize, $id]);

        $this->audit('resize', 'volume', (string)$id, "Resized {$vol['name']}: {$vol['size_gb']}GB -> {$newSize}GB");
        $this->ok(['id' => (int)$id, 'old_size_gb' => (int)$vol['size_gb'], 'new_size_gb' => $newSize]);
    }

    // ── Instance Attachment ──

    private function attachToInstance(): void {
        if (!$this->requirePost()) return;
        $id         = $this->paramRequired('id'); if (!$id) return;
        $instanceId = $this->paramRequired('instance_id'); if (!$instanceId) return;
        $mountPoint = $this->param('mount_point', '/mnt/vol');
        $host       = $this->param('host', '');
        $vmName     = $this->param('vm_name', '');

        $vol = db_row("SELECT * FROM mc1_volumes WHERE id = ?", [$id]);
        if (!$vol) { $this->error('volume not found', 404); return; }

        if (!empty($vol['instance_id'])) {
            $this->error('volume already attached to instance ' . $vol['instance_id'], 409); return;
        }

        db_run("UPDATE mc1_volumes SET instance_id = ?, host = ?, vm_name = ?, mount_point = ?, status = 'in-use', updated_at = NOW() WHERE id = ?",
            [$instanceId, $host, $vmName, $mountPoint, $id]
        );

        $this->audit('attach', 'volume', (string)$id, "Attached {$vol['name']} to $instanceId at $mountPoint");
        $this->ok(['attached' => true]);
    }

    private function detachFromInstance(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;

        $vol = db_row("SELECT * FROM mc1_volumes WHERE id = ?", [$id]);
        if (!$vol) { $this->error('volume not found', 404); return; }

        if (empty($vol['instance_id'])) {
            $this->error('volume is not attached to any instance', 400); return;
        }

        db_run("UPDATE mc1_volumes SET instance_id = NULL, host = NULL, vm_name = NULL, mount_point = NULL, status = 'available', updated_at = NOW() WHERE id = ?", [$id]);

        $this->audit('detach', 'volume', (string)$id, "Detached {$vol['name']} from {$vol['instance_id']}");
        $this->ok(['detached' => true]);
    }

    // ── Encryption ──

    private function encryptVolume(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;

        $vol = db_row("SELECT * FROM mc1_volumes WHERE id = ?", [$id]);
        if (!$vol) { $this->error('volume not found', 404); return; }

        if ((int)$vol['encrypted']) {
            $this->error('volume is already encrypted', 409); return;
        }

        $vaultPath = 'stacksmith/volumes/vol-' . str_pad($id, 5, '0', STR_PAD_LEFT);

        db_run("UPDATE mc1_volumes SET encrypted = 1, vault_path = ?, updated_at = NOW() WHERE id = ?", [$vaultPath, $id]);

        $this->audit('encrypt', 'volume', (string)$id, "Encrypted volume: {$vol['name']}, key at $vaultPath");
        $this->ok(['encrypted' => true, 'vault_path' => $vaultPath]);
    }

    // ── Query ──

    private function byInstance(): void {
        $instanceId = $this->paramRequired('instance_id'); if (!$instanceId) return;

        $volumes = db_rows("
            SELECT *, CONCAT('vol-', LPAD(id, 5, '0')) AS volume_id
            FROM mc1_volumes
            WHERE instance_id = ?
            ORDER BY mount_point
        ", [$instanceId]);

        $this->json(['instance_id' => $instanceId, 'volumes' => $volumes, 'total' => count($volumes)]);
    }

    // ── Hypervisor Storage ──

    /**
     * Proxy to agent /storage/disks — returns disk/mount info for a hypervisor host.
     * GET ?action=storage-disks&host=mc1-kvm-1
     */
    private function storageDisks(): void {
        $hostName = $this->paramRequired('host'); if (!$hostName) return;

        $host = db_row("
            SELECT ip_address, agent_enabled, agent_scheme, hypervisor_type
            FROM kvm_hosts WHERE name = ?
        ", [$hostName]);
        if (!$host) { $this->error('host not found: ' . $hostName, 404); return; }
        if (!(int)$host['agent_enabled']) { $this->error('agent not enabled on ' . $hostName, 400); return; }

        $data = $this->agentGet($host, '/storage/disks');
        if (!$data) {
            $this->error('agent unreachable or returned no data for ' . $hostName, 502);
            return;
        }

        // Pass through agent response with host metadata
        $data['host'] = $hostName;
        $data['type'] = $host['hypervisor_type'] ?? 'kvm';
        $this->json($data);
    }

    /**
     * Create a volume on a hypervisor via agent /storage/create, then record in DB.
     * POST ?action=create-volume
     * Body: { host, name, size_gb, format, path, thin }
     */
    private function createVolumeOnHost(): void {
        if (!$this->requirePost()) return;

        $hostName = $this->paramRequired('host');   if (!$hostName) return;
        $name     = $this->paramRequired('name');   if (!$name) return;
        $sizeGb   = $this->paramInt('size_gb', 10);
        $format   = $this->param('format', 'qcow2');
        $path     = $this->param('path', '');
        $thin     = $this->param('thin', true) ? true : false;
        $encrypted = $this->param('encrypted', false) ? 1 : 0;

        if ($sizeGb < 1 || $sizeGb > 16384) {
            $this->error('size_gb must be between 1 and 16384', 400); return;
        }

        $allowedFormats = ['qcow2', 'raw', 'vhdx', 'vhd', 'vmdk', 'vdi'];
        if (!in_array($format, $allowedFormats, true)) {
            $this->error('format must be one of: ' . implode(', ', $allowedFormats), 400); return;
        }

        // Check for duplicate name
        $existing = db_row("SELECT id FROM mc1_volumes WHERE name = ?", [$name]);
        if ($existing) { $this->error('volume name already exists', 409); return; }

        // Resolve host
        $host = db_row("
            SELECT ip_address, agent_enabled, agent_scheme, hypervisor_type
            FROM kvm_hosts WHERE name = ?
        ", [$hostName]);
        if (!$host) { $this->error('host not found: ' . $hostName, 404); return; }

        // Provision LUKS key material for encrypted volumes BEFORE creating anything.
        // The key lives only in Vault (+ in-flight memory) — never in our DB or logs.
        // Generate → store in Vault → verify, so we never end up with an encrypted
        // volume whose key we failed to persist.
        $keySecret = '';
        $vaultPath = null;
        if ($encrypted) {
            if ($format !== 'qcow2') {
                $this->error('encryption (LUKS) is only supported for qcow2 volumes', 400); return;
            }
            $keySecret = bin2hex(random_bytes(32));
            $safeHost  = preg_replace('/[^A-Za-z0-9._-]/', '_', $hostName);
            $safeName  = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
            $vaultPath = "stacksmith/volumes/$safeHost/$safeName";
            if (!VaultClient::instance()->write($vaultPath, ['key' => $keySecret])) {
                $this->error('failed to store encryption key in Vault — volume not created', 500); return;
            }
        }

        // Determine filesystem based on format
        $fs = match ($format) {
            'vhdx', 'vhd' => 'ntfs',
            default        => 'ext4',
        };

        // Record volume in DB immediately with 'creating' status
        db_run("INSERT INTO mc1_volumes (name, size_gb, filesystem, format, storage_path, thin_provisioned, encrypted, vault_path, host_name, status, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'creating', NOW(), NOW())",
            [$name, $sizeGb, $fs, $format, $path, $thin ? 1 : 0, $encrypted, $vaultPath, $hostName]
        );
        $volId = (int)ss_db()->lastInsertId();
        $volumeId = 'vol-' . str_pad($volId, 5, '0', STR_PAD_LEFT);

        // Create a task for the agent to pick up and execute
        // Note: the queued-task payload carries only the Vault path, NEVER the raw
        // key — a worker retrying this task must resolve the key from Vault itself.
        $taskPayload = json_encode([
            'volume_id'  => $volId,
            'name'       => $name,
            'size_gb'    => $sizeGb,
            'format'     => $format,
            'path'       => $path,
            'thin'       => $thin,
            'encrypted'  => (bool)$encrypted,
            'vault_path' => $vaultPath,
        ]);

        db_run("INSERT INTO scheduled_tasks (name, task_type, target_type, target_id, schedule_type, status, payload, created_at)
                VALUES (?, 'exec', 'host', ?, 'immediate', 'pending', ?, NOW())",
            ["Create volume $volumeId ($name)", $hostName, $taskPayload]
        );
        $taskId = (int)ss_db()->lastInsertId();

        // Try agent directly too — if it responds, great; if not, the task is queued
        if ((int)($host['agent_enabled'] ?? 0)) {
            $agentBody = [
                'name'      => $name,
                'size_gb'   => $sizeGb,
                'format'    => $format,
                'path'      => $path,
                'thin'      => $thin,
                'encrypted' => (bool)$encrypted,
            ];
            // Raw key is passed in-memory for the immediate call only — never stored.
            if ($encrypted) $agentBody['key_secret'] = $keySecret;
            $result = $this->agentPost($host, '/storage/create', $agentBody);

            if ($result && empty($result['error'])) {
                // Agent created it — update volume with real path
                db_run("UPDATE mc1_volumes SET storage_path = ?, status = 'available', updated_at = NOW() WHERE id = ?",
                    [$result['file_path'] ?? $result['filename'] ?? $path, $volId]);
                db_run("UPDATE scheduled_tasks SET status = 'completed', completed_at = NOW() WHERE id = ?", [$taskId]);
            }
            // If agent fails, volume stays 'creating' and task stays 'pending' for retry
        }

        $this->audit('create', 'volume', (string)$volId,
            "Created volume on $hostName: $name ({$sizeGb}GB, $format" . ($thin ? ', thin' : ', thick') . ") at $path");

        $this->ok([
            'id'         => $volId,
            'volume_id'  => $volumeId,
            'name'       => $name,
            'host'       => $hostName,
            'size_gb'    => $sizeGb,
            'format'     => $format,
            'task_id'    => $taskId,
        ]);
    }
}
