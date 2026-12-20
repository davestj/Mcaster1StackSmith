<?php
/**
 * VmsApi — Unified KVM + Hyper-V virtual machine management
 * Endpoint: /api/vms/v1/
 *
 * Global Hypervisors table — all hosts managed as one fleet.
 * Both platforms support cross-format disk import:
 *   KVM:     qcow2 (native), raw, vhd, vhdx, vmdk via qemu-img
 *   Hyper-V: vhd/vhdx (native), qcow2/vmdk via qemu-img convert
 */
require_once __DIR__ . '/ApiBase.class.php';

class VmsApi extends ApiBase {

    private const AGENT_PORT = 9590;

    /** Unified hypervisor fleet — KVM + Hyper-V */
    private array $hypervisors = [
        // ── KVM Hypervisors (agent deployed) ──
        ['name' => 'mc1desktop',   'ip' => '10.3.3.179', 'user' => 'dstjohn',       'type' => 'kvm',    'dns' => 'kvm-0.mcaster1.local',     'os' => 'Ubuntu 24.04',    'ram_gb' => 60, 'disk_tb' => 1.9, 'disk_formats' => ['qcow2','raw','vhd','vhdx','vmdk','vdi'], 'agent' => true],
        ['name' => 'mc1-kvm-1',    'ip' => '10.3.3.228', 'user' => 'dstjohn',       'type' => 'kvm',    'dns' => 'kvm-1.mcaster1.local',     'os' => 'Debian 13',       'ram_gb' => 62, 'disk_tb' => 1.8, 'disk_formats' => ['qcow2','raw','vhd','vhdx','vmdk','vdi'], 'agent' => true],
        ['name' => 'gitlocal',     'ip' => '10.3.3.16',  'user' => 'dstjohn',       'type' => 'kvm',    'dns' => 'kvm-2.mcaster1.local',     'os' => 'Debian 13',       'ram_gb' => 30, 'disk_tb' => 1.8, 'disk_formats' => ['qcow2','raw','vhd','vhdx','vmdk','vdi'], 'agent' => false],
        // ── Hyper-V Hypervisors (agent pending) ──
        ['name' => 'SPIRITWALKER', 'ip' => '10.3.3.229', 'user' => 'Administrator', 'type' => 'hyperv', 'dns' => 'hyperv-0.mcaster1.local',  'os' => 'Windows 11 Pro',  'ram_gb' => 64, 'disk_tb' => 0.9, 'disk_formats' => ['vhd','vhdx'], 'agent' => true],
        ['name' => 'GRRCORE',      'ip' => '10.5.5.41',  'user' => 'Administrator', 'type' => 'hyperv', 'dns' => 'hyperv-1.mcaster1.local',  'os' => 'Windows 10 Pro',  'ram_gb' => 32, 'disk_tb' => 0.9, 'disk_formats' => ['vhd','vhdx'], 'agent' => true],
        ['name' => 'CASTERCLUB',   'ip' => '10.3.2.152', 'user' => 'Administrator', 'type' => 'hyperv', 'dns' => 'hyperv-2.mcaster1.local',  'os' => 'Windows 11 Pro',  'ram_gb' => 64, 'disk_tb' => 1.9, 'disk_formats' => ['vhd','vhdx'], 'agent' => true],
    ];

    protected function handle(): void {
        match ($this->action) {
            // Read
            'hosts'           => $this->listHosts(),
            'vms'             => $this->listAllVms(),
            'vms-by-host'     => $this->listVmsByHost(),
            'vm-detail'       => $this->vmDetail(),
            'templates'       => $this->listTemplates(),
            'instance-sizes'  => $this->listInstanceSizes(),
            'host-resources'  => $this->hostResources(),

            // KVM Actions
            'kvm-start'       => $this->kvmAction('start'),
            'kvm-shutdown'    => $this->kvmAction('shutdown'),
            'kvm-destroy'     => $this->kvmAction('destroy'),
            'kvm-reboot'      => $this->kvmAction('reboot'),
            'kvm-suspend'     => $this->kvmAction('suspend'),
            'kvm-resume'      => $this->kvmAction('resume'),
            'kvm-snapshot'    => $this->kvmSnapshot(),
            'kvm-snapshots'   => $this->kvmListSnapshots(),
            'kvm-revert'      => $this->kvmRevertSnapshot(),
            'kvm-delete-snap' => $this->kvmDeleteSnapshot(),
            'kvm-clone'       => $this->kvmClone(),
            'kvm-resize'      => $this->kvmResize(),
            'kvm-vnc'         => $this->kvmVncPort(),
            'kvm-console-url' => $this->kvmConsoleUrl(),

            // Hyper-V Actions
            'hv-start'        => $this->hvAction('Start-VM'),
            'hv-stop'         => $this->hvAction('Stop-VM -Force'),
            'hv-restart'      => $this->hvAction('Restart-VM -Force'),
            'hv-suspend'      => $this->hvAction('Suspend-VM'),
            'hv-resume'       => $this->hvAction('Resume-VM'),
            'hv-checkpoint'   => $this->hvCheckpoint(),
            'hv-checkpoints'  => $this->hvListCheckpoints(),
            'hv-revert'       => $this->hvRevertCheckpoint(),
            'hv-resize'       => $this->hvResize(),

            // Create VM
            'create-vm'       => $this->createVm(),

            // Instance size CRUD
            'add-size'        => $this->addInstanceSize(),
            'update-size'     => $this->updateInstanceSize(),
            'delete-size'     => $this->deleteInstanceSize(),

            // Template management
            'delete-template' => $this->deleteTemplate(),
            'launch-from-template' => $this->launchFromTemplate(),
            'save-as-template'    => $this->saveAsTemplate(),

            // Snapshot destinations + export
            'snapshot-destinations' => $this->snapshotDestinations(),
            'snapshot-to-dest'      => $this->snapshotToDest(),
            'browse-remote-fs'      => $this->browseRemoteFs(),

            // Disk format conversion (cross-platform portability)
            'disk-formats'    => $this->listDiskFormats(),
            'disk-convert'    => $this->diskConvert(),

            default => $this->error('unknown action: ' . $this->action),
        };
    }

    // ── Agent REST client (preferred) ──

    private function agentToken(): string {
        static $token = null;
        if ($token === null) {
            $tokenFile = '/opt/stacksmith/agent-token';
            $token = file_exists($tokenFile) ? trim(file_get_contents($tokenFile)) : '';
            if (!$token) $token = $this->vault('stacksmith/agent', 'token');
        }
        return $token;
    }

    /**
     * Call the stacksmith-agent REST API on a hypervisor host.
     * Returns decoded JSON array on success, null on failure.
     */
    private function agentGet(array $host, string $path): ?array {
        if (empty($host['agent'])) return null;
        $scheme = $host['agent_scheme'] ?? 'https';
        $url = "$scheme://{$host['ip']}:" . self::AGENT_PORT . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['X-Agent-Token: ' . $this->agentToken()],
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || !$resp) return null;
        return json_decode($resp, true);
    }

    private function agentPost(array $host, string $path, array $body = []): ?array {
        if (empty($host['agent'])) return null;
        $scheme = $host['agent_scheme'] ?? 'https';
        $url = "$scheme://{$host['ip']}:" . self::AGENT_PORT . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_POSTFIELDS     => json_encode($body),
            CURLOPT_HTTPHEADER     => [
                'X-Agent-Token: ' . $this->agentToken(),
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!$resp) return null;
        return json_decode($resp, true);
    }

    // ── SSH helpers (fallback when agent unavailable) ──

    private function ssh(string $host, string $user, string $cmd): string {
        return $this->exec("ssh -o ConnectTimeout=10 -o StrictHostKeyChecking=no $user@$host " . escapeshellarg($cmd));
    }

    private function sshSudo(string $host, string $user, string $cmd): string {
        if ($host === '10.3.3.179') {
            return $this->exec("sudo " . $cmd);
        }
        $pass = $this->vault('stacksmith/ssh', 'sudo_password');
        return $this->exec("ssh -o ConnectTimeout=10 -o StrictHostKeyChecking=no $user@$host " . escapeshellarg("echo " . escapeshellarg($pass) . " | sudo -S " . $cmd));
    }

    private function findHost(string $name): ?array {
        foreach ($this->hypervisors as $h) {
            if ($h['name'] === $name || $h['dns'] === $name) return $h;
        }
        return null;
    }

    private function hostsByType(string $type): array {
        return array_filter($this->hypervisors, fn($h) => $h['type'] === $type);
    }

    // ── Read ──

    private function listHosts(): void {
        // Read from DB — instant response, agents push status updates
        $rows = db_rows("
            SELECT name, hostname, ip_address, ssh_user as user, hypervisor_type as type,
                   dns_alias as dns, os_name as os, mem_total_gb as ram_gb, disk_tb,
                   cpu_total, vm_count, status, last_ping, agent_enabled,
                   agent_port, agent_scheme,
                   CASE WHEN last_ping > DATE_SUB(NOW(), INTERVAL 2 MINUTE) THEN 'connected' ELSE 'stale' END as agent_status
            FROM kvm_hosts ORDER BY hypervisor_type, name
        ");
        $hosts = [];
        foreach ($rows as $r) {
            $hosts[] = [
                'name' => $r['name'],
                'ip' => $r['ip_address'],
                'user' => $r['user'],
                'type' => $r['type'],
                'dns' => $r['dns'] ?? '',
                'os' => $r['os'] ?? '',
                'ram_gb' => (float)$r['ram_gb'],
                'disk_tb' => (float)($r['disk_tb'] ?? 0),
                'disk_formats' => $r['type'] === 'kvm' ? ['qcow2','raw','vhd','vhdx','vmdk','vdi'] : ['vhd','vhdx'],
                'agent' => (bool)$r['agent_enabled'],
                'status' => $r['status'] ?? 'offline',
                'agent_status' => $r['agent_status'],
                'last_ping' => $r['last_ping'],
                'vm_count' => (int)$r['vm_count'],
            ];
        }
        $this->json(['hosts' => $hosts, 'total' => count($rows), 'source' => 'db']);
    }

    private function listAllVms(): void {
        // Read from DB (populated by agent push reports) — instant response
        $rows = db_rows("
            SELECT v.name, v.state, v.vcpu as cpu, ROUND(v.mem_mb/1024,1) as mem_gb,
                   v.ip_address, v.k8s_role, v.last_seen, v.agent_source,
                   h.name as host, h.dns_alias as host_dns, h.hypervisor_type as type
            FROM kvm_vms v
            JOIN kvm_hosts h ON v.host_id = h.id
            ORDER BY h.name, v.state DESC, v.name
        ");
        $vms = [];
        foreach ($rows as $r) {
            $vms[] = [
                'host' => $r['host'],
                'host_dns' => $r['host_dns'] ?? '',
                'type' => $r['type'],
                'name' => $r['name'],
                'state' => $r['state'],
                'cpu' => (int)$r['cpu'],
                'mem_gb' => (float)$r['mem_gb'],
                'ip_address' => $r['ip_address'],
                'k8s_role' => $r['k8s_role'],
                'last_seen' => $r['last_seen'],
            ];
        }
        $this->json(['vms' => $vms, 'total' => count($vms), 'source' => 'db']);
    }

    private function listVmsByHost(): void {
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $h = $this->findHost($hostName);
        if (!$h) { $this->error('host not found'); return; }

        $vms = [];
        if ($h['type'] === 'kvm') {
            $raw = $this->sshSudo($h['ip'], $h['user'], 'virsh list --all --title 2>/dev/null');
            foreach (explode("\n", $raw) as $line) {
                if (preg_match('/^\s*(\d+|-)\s+(\S+)\s+(running|shut off|paused|saved|crashed)\s*(.*)$/', $line, $m)) {
                    $info = $this->sshSudo($h['ip'], $h['user'], "virsh dominfo " . escapeshellarg($m[2]) . " 2>/dev/null");
                    $cpu = 0; $mem = 0;
                    if (preg_match('/CPU\(s\):\s+(\d+)/', $info, $cm)) $cpu = (int)$cm[1];
                    if (preg_match('/Max memory:\s+(\d+)/', $info, $mm)) $mem = round((int)$mm[1] / 1048576, 1);
                    $vms[] = ['name' => $m[2], 'state' => str_replace(' ', '', $m[3]), 'cpu' => $cpu, 'mem_gb' => $mem, 'type' => 'kvm'];
                }
            }
        } else {
            $raw = $this->ssh($h['ip'], $h['user'], 'powershell -ExecutionPolicy Bypass -File C:\\temp\\inventory.ps1');
            foreach (explode("\n", trim($raw)) as $line) {
                $parts = explode('|', $line);
                if (count($parts) >= 5) {
                    $vms[] = ['name' => $parts[0], 'state' => strtolower($parts[1]), 'cpu' => (int)$parts[2], 'mem_gb' => (float)$parts[3], 'uptime' => $parts[4], 'type' => 'hyperv'];
                }
            }
        }
        $this->json(['host' => $hostName, 'type' => $h['type'], 'vms' => $vms, 'total' => count($vms)]);
    }

    private function vmDetail(): void {
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }

        if ($h['type'] === 'kvm') {
            $info = $this->sshSudo($h['ip'], $h['user'], "virsh dominfo " . escapeshellarg($vmName) . " 2>/dev/null");
            $ifaces = $this->sshSudo($h['ip'], $h['user'], "virsh domifaddr " . escapeshellarg($vmName) . " --source agent 2>/dev/null || virsh domifaddr " . escapeshellarg($vmName) . " 2>/dev/null");
            $disks = $this->sshSudo($h['ip'], $h['user'], "virsh domblklist " . escapeshellarg($vmName) . " 2>/dev/null");
            $this->json(['name' => $vmName, 'host' => $hostName, 'type' => 'kvm', 'info' => $info, 'interfaces' => $ifaces, 'disks' => $disks]);
        } else {
            $info = $this->ssh($h['ip'], $h['user'], "powershell -Command \"Get-VM -Name " . escapeshellarg($vmName) . " | Select-Object * | ConvertTo-Json\"");
            $this->json(['name' => $vmName, 'host' => $hostName, 'type' => 'hyperv', 'info' => $info]);
        }
    }

    private function hostResources(): void {
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }

        // Try agent first
        $res = $this->agentGet($h, '/host/resources');
        if ($res) {
            $this->json(array_merge(['host' => $hostName, 'type' => $h['type'], 'source' => 'agent'], $res));
            return;
        }

        // Fallback to SSH
        if ($h['type'] === 'kvm') {
            $cpu = trim($this->ssh($h['ip'], $h['user'], 'nproc'));
            $mem = trim($this->ssh($h['ip'], $h['user'], "free -g | grep Mem | awk '{print \$2}'"));
            $disk = trim($this->ssh($h['ip'], $h['user'], "df -BG / | tail -1 | awk '{print \$2}'"));
            $vmCount = (int)trim($this->sshSudo($h['ip'], $h['user'], 'virsh list --all --name 2>/dev/null | grep -c .'));
            $this->json(['host' => $hostName, 'type' => 'kvm', 'source' => 'ssh', 'cpu_total' => (int)$cpu, 'mem_total_gb' => (int)$mem, 'disk_total' => $disk, 'vm_count' => $vmCount]);
        } else {
            $raw = $this->ssh($h['ip'], $h['user'], 'powershell -ExecutionPolicy Bypass -File C:\\temp\\healthcheck.ps1');
            $this->json(['host' => $hostName, 'type' => 'hyperv', 'source' => 'ssh', 'raw' => $raw]);
        }
    }

    private function listTemplates(): void {
        $this->json(db_rows("SELECT * FROM kvm_templates ORDER BY os_family, name"));
    }

    private function listInstanceSizes(): void {
        $this->json(db_rows("SELECT * FROM kvm_instance_sizes ORDER BY vcpu"));
    }

    // ── Instance Size CRUD ──

    private function addInstanceSize(): void {
        if (!$this->requirePost()) return;
        $name  = $this->paramRequired('name'); if (!$name) return;
        $label = $this->param('label', $name);
        $vcpu  = $this->paramInt('vcpu', 2);
        $memMb = $this->paramInt('mem_mb', 4096);
        $diskGb = $this->paramInt('disk_gb', 40);
        $rec   = $this->param('recommended_for', '');
        db_run("INSERT INTO kvm_instance_sizes (name, label, vcpu, mem_mb, disk_gb, recommended_for) VALUES (?, ?, ?, ?, ?, ?)",
            [$name, $label, $vcpu, $memMb, $diskGb, $rec]);
        $this->audit('vm.add_size', 'instance_size', $name, "vcpu=$vcpu mem=$memMb disk=$diskGb");
        $this->ok(['message' => 'Instance size added']);
    }

    private function updateInstanceSize(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $fields = [];
        $params = [];
        foreach (['name','label','vcpu','mem_mb','disk_gb','recommended_for'] as $f) {
            $val = $this->param($f);
            if ($val !== null) { $fields[] = "$f = ?"; $params[] = $val; }
        }
        if (!$fields) { $this->error('no fields to update'); return; }
        $params[] = $id;
        db_run("UPDATE kvm_instance_sizes SET " . implode(', ', $fields) . " WHERE id = ?", $params);
        $this->audit('vm.update_size', 'instance_size', (string)$id, implode(' ', $fields));
        $this->ok(['message' => 'Instance size updated']);
    }

    private function deleteInstanceSize(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        db_run("DELETE FROM kvm_instance_sizes WHERE id = ?", [$id]);
        $this->audit('vm.delete_size', 'instance_size', (string)$id, '');
        $this->ok(['message' => 'Instance size deleted']);
    }

    // ── Template Management ──

    private function deleteTemplate(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $t = db_row("SELECT * FROM kvm_templates WHERE id = ?", [$id]);
        if (!$t) { $this->error('template not found'); return; }
        db_run("DELETE FROM kvm_templates WHERE id = ?", [$id]);
        $this->audit('vm.delete_template', 'template', $t['name'], '');
        $this->ok(['message' => 'Template deleted']);
    }

    private function launchFromTemplate(): void {
        if (!$this->requirePost()) return;
        $templateId = $this->paramRequired('template_id'); if (!$templateId) return;
        $hostName   = $this->paramRequired('host'); if (!$hostName) return;
        $vmName     = $this->paramRequired('name'); if (!$vmName) return;

        $t = db_row("SELECT * FROM kvm_templates WHERE id = ?", [$templateId]);
        if (!$t) { $this->error('template not found'); return; }
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }

        $cpu    = $this->paramInt('cpu', $t['min_cpu'] ?? 4);
        $memGb  = $this->paramInt('mem_gb', (int)(($t['min_mem_mb'] ?? 4096) / 1024));
        $diskGb = $this->paramInt('disk_gb', $t['min_disk_gb'] ?? 40);

        if ($h['type'] === 'kvm') {
            $o = $this->sshSudo($h['ip'], $h['user'], "virt-clone --original " . escapeshellarg($t['name']) . " --name " . escapeshellarg($vmName) . " --auto-clone 2>&1");
            if ($cpu > 0) $this->sshSudo($h['ip'], $h['user'], "virsh setvcpus " . escapeshellarg($vmName) . " $cpu --config 2>&1");
            if ($memGb > 0) $this->sshSudo($h['ip'], $h['user'], "virsh setmaxmem " . escapeshellarg($vmName) . " " . ($memGb * 1024) . "M --config 2>&1");
            $this->audit('vm.launch_from_template', 'vm', $vmName, "template={$t['name']} host=$hostName cpu=$cpu mem=$memGb disk=$diskGb");
            $this->output($o);
        } else {
            $this->json(['status' => 'queued', 'message' => "Hyper-V launch from template: push the golden VHDX from $hostName and create VM via PowerShell.", 'template' => $t['name']]);
        }
    }

    // ── Save VM as Template ──

    private function saveAsTemplate(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName   = $this->paramRequired('name'); if (!$vmName) return;
        $tplName  = $this->param('template_name', $vmName);
        $osFamily = $this->param('os_family', 'linux');
        $osVersion = $this->param('os_version', '');
        $user     = $this->param('default_user', 'dstjohn');
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }

        // Get VM specs to populate template min requirements
        $cpu = 2; $memMb = 4096; $diskGb = 40;
        if ($h['type'] === 'kvm') {
            $info = $this->sshSudo($h['ip'], $h['user'], "virsh dominfo " . escapeshellarg($vmName) . " 2>/dev/null");
            if (preg_match('/CPU\(s\):\s+(\d+)/', $info, $m)) $cpu = (int)$m[1];
            if (preg_match('/Max memory:\s+(\d+)\s+KiB/', $info, $m)) $memMb = (int)round($m[1] / 1024);
        }

        // Check for duplicate
        $existing = db_row("SELECT id FROM kvm_templates WHERE name = ?", [$tplName]);
        if ($existing) {
            db_run("UPDATE kvm_templates SET os_family=?, os_version=?, min_cpu=?, min_mem_mb=?, min_disk_gb=?, default_user=? WHERE id=?",
                [$osFamily, $osVersion, $cpu, $memMb, $diskGb, $user, $existing['id']]);
        } else {
            db_run("INSERT INTO kvm_templates (name, os_family, os_version, min_cpu, min_mem_mb, min_disk_gb, default_user) VALUES (?, ?, ?, ?, ?, ?, ?)",
                [$tplName, $osFamily, $osVersion, $cpu, $memMb, $diskGb, $user]);
        }
        $this->audit('vm.save_template', 'template', $tplName, "from=$vmName host=$hostName");
        $this->ok(['message' => "Template '$tplName' saved", 'name' => $tplName]);
    }

    // ── Snapshot Destinations + Export ──

    private function snapshotDestinations(): void {
        $hostName = $this->param('host', '');
        $dests = [];

        // Local paths on hypervisor
        $dests[] = ['type' => 'local', 'label' => 'Hypervisor Local Storage', 'path' => '/var/lib/libvirt/snapshots/', 'icon' => 'disk'];

        // MC1OS/MinIO buckets
        $mcCmd = "mc ls myminio/ --json 2>/dev/null";
        $raw = $this->exec($mcCmd);
        if ($raw) {
            foreach (explode("\n", trim($raw)) as $line) {
                $obj = json_decode($line, true);
                if ($obj && ($obj['type'] ?? '') === 'folder') {
                    $bucket = rtrim($obj['key'] ?? '', '/');
                    $dests[] = ['type' => 's3', 'label' => "MC1OS: $bucket", 'bucket' => $bucket, 'icon' => 'cloud'];
                }
            }
        }
        // Fallback if mc not available
        if (!$raw) {
            $dests[] = ['type' => 's3', 'label' => 'MC1OS: vm-snapshots', 'bucket' => 'vm-snapshots', 'icon' => 'cloud'];
            $dests[] = ['type' => 's3', 'label' => 'MC1OS: backups', 'bucket' => 'backups', 'icon' => 'cloud'];
        }

        // Block devices
        if ($hostName) {
            $h = $this->findHost($hostName);
            if ($h && $h['type'] === 'kvm') {
                $blk = $this->ssh($h['ip'], $h['user'], "lsblk -J -o NAME,SIZE,TYPE,MOUNTPOINT 2>/dev/null");
                $blkData = json_decode($blk, true);
                if ($blkData && isset($blkData['blockdevices'])) {
                    foreach ($blkData['blockdevices'] as $dev) {
                        if (($dev['type'] ?? '') === 'disk' && ($dev['mountpoint'] ?? '') !== '/') {
                            $dests[] = ['type' => 'block', 'label' => 'Block: /dev/' . $dev['name'] . ' (' . ($dev['size'] ?? '') . ')', 'device' => '/dev/' . $dev['name'], 'icon' => 'hdd'];
                        }
                    }
                }
            }
        }

        // NFS/shared paths
        $dests[] = ['type' => 'nfs', 'label' => 'NFS: /mnt/nfs/backups', 'path' => '/mnt/nfs/backups/', 'icon' => 'network'];

        $this->json(['destinations' => $dests]);
    }

    private function snapshotToDest(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName   = $this->paramRequired('name'); if (!$vmName) return;
        $destType = $this->paramRequired('dest_type'); if (!$destType) return;
        $destPath = $this->param('dest_path', '');
        $snapName = $this->param('snapshot_name', 'snap-' . date('Ymd-His'));
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }

        if ($h['type'] === 'kvm') {
            // Take internal snapshot first
            $snapResult = $this->sshSudo($h['ip'], $h['user'], "virsh snapshot-create-as " . escapeshellarg($vmName) . " --name " . escapeshellarg($snapName) . " 2>&1");

            if ($destType === 's3') {
                // Export disk and upload to MC1OS
                $diskPath = trim($this->sshSudo($h['ip'], $h['user'], "virsh domblklist " . escapeshellarg($vmName) . " --details 2>/dev/null | awk '/disk/{print \$4}' | head -1"));
                if ($diskPath) {
                    $bucket = $destPath ?: 'vm-snapshots';
                    $s3Key = "$vmName/$snapName.qcow2";
                    $uploadCmd = "mc cp " . escapeshellarg($diskPath) . " myminio/" . escapeshellarg("$bucket/$s3Key") . " 2>&1";
                    $uploadResult = $this->sshSudo($h['ip'], $h['user'], $uploadCmd);
                    $this->audit('vm.snapshot_s3', 'vm', $vmName, "snap=$snapName bucket=$bucket key=$s3Key");
                    $this->ok(['message' => "Snapshot created and uploaded to MC1OS: $bucket/$s3Key", 'snapshot' => $snapName, 'upload' => $uploadResult]);
                    return;
                }
            } elseif ($destType === 'local' || $destType === 'nfs' || $destType === 'block') {
                // Copy disk image to destination
                $diskPath = trim($this->sshSudo($h['ip'], $h['user'], "virsh domblklist " . escapeshellarg($vmName) . " --details 2>/dev/null | awk '/disk/{print \$4}' | head -1"));
                if ($diskPath && $destPath) {
                    $target = rtrim($destPath, '/') . "/$vmName-$snapName.qcow2";
                    $copyCmd = "cp " . escapeshellarg($diskPath) . " " . escapeshellarg($target) . " 2>&1";
                    $copyResult = $this->sshSudo($h['ip'], $h['user'], $copyCmd);
                    $this->audit('vm.snapshot_export', 'vm', $vmName, "snap=$snapName dest=$target");
                    $this->ok(['message' => "Snapshot exported to $target", 'snapshot' => $snapName, 'copy' => $copyResult]);
                    return;
                }
            }

            $this->audit('vm.snapshot', 'vm', $vmName, "snap=$snapName");
            $this->output($snapResult);
        } elseif ($h['type'] === 'hyperv') {
            $o = $this->ssh($h['ip'], $h['user'], "powershell -Command \"Checkpoint-VM -Name " . escapeshellarg($vmName) . " -SnapshotName " . escapeshellarg($snapName) . "\"");
            if ($destType === 's3' && $destPath) {
                $this->ok(['message' => 'Hyper-V checkpoint created. MC1OS export requires manual VHDX copy.', 'snapshot' => $snapName]);
                return;
            }
            $this->audit('vm.hv.checkpoint', 'vm', $vmName, "snap=$snapName");
            $this->output($o ?: 'Checkpoint created');
        }
    }

    private function browseRemoteFs(): void {
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $path     = $this->param('path', '/');
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }

        // Try agent first
        $res = $this->agentGet($h, '/fs/browse?path=' . urlencode($path));
        if ($res !== null) {
            $this->json(['host' => $hostName, 'path' => $res['path'] ?? $path, 'entries' => $res['entries'] ?? []]);
            return;
        }

        // Fallback to SSH
        if ($h['type'] === 'kvm') {
            $raw = $this->ssh($h['ip'], $h['user'], "ls -la " . escapeshellarg($path) . " 2>/dev/null | head -50");
            $entries = [];
            foreach (explode("\n", $raw) as $line) {
                if (preg_match('/^([d\-l])[\w\-]+\s+\d+\s+\S+\s+\S+\s+(\d+)\s+\w+\s+\d+\s+[\d:]+\s+(.+)$/', $line, $m)) {
                    if ($m[3] === '.' || $m[3] === '..') continue;
                    $entries[] = ['name' => $m[3], 'type' => $m[1] === 'd' ? 'dir' : 'file', 'size' => (int)$m[2]];
                }
            }
            $this->json(['host' => $hostName, 'path' => $path, 'entries' => $entries]);
        } else {
            $raw = $this->ssh($h['ip'], $h['user'], "powershell -Command \"Get-ChildItem -Path " . escapeshellarg($path) . " | Select-Object Name,Length,PSIsContainer | ConvertTo-Json\"");
            $items = json_decode($raw, true) ?? [];
            if (!is_array($items)) $items = [$items];
            $entries = [];
            foreach ($items as $item) {
                $entries[] = ['name' => $item['Name'] ?? '', 'type' => ($item['PSIsContainer'] ?? false) ? 'dir' : 'file', 'size' => $item['Length'] ?? 0];
            }
            $this->json(['host' => $hostName, 'path' => $path, 'entries' => $entries]);
        }
    }

    // ── KVM Actions ──

    private function kvmAction(string $action): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $h = $this->findHost($hostName); if (!$h || $h['type'] !== 'kvm') { $this->error('KVM host not found'); return; }

        // Try agent first
        $res = $this->agentPost($h, "/vm/$vmName/$action");
        if ($res !== null) {
            $this->audit("vm.kvm.$action", 'vm', $vmName, "host=$hostName source=agent");
            $this->json($res);
            return;
        }

        // Fallback to SSH
        $o = $this->sshSudo($h['ip'], $h['user'], "virsh $action " . escapeshellarg($vmName) . " 2>&1");
        $this->audit("vm.kvm.$action", 'vm', $vmName, "host=$hostName source=ssh");
        $this->output($o);
    }

    private function kvmSnapshot(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $snapName = $this->param('snapshot_name', 'snap-' . date('Ymd-His'));
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $o = $this->sshSudo($h['ip'], $h['user'], "virsh snapshot-create-as " . escapeshellarg($vmName) . " --name " . escapeshellarg($snapName) . " 2>&1");
        $this->audit('vm.kvm.snapshot', 'vm', $vmName, "snap=$snapName host=$hostName");
        $this->output($o);
    }

    private function kvmListSnapshots(): void {
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $raw = $this->sshSudo($h['ip'], $h['user'], "virsh snapshot-list " . escapeshellarg($vmName) . " 2>/dev/null");
        $snaps = [];
        foreach (explode("\n", $raw) as $line) {
            if (preg_match('/^\s*(\S+)\s+(\d{4}-\d{2}-\d{2}.*?)\s+(running|shutoff|paused)/', $line, $m)) {
                $snaps[] = ['name' => $m[1], 'created' => trim($m[2]), 'state' => $m[3]];
            }
        }
        $this->json(['vm' => $vmName, 'host' => $hostName, 'snapshots' => $snaps, 'total' => count($snaps)]);
    }

    private function kvmRevertSnapshot(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $snapName = $this->paramRequired('snapshot_name'); if (!$snapName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $o = $this->sshSudo($h['ip'], $h['user'], "virsh snapshot-revert " . escapeshellarg($vmName) . " --snapshotname " . escapeshellarg($snapName) . " 2>&1");
        $this->audit('vm.kvm.revert', 'vm', $vmName, "snap=$snapName");
        $this->output($o);
    }

    private function kvmDeleteSnapshot(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $snapName = $this->paramRequired('snapshot_name'); if (!$snapName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $o = $this->sshSudo($h['ip'], $h['user'], "virsh snapshot-delete " . escapeshellarg($vmName) . " --snapshotname " . escapeshellarg($snapName) . " 2>&1");
        $this->audit('vm.kvm.delete_snap', 'vm', $vmName, "snap=$snapName");
        $this->output($o);
    }

    private function kvmClone(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $newName = $this->paramRequired('new_name'); if (!$newName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $o = $this->sshSudo($h['ip'], $h['user'], "virt-clone --original " . escapeshellarg($vmName) . " --name " . escapeshellarg($newName) . " --auto-clone 2>&1");
        $this->audit('vm.kvm.clone', 'vm', $vmName, "clone=$newName host=$hostName");
        $this->output($o);
    }

    private function kvmResize(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $cpu = $this->paramInt('cpu', 0);
        $mem = $this->paramInt('mem_mb', 0);
        $results = [];
        if ($cpu > 0) $results[] = $this->sshSudo($h['ip'], $h['user'], "virsh setvcpus " . escapeshellarg($vmName) . " $cpu --config 2>&1");
        if ($mem > 0) $results[] = $this->sshSudo($h['ip'], $h['user'], "virsh setmaxmem " . escapeshellarg($vmName) . " ${mem}M --config 2>&1");
        $this->audit('vm.kvm.resize', 'vm', $vmName, "cpu=$cpu mem=$mem");
        $this->output(implode("\n", $results));
    }

    private function kvmVncPort(): void {
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $raw = $this->sshSudo($h['ip'], $h['user'], "virsh vncdisplay " . escapeshellarg($vmName) . " 2>/dev/null");
        $this->json(['vm' => $vmName, 'host' => $hostName, 'vnc' => trim($raw)]);
    }

    private function kvmConsoleUrl(): void {
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $raw = $this->sshSudo($h['ip'], $h['user'], "virsh domdisplay " . escapeshellarg($vmName) . " 2>/dev/null");
        $this->json(['vm' => $vmName, 'host' => $hostName, 'display' => trim($raw)]);
    }

    // ── Hyper-V Actions ──

    private function hvAction(string $cmdlet): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $h = $this->findHost($hostName); if (!$h || $h['type'] !== 'hyperv') { $this->error('Hyper-V host not found'); return; }
        $o = $this->ssh($h['ip'], $h['user'], "powershell -Command \"$cmdlet -Name " . escapeshellarg($vmName) . "\"");
        $this->audit("vm.hv." . strtolower(explode('-', $cmdlet)[0]), 'vm', $vmName, "host=$hostName");
        $this->output($o ?: 'OK');
    }

    private function hvCheckpoint(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $snapName = $this->param('snapshot_name', 'snap-' . date('Ymd-His'));
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $o = $this->ssh($h['ip'], $h['user'], "powershell -Command \"Checkpoint-VM -Name " . escapeshellarg($vmName) . " -SnapshotName " . escapeshellarg($snapName) . "\"");
        $this->audit('vm.hv.checkpoint', 'vm', $vmName, "snap=$snapName");
        $this->output($o ?: 'Checkpoint created');
    }

    private function hvListCheckpoints(): void {
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $raw = $this->ssh($h['ip'], $h['user'], "powershell -Command \"Get-VMSnapshot -VMName " . escapeshellarg($vmName) . " | Select-Object Name,CreationTime | ConvertTo-Json\"");
        $this->json(['vm' => $vmName, 'host' => $hostName, 'checkpoints' => json_decode($raw, true) ?? []]);
    }

    private function hvRevertCheckpoint(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $snapName = $this->paramRequired('snapshot_name'); if (!$snapName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $o = $this->ssh($h['ip'], $h['user'], "powershell -Command \"Restore-VMSnapshot -VMName " . escapeshellarg($vmName) . " -Name " . escapeshellarg($snapName) . " -Confirm:\\\$false\"");
        $this->audit('vm.hv.revert', 'vm', $vmName, "snap=$snapName");
        $this->output($o ?: 'Reverted');
    }

    private function hvResize(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }
        $cpu = $this->paramInt('cpu', 0);
        $memGb = $this->paramInt('mem_gb', 0);
        $results = [];
        if ($cpu > 0) $results[] = $this->ssh($h['ip'], $h['user'], "powershell -Command \"Set-VMProcessor -VMName " . escapeshellarg($vmName) . " -Count $cpu\"");
        if ($memGb > 0) $results[] = $this->ssh($h['ip'], $h['user'], "powershell -Command \"Set-VMMemory -VMName " . escapeshellarg($vmName) . " -DynamicMemoryEnabled \\\$false -StartupBytes ${memGb}GB\"");
        $this->audit('vm.hv.resize', 'vm', $vmName, "cpu=$cpu mem=${memGb}GB");
        $this->output(implode("\n", array_filter($results)) ?: 'Resized');
    }

    // ── Create VM ──

    private function createVm(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $vmName = $this->paramRequired('name'); if (!$vmName) return;
        $template = $this->param('template', '');
        $cpu = $this->paramInt('cpu', 4);
        $memGb = $this->paramInt('mem_gb', 8);
        $diskGb = $this->paramInt('disk_gb', 80);

        // Resolve host from DB
        $host = db_row("SELECT * FROM kvm_hosts WHERE name = ?", [$hostName]);
        if (!$host) { $this->error('host not found'); return; }
        $hostType = $host['hypervisor_type'];

        $results = [];

        if ($hostType === 'hyperv') {
            // Hyper-V: create via PowerShell through agent /exec
            $vhdxPath = "C:\\Hyper-V\\$vmName\\$vmName.vhdx";
            $commands = [];

            if ($template) {
                // Clone from golden template
                $commands[] = "New-Item -ItemType Directory -Force -Path 'C:\\Hyper-V\\$vmName' | Out-Null";
                $commands[] = "Copy-Item '$template' '$vhdxPath' -Force";
                $commands[] = "Resize-VHD -Path '$vhdxPath' -SizeBytes {$diskGb}GB";
            } else {
                // New blank VM with new VHDX
                $commands[] = "New-Item -ItemType Directory -Force -Path 'C:\\Hyper-V\\$vmName' | Out-Null";
                $sizeBytes = $diskGb * 1073741824;
                $commands[] = "New-VHD -Path '$vhdxPath' -SizeBytes $sizeBytes -Dynamic | Out-Null";
            }
            $memBytes = $memGb * 1073741824;
            $commands[] = "New-VM -Name '$vmName' -MemoryStartupBytes $memBytes -VHDPath '$vhdxPath' -Generation 2 -SwitchName 'Ext_00' | Out-Null";
            $commands[] = "Set-VMProcessor -VMName '$vmName' -Count $cpu";
            $commands[] = "Set-VMFirmware -VMName '$vmName' -EnableSecureBoot Off";
            $commands[] = "Start-VM -Name '$vmName'";
            $commands[] = "Write-Host 'VM $vmName created and started'";

            $fullCmd = implode('; ', $commands);
            $result = $this->agentPost($this->findHostArray($hostName), "/exec", ['command' => $fullCmd]);
            $results[] = $result;

        } elseif ($hostType === 'kvm') {
            // KVM: clone or virt-install through agent /exec
            if ($template) {
                $cmd = "virt-clone --original " . escapeshellarg($template) . " --name " . escapeshellarg($vmName) . " --auto-clone 2>&1";
                $result = $this->agentPost($this->findHostArray($hostName), "/exec", ['command' => $cmd]);
                $results[] = $result;

                if ($cpu > 0) {
                    $this->agentPost($this->findHostArray($hostName), "/exec", ['command' => "virsh setvcpus " . escapeshellarg($vmName) . " $cpu --config 2>&1"]);
                }
                if ($memGb > 0) {
                    $this->agentPost($this->findHostArray($hostName), "/exec", ['command' => "virsh setmaxmem " . escapeshellarg($vmName) . " " . ($memGb * 1024) . "M --config 2>&1"]);
                }
                // Start it
                $this->agentPost($this->findHostArray($hostName), "/exec", ['command' => "virsh start " . escapeshellarg($vmName) . " 2>&1"]);
            } else {
                // Blank VM with virt-install
                $cmd = "virt-install --name " . escapeshellarg($vmName)
                    . " --ram " . ($memGb * 1024) . " --vcpus $cpu"
                    . " --disk path=/var/lib/libvirt/images/$vmName.qcow2,size=$diskGb,format=qcow2"
                    . " --os-variant debian12 --network bridge=br0"
                    . " --graphics vnc --noautoconsole --import 2>&1";
                $result = $this->agentPost($this->findHostArray($hostName), "/exec", ['command' => $cmd]);
                $results[] = $result;
            }
        }

        // Register VM in DB
        $hostId = $host['id'];
        $existing = db_row("SELECT id FROM kvm_vms WHERE host_id = ? AND name = ?", [$hostId, $vmName]);
        if (!$existing) {
            db_run("INSERT INTO kvm_vms (host_id, name, state, vcpu, mem_mb, disk_gb, last_seen, agent_source) VALUES (?, ?, 'running', ?, ?, ?, NOW(), ?)",
                [$hostId, $vmName, $cpu, $memGb * 1024, $diskGb, $hostName]);
        }

        $this->audit('vm.create', 'vm', $vmName, "host=$hostName template=$template cpu=$cpu mem=$memGb disk=$diskGb");

        $output = '';
        foreach ($results as $r) {
            if (is_array($r)) {
                $output .= ($r['stdout'] ?? '') . ($r['stderr'] ?? '');
            }
        }
        $this->ok(['message' => "VM '$vmName' created on $hostName", 'output' => trim($output), 'host' => $hostName, 'vm' => $vmName]);
    }

    private function findHostArray(string $name): array {
        foreach ($this->hypervisors as $h) {
            if ($h['name'] === $name) return $h;
        }
        // Fallback to DB
        $host = db_row("SELECT name, ip_address as ip, agent_enabled as agent FROM kvm_hosts WHERE name = ?", [$name]);
        return $host ? ['name' => $host['name'], 'ip' => $host['ip'], 'agent' => (bool)$host['agent']] : [];
    }

    // ── Cross-Platform Disk Format Conversion ──

    private function listDiskFormats(): void {
        $formats = [
            'qcow2' => ['name' => 'QEMU Copy-On-Write v2', 'native' => 'kvm',    'supports_snapshots' => true,  'sparse' => true],
            'vhd'   => ['name' => 'Virtual Hard Disk',      'native' => 'hyperv', 'supports_snapshots' => false, 'sparse' => false],
            'vhdx'  => ['name' => 'Virtual Hard Disk v2',   'native' => 'hyperv', 'supports_snapshots' => true,  'sparse' => true],
            'vmdk'  => ['name' => 'VMware Virtual Disk',    'native' => 'vmware', 'supports_snapshots' => false, 'sparse' => true],
            'raw'   => ['name' => 'Raw Disk Image',         'native' => 'any',      'supports_snapshots' => false, 'sparse' => false],
            'vdi'   => ['name' => 'VirtualBox Disk Image',  'native' => 'vbox',     'supports_snapshots' => true,  'sparse' => true],
        ];
        $conversions = [
            ['from' => 'vhdx',  'to' => 'qcow2', 'direction' => 'Hyper-V → KVM',       'tool' => 'qemu-img convert -f vhdx -O qcow2'],
            ['from' => 'qcow2', 'to' => 'vhdx',  'direction' => 'KVM → Hyper-V',       'tool' => 'qemu-img convert -f qcow2 -O vhdx'],
            ['from' => 'vhd',   'to' => 'qcow2', 'direction' => 'Hyper-V → KVM',       'tool' => 'qemu-img convert -f vpc -O qcow2'],
            ['from' => 'vmdk',  'to' => 'qcow2', 'direction' => 'VMware → KVM',        'tool' => 'qemu-img convert -f vmdk -O qcow2'],
            ['from' => 'vmdk',  'to' => 'vhdx',  'direction' => 'VMware → Hyper-V',    'tool' => 'qemu-img convert -f vmdk -O vhdx'],
            ['from' => 'qcow2', 'to' => 'vdi',   'direction' => 'KVM → VirtualBox',    'tool' => 'qemu-img convert -f qcow2 -O vdi'],
            ['from' => 'vdi',   'to' => 'qcow2', 'direction' => 'VirtualBox → KVM',    'tool' => 'qemu-img convert -f vdi -O qcow2'],
            ['from' => 'vhdx',  'to' => 'vdi',   'direction' => 'Hyper-V → VirtualBox', 'tool' => 'qemu-img convert -f vhdx -O vdi'],
            ['from' => 'vdi',   'to' => 'vhdx',  'direction' => 'VirtualBox → Hyper-V', 'tool' => 'qemu-img convert -f vdi -O vhdx'],
        ];
        $this->json(['formats' => $formats, 'conversions' => $conversions]);
    }

    private function diskConvert(): void {
        if (!$this->requirePost()) return;
        $hostName = $this->paramRequired('host'); if (!$hostName) return;
        $srcPath  = $this->paramRequired('src_path'); if (!$srcPath) return;
        $dstPath  = $this->paramRequired('dst_path'); if (!$dstPath) return;
        $srcFmt   = $this->paramRequired('src_format'); if (!$srcFmt) return;
        $dstFmt   = $this->paramRequired('dst_format'); if (!$dstFmt) return;
        $h = $this->findHost($hostName); if (!$h) { $this->error('host not found'); return; }

        $validFmts = ['qcow2', 'raw', 'vhd', 'vhdx', 'vmdk', 'vpc', 'vdi'];
        if (!in_array($srcFmt, $validFmts) || !in_array($dstFmt, $validFmts)) {
            $this->error('invalid format — supported: ' . implode(', ', $validFmts));
            return;
        }

        if ($h['type'] === 'kvm') {
            $cmd = "qemu-img convert -p -f " . escapeshellarg($srcFmt) . " -O " . escapeshellarg($dstFmt)
                 . " " . escapeshellarg($srcPath) . " " . escapeshellarg($dstPath) . " 2>&1";
            $o = $this->sshSudo($h['ip'], $h['user'], $cmd);
        } else {
            $this->error('disk conversion must run on a KVM host with qemu-img installed');
            return;
        }
        $this->audit('vm.disk_convert', 'disk', basename($srcPath), "from=$srcFmt to=$dstFmt host=$hostName");
        $this->output($o ?: 'Conversion complete');
    }
}
