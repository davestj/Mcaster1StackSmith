<?php
/**
 * Mc1mApi — MC1M (Mcaster1 Machine Image) management
 * Endpoint: /api/mc1m/v1/
 *
 * JSON-only. No HTML. No XML. Content-Type: application/json.
 * MC1Ms are the StackSmith equivalent of cloud machine images.
 */
require_once __DIR__ . '/ApiBase.class.php';

class Mc1mApi extends ApiBase {

    protected function handle(): void {
        match ($this->action) {
            // Read
            'list'            => $this->listMc1ms(),
            'get'             => $this->getMc1m(),
            'catalog'         => $this->catalog(),

            // Write
            'create'          => $this->createFromVm(),
            'register'        => $this->registerImage(),
            'update'          => $this->updateMc1m(),
            'copy'            => $this->copyImage(),
            'encrypt'         => $this->encryptImage(),
            'deregister'      => $this->deregisterMc1m(),

            // Launch
            'launch'          => $this->launchFromMc1m(),

            default => $this->error('unknown action: ' . $this->action),
        };
    }

    // ── Read ──

    private function listMc1ms(): void {
        $rows = db_rows("SELECT *, CONCAT('mc1mi-', LPAD(id, 5, '0')) AS mc1m_id FROM kvm_templates ORDER BY os_family, name");
        $this->json(['mc1ms' => $rows, 'total' => count($rows)]);
    }

    private function getMc1m(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $row = db_row("SELECT *, CONCAT('mc1mi-', LPAD(id, 5, '0')) AS mc1m_id FROM kvm_templates WHERE id = ?", [$id]);
        if (!$row) { $this->error('MC1MI not found', 404); return; }
        $this->json($row);
    }

    private function catalog(): void {
        // Catalog = all MC1Ms grouped by OS family with metadata
        $rows = db_rows("SELECT *, CONCAT('mc1mi-', LPAD(id, 5, '0')) AS mc1m_id FROM kvm_templates ORDER BY os_family, os_version, name");
        $groups = [];
        foreach ($rows as $r) {
            $family = $r['os_family'] ?: 'other';
            $groups[$family][] = $r;
        }
        $this->json(['catalog' => $groups, 'total' => count($rows)]);
    }

    // ── Write ──

    private function createFromVm(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName   = $this->paramRequired('vm_name'); if (!$vmName) return;
        $mc1mName = $this->param('name', $vmName);
        $osFamily = $this->param('os_family', 'linux');
        $osVersion = $this->param('os_version', '');
        $user     = $this->param('default_user', 'dstjohn');
        $desc     = $this->param('description', '');

        // Detect VM specs from hypervisor
        $cpu = $this->paramInt('min_cpu', 2);
        $memMb = $this->paramInt('min_mem_mb', 4096);
        $diskGb = $this->paramInt('min_disk_gb', 40);

        // Check for duplicate
        $existing = db_row("SELECT id FROM kvm_templates WHERE name = ?", [$mc1mName]);
        if ($existing) {
            db_run("UPDATE kvm_templates SET os_family=?, os_version=?, min_cpu=?, min_mem_mb=?, min_disk_gb=?, default_user=? WHERE id=?",
                [$osFamily, $osVersion, $cpu, $memMb, $diskGb, $user, $existing['id']]);
            $id = $existing['id'];
        } else {
            db_run("INSERT INTO kvm_templates (name, os_family, os_version, min_cpu, min_mem_mb, min_disk_gb, default_user) VALUES (?, ?, ?, ?, ?, ?, ?)",
                [$mc1mName, $osFamily, $osVersion, $cpu, $memMb, $diskGb, $user]);
            $id = db_last_id();
        }

        $mc1mId = 'mc1mi-' . str_pad($id, 5, '0', STR_PAD_LEFT);
        $this->audit('mc1m.create', 'mc1m', $mc1mName, "from=$vmName host=$hostName mc1m_id=$mc1mId");
        $this->ok(['message' => "MC1M '$mc1mName' created", 'mc1m_id' => $mc1mId, 'id' => $id]);
    }

    /**
     * Register a baked golden image (Packer output) as an MC1M — the StackSmith
     * equivalent of `ec2 register-image`. Records the actual qcow2_path so the
     * image is launchable, unlike createFromVm() which only stored metadata.
     */
    private function registerImage(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $name  = $this->paramRequired('name'); if (!$name) return;
        $qcow2 = $this->paramRequired('qcow2_path'); if (!$qcow2) return;
        if (!is_file($qcow2)) { $this->error("image file not found on host: $qcow2", 400); return; }

        $osFamily  = $this->param('os_family', 'linux');
        $osVersion = $this->param('os_version', '');
        $user      = $this->param('default_user', 'mediacast1');
        $desc      = $this->param('description', '');
        $cpu       = $this->paramInt('min_cpu', 2);
        $memMb     = $this->paramInt('min_mem_mb', 2048);
        $diskGb    = $this->paramInt('min_disk_gb', 20);

        $existing = db_row("SELECT id FROM kvm_templates WHERE name = ?", [$name]);
        if ($existing) {
            db_run("UPDATE kvm_templates SET os_family=?, os_version=?, min_cpu=?, min_mem_mb=?, min_disk_gb=?, default_user=?, qcow2_path=?, description=? WHERE id=?",
                [$osFamily, $osVersion, $cpu, $memMb, $diskGb, $user, $qcow2, $desc, $existing['id']]);
            $id = $existing['id']; $verb = 'updated';
        } else {
            db_run("INSERT INTO kvm_templates (name, os_family, os_version, min_cpu, min_mem_mb, min_disk_gb, default_user, qcow2_path, description) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$name, $osFamily, $osVersion, $cpu, $memMb, $diskGb, $user, $qcow2, $desc]);
            $id = db_last_id(); $verb = 'registered';
        }
        $mc1mId = 'mc1mi-' . str_pad($id, 5, '0', STR_PAD_LEFT);
        $this->audit('mc1m.register', 'mc1m', $name, "qcow2=$qcow2 mc1m_id=$mc1mId");
        $this->ok(['message' => "MC1M '$name' $verb", 'mc1m_id' => $mc1mId, 'id' => $id]);
    }

    /** Copy an MC1MI — duplicates the qcow2 + registers a new catalog entry (like `ec2 copy-image`). */
    private function copyImage(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $t  = db_row("SELECT * FROM kvm_templates WHERE id = ?", [$id]);
        if (!$t) { $this->error('MC1MI not found', 404); return; }
        if (empty($t['qcow2_path']) || !is_file($t['qcow2_path'])) { $this->error('image has no qcow2 file to copy', 400); return; }
        $newName = $this->param('name', $t['name'] . '-copy');
        if (db_row("SELECT id FROM kvm_templates WHERE name = ?", [$newName])) { $this->error("an MC1MI named '$newName' already exists", 409); return; }
        $src = $t['qcow2_path'];
        $dst = dirname($src) . '/' . $newName . '.qcow2';
        $out = $this->exec("sudo /opt/stacksmith/bin/mc1mi-imageop.sh copy " . escapeshellarg($src) . " " . escapeshellarg($dst) . " 2>&1");
        if (!is_file($dst)) { $this->error('copy failed: ' . trim($out), 500); return; }
        db_run("INSERT INTO kvm_templates (name, os_family, os_version, min_cpu, min_mem_mb, min_disk_gb, default_user, qcow2_path, encrypted, description) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$newName, $t['os_family'], $t['os_version'], $t['min_cpu'], $t['min_mem_mb'], $t['min_disk_gb'], $t['default_user'], $dst, (int)($t['encrypted'] ?? 0), $t['description']]);
        $newId = db_last_id();
        $this->audit('mc1mi.copy', 'mc1m', $newName, "from={$t['name']}");
        $this->ok(['message' => "MC1MI copied to '$newName'", 'id' => $newId, 'mc1m_id' => 'mc1mi-' . str_pad($newId, 5, '0', STR_PAD_LEFT)]);
    }

    /** Encrypt an MC1MI — LUKS-encrypts the qcow2 with the KMS key and registers the encrypted image (like an encrypted AMI copy). */
    private function encryptImage(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $t  = db_row("SELECT * FROM kvm_templates WHERE id = ?", [$id]);
        if (!$t) { $this->error('MC1MI not found', 404); return; }
        if (empty($t['qcow2_path']) || !is_file($t['qcow2_path'])) { $this->error('image has no qcow2 file to encrypt', 400); return; }
        if (!empty($t['encrypted'])) { $this->error('image is already encrypted', 400); return; }
        $src = $t['qcow2_path'];
        $dst = preg_replace('/\.qcow2$/', '', $src) . '-luks.qcow2';
        $newName = $t['name'] . '-encrypted';
        if (db_row("SELECT id FROM kvm_templates WHERE name = ?", [$newName])) { $this->error('an encrypted copy is already registered', 409); return; }
        $out = $this->exec("sudo /opt/stacksmith/bin/mc1mi-imageop.sh encrypt " . escapeshellarg($src) . " " . escapeshellarg($dst) . " 2>&1");
        if (!is_file($dst)) { $this->error('encryption failed: ' . trim($out), 500); return; }
        db_run("INSERT INTO kvm_templates (name, os_family, os_version, min_cpu, min_mem_mb, min_disk_gb, default_user, qcow2_path, encrypted, description) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)",
            [$newName, $t['os_family'], $t['os_version'], $t['min_cpu'], $t['min_mem_mb'], $t['min_disk_gb'], $t['default_user'], $dst, 'LUKS-encrypted (KMS key: stacksmith-golden-luks) copy of ' . $t['name']]);
        $newId = db_last_id();
        $this->audit('mc1mi.encrypt', 'mc1m', $newName, "kms=stacksmith-golden-luks from={$t['name']}");
        $this->ok(['message' => "encrypted MC1MI created: '$newName'", 'id' => $newId, 'mc1m_id' => 'mc1mi-' . str_pad($newId, 5, '0', STR_PAD_LEFT), 'encrypted' => true]);
    }

    private function updateMc1m(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $fields = [];
        $params = [];
        foreach (['name', 'os_family', 'os_version', 'min_cpu', 'min_mem_mb', 'min_disk_gb', 'default_user', 'description'] as $f) {
            $val = $this->param($f);
            if ($val !== null) { $fields[] = "$f = ?"; $params[] = $val; }
        }
        if (!$fields) { $this->error('no fields to update'); return; }
        $params[] = $id;
        db_run("UPDATE kvm_templates SET " . implode(', ', $fields) . " WHERE id = ?", $params);
        $this->audit('mc1m.update', 'mc1m', (string)$id, '');
        $this->ok(['message' => 'MC1MI updated']);
    }

    private function deregisterMc1m(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $t = db_row("SELECT * FROM kvm_templates WHERE id = ?", [$id]);
        if (!$t) { $this->error('MC1MI not found', 404); return; }
        db_run("DELETE FROM kvm_templates WHERE id = ?", [$id]);
        $this->audit('mc1m.deregister', 'mc1m', $t['name'], '');
        $this->ok(['message' => "MC1MI '{$t['name']}' deregistered"]);
    }

    // ── Launch ──

    private function launchFromMc1m(): void {
        if (!$this->requirePost()) return;
        $mc1mId   = $this->paramRequired('mc1m_id'); if (!$mc1mId) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName   = $this->paramRequired('vm_name'); if (!$vmName) return;

        // Parse numeric ID from mc1m-00001 format or raw int
        $numId = preg_replace('/^mc1mi?-0*/', '', $mc1mId) ?: $mc1mId;
        $t = db_row("SELECT * FROM kvm_templates WHERE id = ?", [$numId]);
        if (!$t) { $this->error('MC1MI not found', 404); return; }

        $cpu    = $this->paramInt('cpu', $t['min_cpu'] ?? 4);
        $memGb  = $this->paramInt('mem_gb', (int)(($t['min_mem_mb'] ?? 4096) / 1024));
        $diskGb = $this->paramInt('disk_gb', $t['min_disk_gb'] ?? 40);

        // Delegate to VmsApi create-vm with template
        $result = $this->exec(
            "curl -sk -X POST 'https://127.0.0.1:9580/api/vms/v1/index.php?action=create-vm' "
            . "-d 'host=" . urlencode($hostName) . "&name=" . urlencode($vmName)
            . "&template=" . urlencode($t['name']) . "&cpu=$cpu&mem_gb=$memGb&disk_gb=$diskGb' "
            . "-H 'Cookie: " . ($_SERVER['HTTP_COOKIE'] ?? '') . "' 2>/dev/null"
        );

        $this->audit('mc1m.launch', 'vm', $vmName, "mc1m={$t['name']} host=$hostName cpu=$cpu mem=$memGb");
        $this->json(json_decode($result, true) ?: ['output' => $result]);
    }
}
