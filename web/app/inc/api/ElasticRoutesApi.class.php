<?php
/**
 * ElasticRoutesApi — MC1 VLAN networking + IP pool management
 * Endpoint: /api/elastic-routes/v1/
 * JSON-only.
 */
require_once __DIR__ . '/ApiBase.class.php';

class ElasticRoutesApi extends ApiBase {

    protected function handle(): void {
        match ($this->action) {
            // VNets
            'vnets'          => $this->listVnets(),
            'vnet'           => $this->getVnet(),
            'create-vnet'    => $this->createVnet(),
            'update-vnet'    => $this->updateVnet(),
            'delete-vnet'    => $this->deleteVnet(),

            // IP Allocations
            'allocations'    => $this->listAllocations(),
            'allocate'       => $this->allocateIP(),
            'release'        => $this->releaseIP(),
            'by-host'        => $this->allocationsByHost(),

            // Utilities
            'available-ips'  => $this->availableIPs(),
            'subnet-info'    => $this->subnetInfo(),

            default => $this->error('unknown action: ' . $this->action),
        };
    }

    private function listVnets(): void {
        $rows = db_rows("
            SELECT v.*,
                (SELECT COUNT(*) FROM mc1_ip_allocations WHERE vnet_id = v.id AND released_at IS NULL) AS allocated_ips,
                (SELECT COUNT(*) FROM mc1_ip_allocations WHERE vnet_id = v.id AND allocation_type = 'static' AND released_at IS NULL) AS static_ips,
                (SELECT COUNT(*) FROM mc1_ip_allocations WHERE vnet_id = v.id AND allocation_type = 'dhcp' AND released_at IS NULL) AS dhcp_ips
            FROM mc1_vnets v ORDER BY v.name
        ");
        $this->json(['vnets' => $rows, 'total' => count($rows)]);
    }

    private function getVnet(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $vnet = db_row("SELECT * FROM mc1_vnets WHERE id = ?", [$id]);
        if (!$vnet) { $this->error('vnet not found', 404); return; }
        $allocations = db_rows("SELECT * FROM mc1_ip_allocations WHERE vnet_id = ? AND released_at IS NULL ORDER BY INET_ATON(ip_address)", [$id]);
        $vnet['allocations'] = $allocations;
        $this->json($vnet);
    }

    private function createVnet(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $cidr = $this->paramRequired('cidr'); if (!$cidr) return;
        $vlanId = $this->param('vlan_id');
        $gateway = $this->param('gateway', '');
        $dns = $this->param('dns_servers', '10.3.3.179');
        $bridge = $this->param('bridge_name', '');
        $dhcp = $this->param('dhcp_enabled', 1);
        $dhcpStart = $this->param('dhcp_start', '');
        $dhcpEnd = $this->param('dhcp_end', '');
        $desc = $this->param('description', '');

        db_run("INSERT INTO mc1_vnets (name, description, vlan_id, cidr, gateway, dns_servers, bridge_name, dhcp_enabled, dhcp_start, dhcp_end) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$name, $desc, $vlanId, $cidr, $gateway, $dns, $bridge, $dhcp, $dhcpStart, $dhcpEnd]);
        $this->audit('vnet.create', 'vnet', $name, "cidr=$cidr");
        $this->ok(['message' => "VNet '$name' created", 'id' => db_last_id()]);
    }

    private function updateVnet(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $fields = []; $params = [];
        foreach (['name','description','vlan_id','cidr','gateway','dns_servers','bridge_name','dhcp_enabled','dhcp_start','dhcp_end','status'] as $f) {
            $val = $this->param($f);
            if ($val !== null) { $fields[] = "$f = ?"; $params[] = $val; }
        }
        if (!$fields) { $this->error('no fields'); return; }
        $params[] = $id;
        db_run("UPDATE mc1_vnets SET " . implode(', ', $fields) . " WHERE id = ?", $params);
        $this->ok(['message' => 'VNet updated']);
    }

    private function deleteVnet(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        db_run("DELETE FROM mc1_ip_allocations WHERE vnet_id = ?", [$id]);
        db_run("DELETE FROM mc1_vnets WHERE id = ?", [$id]);
        $this->ok(['message' => 'VNet deleted']);
    }

    private function listAllocations(): void {
        $vnetId = $this->param('vnet_id', '');
        $where = $vnetId ? "WHERE a.vnet_id = ? AND a.released_at IS NULL" : "WHERE a.released_at IS NULL";
        $params = $vnetId ? [$vnetId] : [];
        $rows = db_rows("
            SELECT a.*, v.name as vnet_name, v.cidr as vnet_cidr
            FROM mc1_ip_allocations a
            JOIN mc1_vnets v ON v.id = a.vnet_id
            $where ORDER BY v.name, INET_ATON(a.ip_address)
        ", $params);
        $this->json(['allocations' => $rows, 'total' => count($rows)]);
    }

    private function allocateIP(): void {
        if (!$this->requirePost()) return;
        $vnetId = $this->paramRequired('vnet_id'); if (!$vnetId) return;
        $ip = $this->paramRequired('ip_address'); if (!$ip) return;
        $type = $this->param('allocation_type', 'static');
        $assignedTo = $this->param('assigned_to', '');
        $assignedType = $this->param('assigned_type', 'manual');
        $mac = $this->param('mac_address', '');
        $hostname = $this->param('hostname', '');
        $notes = $this->param('notes', '');

        $existing = db_row("SELECT id FROM mc1_ip_allocations WHERE vnet_id = ? AND ip_address = ? AND released_at IS NULL", [$vnetId, $ip]);
        if ($existing) { $this->error("IP $ip already allocated", 409); return; }

        db_run("INSERT INTO mc1_ip_allocations (vnet_id, ip_address, allocation_type, assigned_to, assigned_type, mac_address, hostname, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [$vnetId, $ip, $type, $assignedTo, $assignedType, $mac, $hostname, $notes]);
        $this->audit('vnet.allocate', 'ip', $ip, "vnet=$vnetId to=$assignedTo");
        $this->ok(['message' => "IP $ip allocated"]);
    }

    private function releaseIP(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        db_run("UPDATE mc1_ip_allocations SET released_at = NOW() WHERE id = ?", [$id]);
        $this->ok(['message' => 'IP released']);
    }

    private function allocationsByHost(): void {
        $host = $this->paramRequired('host'); if (!$host) return;
        $rows = db_rows("
            SELECT a.*, v.name as vnet_name, v.cidr as vnet_cidr
            FROM mc1_ip_allocations a
            JOIN mc1_vnets v ON v.id = a.vnet_id
            WHERE a.assigned_to = ? AND a.released_at IS NULL
        ", [$host]);
        $this->json(['host' => $host, 'allocations' => $rows, 'total' => count($rows)]);
    }

    private function availableIPs(): void {
        $vnetId = $this->paramRequired('vnet_id'); if (!$vnetId) return;
        $vnet = db_row("SELECT * FROM mc1_vnets WHERE id = ?", [$vnetId]);
        if (!$vnet) { $this->error('vnet not found', 404); return; }

        $allocated = db_rows("SELECT ip_address FROM mc1_ip_allocations WHERE vnet_id = ? AND released_at IS NULL", [$vnetId]);
        $usedIPs = array_column($allocated, 'ip_address');

        // Parse CIDR and generate available IPs (limited to first 50)
        $parts = explode('/', $vnet['cidr']);
        $baseIP = ip2long($parts[0]);
        $mask = (int)($parts[1] ?? 24);
        $total = pow(2, 32 - $mask);
        $available = [];
        for ($i = 2; $i < min($total - 1, 255); $i++) {
            $ip = long2ip($baseIP + $i);
            if (!in_array($ip, $usedIPs)) {
                $available[] = $ip;
                if (count($available) >= 50) break;
            }
        }
        $this->json(['vnet' => $vnet['name'], 'available' => $available, 'total_available' => count($available)]);
    }

    private function subnetInfo(): void {
        $cidr = $this->paramRequired('cidr'); if (!$cidr) return;
        $parts = explode('/', $cidr);
        $baseIP = ip2long($parts[0]);
        $mask = (int)($parts[1] ?? 24);
        $total = pow(2, 32 - $mask);
        $this->json([
            'cidr' => $cidr,
            'network' => long2ip($baseIP),
            'broadcast' => long2ip($baseIP + $total - 1),
            'netmask' => long2ip(-1 << (32 - $mask)),
            'total_hosts' => $total - 2,
            'prefix' => $mask,
        ]);
    }
}
