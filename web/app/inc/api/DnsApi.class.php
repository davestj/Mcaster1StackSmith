<?php
/**
 * DnsApi — Full DNS Management (BIND + Samba AD)
 * Endpoint: /api/dns/v1/
 *
 * JSON-only. MC1 DNS capabilities:
 * Hosted zones, record sets, health checks, zone transfers, query logging.
 */
require_once __DIR__ . '/ApiBase.class.php';

class DnsApi extends ApiBase {

    private function tsig(): string { return $this->vault('stacksmith/dns', 'tsig_key', 'hmac-sha256:rndc-key:changeme'); }
    private function adUser(): string { return $this->vault('stacksmith/ad', 'username', 'Administrator'); }
    private function adPass(): string { return $this->vault('stacksmith/ad', 'password'); }

    protected function handle(): void {
        match ($this->action) {
            // Hosted Zones
            'zones'              => $this->listZones(),
            'zone-detail'        => $this->zoneDetail(),
            'create-zone'        => $this->createZone(),
            'delete-zone'        => $this->deleteZone(),

            // Record Sets
            'records'            => $this->listRecords(),
            'add-record'         => $this->addRecord(),
            'update-record'      => $this->updateRecord(),
            'delete-record'      => $this->deleteRecord(),
            'bulk-add'           => $this->bulkAddRecords(),

            // Query / Lookup
            'lookup'             => $this->lookup(),
            'dig'                => $this->advancedDig(),
            'reverse-lookup'     => $this->reverseLookup(),

            // Zone health
            'check-zone'         => $this->checkZone(),
            'zone-serial'        => $this->zoneSerial(),

            // Server status
            'server-status'      => $this->serverStatus(),
            'query-stats'        => $this->queryStats(),
            'flush-cache'        => $this->flushCache(),
            'reload'             => $this->reloadBind(),

            default => $this->error('unknown action: ' . $this->action),
        };
    }

    // ── Hosted Zones ──

    private function listZones(): void {
        // BIND zones
        // named-checkconf -l outputs: zone_name IN class type [file]
        $raw = $this->exec("sudo named-checkconf -l 2>/dev/null | grep -v '^localhost \\|^127\\.in-addr\\|^0\\.in-addr\\|^255\\.in-addr\\|parsing\\|^\\. '");
        $zones = [];
        foreach (explode("\n", trim($raw)) as $line) {
            if (preg_match('/^(\S+)\s+\S+\s+\S+\s+(\S+)/', $line, $m)) {
                $name = $m[1];
                $type = $m[2];
                $serial = trim($this->exec("dig @127.0.0.1 " . escapeshellarg($name) . " SOA +short 2>/dev/null | awk '{print \$3}'"));
                $recordCount = (int)trim($this->exec("dig @127.0.0.1 " . escapeshellarg($name) . " ANY +noall +answer 2>/dev/null | wc -l"));
                $zones[] = ['name' => $name, 'type' => $type, 'source' => 'bind', 'serial' => $serial, 'record_count' => $recordCount];
            }
        }

        // Samba AD zones
        $adRaw = $this->exec("sudo samba-tool dns zonelist 127.0.0.1 -U {$this->adUser()}%'{$this->adPass()}' --json 2>/dev/null");
        $adData = json_decode($adRaw ?: '[]', true);
        $adZones = [];
        if (is_array($adData)) {
            foreach ($adData as $z) {
                $name = $z['pszZoneName'] ?? '';
                if ($name) $adZones[] = ['name' => $name, 'type' => 'master', 'source' => 'ad', 'serial' => '', 'record_count' => 0];
            }
        }
        if (!$adZones) {
            $adZones[] = ['name' => 'bthlcorp.local', 'type' => 'master', 'source' => 'ad', 'serial' => '', 'record_count' => 0];
        }

        $this->json([
            'zones' => array_merge($zones, $adZones),
            'bind_zones' => $zones,
            'ad_zones' => $adZones,
            'total' => count($zones) + count($adZones),
            'collected_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function zoneDetail(): void {
        $zone = $this->paramRequired('zone'); if (!$zone) return;
        $soa = trim($this->exec("dig @127.0.0.1 " . escapeshellarg($zone) . " SOA +short 2>/dev/null"));
        $ns = trim($this->exec("dig @127.0.0.1 " . escapeshellarg($zone) . " NS +short 2>/dev/null"));
        $recordCount = (int)trim($this->exec("dig @127.0.0.1 " . escapeshellarg($zone) . " AXFR +noall +answer 2>/dev/null | wc -l"));
        $this->json([
            'zone' => $zone,
            'soa' => $soa,
            'nameservers' => array_filter(explode("\n", $ns)),
            'record_count' => $recordCount,
        ]);
    }

    private function createZone(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $zone = $this->paramRequired('zone'); if (!$zone) return;
        $type = $this->param('type', 'master');

        if ($this->param('source', 'bind') === 'ad') {
            $o = $this->exec("sudo samba-tool dns zonecreate 127.0.0.1 " . escapeshellarg($zone) . " -U {$this->adUser()}%'{$this->adPass()}' 2>&1");
        } else {
            // Create BIND zone file + config
            $zoneFile = "/var/cache/bind/db." . str_replace('.', '-', $zone);
            $serial = date('Ymd') . '01';
            $content = "\$TTL 86400\n@ IN SOA ns1.$zone. admin.$zone. ($serial 3600 900 604800 86400)\n@ IN NS ns1.$zone.\nns1 IN A 10.3.3.179\n";
            $this->exec("echo " . escapeshellarg($content) . " | sudo tee $zoneFile > /dev/null");
            $zoneConf = "zone \"$zone\" {\n    type $type;\n    file \"$zoneFile\";\n    allow-update { key rndc-key; };\n};\n";
            $this->exec("echo " . escapeshellarg($zoneConf) . " | sudo tee -a /etc/bind/named.conf.local > /dev/null");
            $o = $this->exec("sudo named-checkconf 2>&1 && sudo rndc reload 2>&1");
        }
        $this->audit('dns.create_zone', 'zone', $zone, "type=$type");
        $this->output($o ?: 'Zone created');
    }

    private function deleteZone(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $zone = $this->paramRequired('zone'); if (!$zone) return;

        if ($this->param('source', 'bind') === 'ad') {
            $o = $this->exec("sudo samba-tool dns zonedelete 127.0.0.1 " . escapeshellarg($zone) . " -U {$this->adUser()}%'{$this->adPass()}' 2>&1");
        } else {
            $o = $this->exec("sudo sed -i '/zone \"$zone\"/,/};/d' /etc/bind/named.conf.local 2>&1 && sudo rndc reload 2>&1");
        }
        $this->audit('dns.delete_zone', 'zone', $zone, '');
        $this->output($o ?: 'Zone deleted');
    }

    // ── Record Sets ──

    private function listRecords(): void {
        $zone = $this->paramRequired('zone'); if (!$zone) return;
        if (!preg_match('/^[a-zA-Z0-9._-]+$/', $zone)) { $this->error('invalid zone name'); return; }

        // Try AD first for known AD zones
        $isAd = in_array($zone, ['bthlcorp.local', '_msdcs.bthlcorp.local']);
        if ($isAd) {
            $raw = $this->exec("sudo samba-tool dns query 127.0.0.1 " . escapeshellarg($zone) . " @ ALL -U {$this->adUser()}%'{$this->adPass()}' 2>/dev/null");
            // Parse samba-tool output into structured records
            $records = [];
            $currentName = '';
            foreach (explode("\n", $raw) as $line) {
                if (preg_match('/^\s+Name=(\S+),/', $line, $m)) {
                    $currentName = $m[1];
                } elseif (preg_match('/^\s+(A|AAAA|CNAME|NS|MX|TXT|SRV|SOA|PTR)\s*:\s*(.+)/', $line, $m)) {
                    $records[] = ['name' => $currentName ?: '@', 'type' => $m[1], 'data' => trim($m[2]), 'ttl' => 900, 'source' => 'ad'];
                }
            }
            $this->json(['zone' => $zone, 'source' => 'ad', 'records' => $records, 'raw' => $raw, 'collected_at' => date('Y-m-d H:i:s')]);
            return;
        }

        // Parse zone file directly (AXFR not reliable with Samba DLZ)
        $records = [];
        {
            $zoneFile = "/etc/bind/zones/db.$zone";
            if (!file_exists($zoneFile)) $zoneFile = "/etc/bind/zones/db." . str_replace('.', '-', $zone);
            $content = @file_get_contents($zoneFile);
            if ($content) {
                $origin = $zone . '.';
                $ttl = 300;
                $lastName = '@';
                foreach (explode("\n", $content) as $line) {
                    $line = rtrim($line);
                    // Strip inline comments (but preserve TXT record content)
                    if (!str_contains($line, '"')) $line = preg_replace('/\s*;.*$/', '', $line);
                    $line = trim($line);
                    if ($line === '' || $line[0] === ';') continue;
                    if (preg_match('/^\$TTL\s+(\d+)/', $line, $m)) { $ttl = (int)$m[1]; continue; }
                    if (preg_match('/^\$ORIGIN\s+(\S+)/', $line, $m)) { $origin = $m[1]; continue; }
                    if ($line[0] === '$') continue;
                    // Skip SOA continuation lines (inside parentheses)
                    if (preg_match('/^\s*\d+\s*;/', $line) || $line === ')' || $line === '(') continue;

                    // Match: [name] [ttl] [IN] type data
                    if (preg_match('/^(\S+)?\s*(?:(\d+)\s+)?(?:IN\s+)?(A|AAAA|CNAME|MX|TXT|SRV|NS|PTR|SOA|CAA)\s+(.+)$/i', $line, $m)) {
                        $name = $m[1] ?: $lastName;
                        if ($m[1]) $lastName = $name;
                        $rtype = strtoupper($m[3]);
                        if ($rtype === 'SOA') continue; // Skip SOA records
                        $records[] = ['name' => $name, 'ttl' => (int)($m[2] ?: $ttl), 'type' => $rtype, 'data' => trim($m[4]), 'source' => 'bind-file'];
                    }
                }
            }
        }

        $this->json(['zone' => $zone, 'source' => 'bind', 'records' => $records, 'collected_at' => date('Y-m-d H:i:s')]);
    }

    private function addRecord(): void {
        if (!$this->requirePost()) return;
        $zone = $this->paramRequired('zone'); if (!$zone) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $type = strtoupper($this->param('type', 'A'));
        $data = $this->paramRequired('data'); if (!$data) return;
        $ttl = $this->paramInt('ttl', 300);

        $validTypes = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'NS', 'PTR', 'CAA'];
        if (!in_array($type, $validTypes)) { $this->error("invalid type: $type"); return; }

        $isAd = in_array($zone, ['bthlcorp.local', '_msdcs.bthlcorp.local']);
        if ($isAd) {
            $o = $this->exec("sudo samba-tool dns add 127.0.0.1 " . escapeshellarg($zone) . " " . escapeshellarg($name) . " $type " . escapeshellarg($data) . " -U {$this->adUser()}%'{$this->adPass()}' 2>&1");
        } else {
            $fqdn = str_contains($name, '.') ? $name : "$name.$zone";
            $nsupdate = "server 127.0.0.1\nzone $zone\nupdate add $fqdn $ttl $type $data\nsend\n";
            $o = $this->exec("printf " . escapeshellarg($nsupdate) . " | nsupdate -y '{$this->tsig()}' 2>&1");
            if (!$o) $o = 'OK';
        }
        $this->audit('dns.add', 'record', "$name.$zone", "$type $data ttl=$ttl");
        $this->output($o);
    }

    private function updateRecord(): void {
        if (!$this->requirePost()) return;
        $zone = $this->paramRequired('zone'); if (!$zone) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $type = strtoupper($this->param('type', 'A'));
        $oldData = $this->paramRequired('old_data'); if (!$oldData) return;
        $newData = $this->paramRequired('new_data'); if (!$newData) return;
        $ttl = $this->paramInt('ttl', 300);

        $isAd = in_array($zone, ['bthlcorp.local', '_msdcs.bthlcorp.local']);
        if ($isAd) {
            $this->exec("sudo samba-tool dns delete 127.0.0.1 " . escapeshellarg($zone) . " " . escapeshellarg($name) . " $type " . escapeshellarg($oldData) . " -U {$this->adUser()}%'{$this->adPass()}' 2>&1");
            $o = $this->exec("sudo samba-tool dns add 127.0.0.1 " . escapeshellarg($zone) . " " . escapeshellarg($name) . " $type " . escapeshellarg($newData) . " -U {$this->adUser()}%'{$this->adPass()}' 2>&1");
        } else {
            $fqdn = str_contains($name, '.') ? $name : "$name.$zone";
            $nsupdate = "server 127.0.0.1\nzone $zone\nupdate delete $fqdn $type $oldData\nupdate add $fqdn $ttl $type $newData\nsend\n";
            $o = $this->exec("printf " . escapeshellarg($nsupdate) . " | nsupdate -y '{$this->tsig()}' 2>&1");
            if (!$o) $o = 'OK';
        }
        $this->audit('dns.update', 'record', "$name.$zone", "$type $oldData -> $newData");
        $this->output($o);
    }

    private function deleteRecord(): void {
        if (!$this->requirePost()) return;
        $zone = $this->paramRequired('zone'); if (!$zone) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $type = strtoupper($this->param('type', 'A'));
        $data = $this->paramRequired('data'); if (!$data) return;

        $isAd = in_array($zone, ['bthlcorp.local', '_msdcs.bthlcorp.local']);
        if ($isAd) {
            $o = $this->exec("sudo samba-tool dns delete 127.0.0.1 " . escapeshellarg($zone) . " " . escapeshellarg($name) . " $type " . escapeshellarg($data) . " -U {$this->adUser()}%'{$this->adPass()}' 2>&1");
        } else {
            $fqdn = str_contains($name, '.') ? $name : "$name.$zone";
            $nsupdate = "server 127.0.0.1\nzone $zone\nupdate delete $fqdn $type $data\nsend\n";
            $o = $this->exec("printf " . escapeshellarg($nsupdate) . " | nsupdate -y '{$this->tsig()}' 2>&1");
            if (!$o) $o = 'OK';
        }
        $this->audit('dns.delete', 'record', "$name.$zone", "$type $data");
        $this->output($o);
    }

    private function bulkAddRecords(): void {
        if (!$this->requirePost()) return;
        $zone = $this->paramRequired('zone'); if (!$zone) return;
        $records = $this->param('records', []);
        if (!is_array($records) || empty($records)) { $this->error('records array required'); return; }

        $results = [];
        foreach ($records as $r) {
            $name = $r['name'] ?? ''; $type = strtoupper($r['type'] ?? 'A'); $data = $r['data'] ?? ''; $ttl = (int)($r['ttl'] ?? 300);
            if (!$name || !$data) continue;
            $fqdn = str_contains($name, '.') ? $name : "$name.$zone";
            $nsupdate = "server 127.0.0.1\nzone $zone\nupdate add $fqdn $ttl $type $data\nsend\n";
            $o = $this->exec("printf " . escapeshellarg($nsupdate) . " | nsupdate -y '{$this->tsig()}' 2>&1");
            $results[] = ['name' => $name, 'type' => $type, 'result' => $o ?: 'OK'];
        }
        $this->audit('dns.bulk_add', 'zone', $zone, count($results) . ' records');
        $this->json(['results' => $results, 'total' => count($results)]);
    }

    // ── Query / Lookup ──

    private function lookup(): void {
        $host = $this->paramRequired('host'); if (!$host) return;
        $a = trim($this->exec("dig @127.0.0.1 " . escapeshellarg($host) . " A +short 2>/dev/null"));
        $aaaa = trim($this->exec("dig @127.0.0.1 " . escapeshellarg($host) . " AAAA +short 2>/dev/null"));
        $cname = trim($this->exec("dig @127.0.0.1 " . escapeshellarg($host) . " CNAME +short 2>/dev/null"));
        $mx = trim($this->exec("dig @127.0.0.1 " . escapeshellarg($host) . " MX +short 2>/dev/null"));
        $ptr = '';
        if ($a && filter_var($a, FILTER_VALIDATE_IP)) {
            $ptr = trim($this->exec("dig @127.0.0.1 -x " . escapeshellarg($a) . " +short 2>/dev/null"));
        }
        $this->json(['host' => $host, 'a' => $a, 'aaaa' => $aaaa, 'cname' => $cname, 'mx' => $mx, 'ptr' => $ptr]);
    }

    private function advancedDig(): void {
        $host = $this->paramRequired('host'); if (!$host) return;
        $type = strtoupper($this->param('type', 'ANY'));
        $server = $this->param('server', '127.0.0.1');
        $raw = $this->exec("dig @" . escapeshellarg($server) . " " . escapeshellarg($host) . " $type +noall +answer +authority +additional 2>/dev/null");
        $this->json(['host' => $host, 'type' => $type, 'server' => $server, 'raw' => $raw]);
    }

    private function reverseLookup(): void {
        $ip = $this->paramRequired('ip'); if (!$ip) return;
        if (!filter_var($ip, FILTER_VALIDATE_IP)) { $this->error('invalid IP'); return; }
        $ptr = trim($this->exec("dig @127.0.0.1 -x " . escapeshellarg($ip) . " +short 2>/dev/null"));
        $this->json(['ip' => $ip, 'ptr' => $ptr ?: 'NXDOMAIN']);
    }

    // ── Zone Health ──

    private function checkZone(): void {
        $zone = $this->paramRequired('zone'); if (!$zone) return;
        $check = $this->exec("sudo named-checkzone " . escapeshellarg($zone) . " /var/cache/bind/db." . str_replace('.', '-', $zone) . " 2>&1");
        $this->json(['zone' => $zone, 'check' => $check, 'ok' => str_contains($check, 'OK')]);
    }

    private function zoneSerial(): void {
        $zone = $this->paramRequired('zone'); if (!$zone) return;
        $serial = trim($this->exec("dig @127.0.0.1 " . escapeshellarg($zone) . " SOA +short 2>/dev/null | awk '{print \$3}'"));
        $this->json(['zone' => $zone, 'serial' => $serial]);
    }

    // ── Server Status ──

    private function serverStatus(): void {
        $bindStatus = trim($this->exec("systemctl is-active named 2>/dev/null || systemctl is-active bind9 2>/dev/null"));
        $sambaStatus = trim($this->exec("systemctl is-active samba-ad-dc 2>/dev/null || systemctl is-active samba 2>/dev/null"));
        $bindVersion = trim($this->exec("named -v 2>/dev/null"));
        $rndc = $this->exec("sudo rndc status 2>/dev/null");
        $this->json([
            'bind' => ['status' => $bindStatus, 'version' => $bindVersion, 'rndc' => $rndc],
            'samba' => ['status' => $sambaStatus],
        ]);
    }

    private function queryStats(): void {
        $stats = $this->exec("sudo rndc stats 2>/dev/null && tail -30 /var/cache/bind/named.stats 2>/dev/null");
        $this->json(['stats' => $stats]);
    }

    private function flushCache(): void {
        if (!$this->requirePost()) return;
        $zone = $this->param('zone', '');
        if ($zone) {
            $o = $this->exec("sudo rndc flushname " . escapeshellarg($zone) . " 2>&1");
        } else {
            $o = $this->exec("sudo rndc flush 2>&1");
        }
        $this->audit('dns.flush', 'cache', $zone ?: 'all', '');
        $this->output($o ?: 'Cache flushed');
    }

    private function reloadBind(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $o = $this->exec("sudo rndc reload 2>&1");
        $this->audit('dns.reload', 'server', 'bind', '');
        $this->output($o ?: 'BIND reloaded');
    }
}
