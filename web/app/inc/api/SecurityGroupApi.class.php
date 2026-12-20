<?php
/**
 * SecurityGroupApi — MC1 Cloud security groups (firewalls per VM instance)
 * Endpoint: /api/security-groups/v1/
 *
 * JSON-only. No HTML. Content-Type: application/json.
 * Tables: security_groups, security_group_rules, instance_security_groups
 */
require_once __DIR__ . '/ApiBase.class.php';

class SecurityGroupApi extends ApiBase {

    protected function handle(): void {
        match ($this->action) {
            // Security Groups
            'list'        => $this->listGroups(),
            'get'         => $this->getGroup(),
            'create'      => $this->createGroup(),
            'delete'      => $this->deleteGroup(),

            // Rules
            'add-rule'    => $this->addRule(),
            'delete-rule' => $this->deleteRule(),

            // Instance attachment
            'attach'      => $this->attachToInstance(),
            'detach'      => $this->detachFromInstance(),
            'instances'   => $this->listInstances(),
            'by-instance' => $this->byInstance(),

            default => $this->error('unknown action: ' . $this->action),
        };
    }

    // ── Security Groups ──

    private function listGroups(): void {
        $rows = db_rows("
            SELECT sg.*,
                   (SELECT COUNT(*) FROM security_group_rules WHERE security_group_id = sg.id) AS rule_count,
                   (SELECT COUNT(*) FROM instance_security_groups WHERE security_group_id = sg.id) AS instance_count
            FROM security_groups sg
            ORDER BY sg.name
        ");
        $this->json(['groups' => $rows, 'total' => count($rows)]);
    }

    private function getGroup(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $group = db_row("SELECT * FROM security_groups WHERE id = ?", [$id]);
        if (!$group) { $this->error('security group not found', 404); return; }

        $rules = db_rows("SELECT * FROM security_group_rules WHERE security_group_id = ? ORDER BY direction, protocol, port_from", [$id]);
        $inbound  = array_values(array_filter($rules, fn($r) => $r['direction'] === 'inbound'));
        $outbound = array_values(array_filter($rules, fn($r) => $r['direction'] === 'outbound'));

        $instances = db_rows("
            SELECT isg.instance_name, isg.host_name, isg.created_at
            FROM instance_security_groups isg
            WHERE isg.security_group_id = ?
            ORDER BY isg.created_at DESC
        ", [$id]);

        $group['rules_inbound']  = $inbound;
        $group['rules_outbound'] = $outbound;
        $group['instances']      = $instances;
        $this->json($group);
    }

    private function createGroup(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $desc = $this->param('description', '');

        $existing = db_row("SELECT id FROM security_groups WHERE name = ?", [$name]);
        if ($existing) { $this->error('security group name already exists', 409); return; }

        db_run("INSERT INTO security_groups (name, description, created_at, updated_at) VALUES (?, ?, NOW(), NOW())", [$name, $desc]);
        $id = ss_db()->lastInsertId();

        $this->audit('create', 'security_group', (string)$id, "Created security group: $name");
        $this->ok(['id' => (int)$id, 'name' => $name]);
    }

    private function deleteGroup(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;

        $group = db_row("SELECT * FROM security_groups WHERE id = ?", [$id]);
        if (!$group) { $this->error('security group not found', 404); return; }

        $attached = db_scalar("SELECT COUNT(*) FROM instance_security_groups WHERE security_group_id = ?", [$id]);
        if ($attached > 0) { $this->error('cannot delete: group is attached to ' . $attached . ' instance(s)', 409); return; }

        db_run("DELETE FROM security_group_rules WHERE security_group_id = ?", [$id]);
        db_run("DELETE FROM security_groups WHERE id = ?", [$id]);

        $this->audit('delete', 'security_group', (string)$id, "Deleted security group: {$group['name']}");
        $this->ok(['deleted' => (int)$id]);
    }

    // ── Rules ──

    private function addRule(): void {
        if (!$this->requirePost()) return;
        $sgId      = $this->paramRequired('security_group_id'); if (!$sgId) return;
        $direction = $this->paramRequired('direction'); if (!$direction) return;
        $protocol  = $this->paramRequired('protocol'); if (!$protocol) return;

        if (!in_array($direction, ['inbound', 'outbound'], true)) {
            $this->error('direction must be inbound or outbound', 400); return;
        }
        $allowed = ['tcp', 'udp', 'icmp', 'all'];
        if (!in_array(strtolower($protocol), $allowed, true)) {
            $this->error('protocol must be one of: ' . implode(', ', $allowed), 400); return;
        }

        $group = db_row("SELECT id FROM security_groups WHERE id = ?", [$sgId]);
        if (!$group) { $this->error('security group not found', 404); return; }

        $portFrom = $this->paramInt('port_from', 0);
        $portTo   = $this->paramInt('port_to', 0);
        $cidr     = $this->param('cidr', '0.0.0.0/0');
        $desc     = $this->param('description', '');

        db_run("INSERT INTO security_group_rules (security_group_id, direction, protocol, port_from, port_to, cidr, description, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
            [$sgId, $direction, strtolower($protocol), $portFrom, $portTo, $cidr, $desc]
        );
        $ruleId = ss_db()->lastInsertId();

        db_run("UPDATE security_groups SET updated_at = NOW() WHERE id = ?", [$sgId]);

        $this->audit('add-rule', 'security_group', (string)$sgId, "$direction $protocol $portFrom-$portTo $cidr");
        $this->ok(['rule_id' => (int)$ruleId]);
    }

    private function deleteRule(): void {
        if (!$this->requirePost()) return;
        $ruleId = $this->paramRequired('rule_id'); if (!$ruleId) return;

        $rule = db_row("SELECT * FROM security_group_rules WHERE id = ?", [$ruleId]);
        if (!$rule) { $this->error('rule not found', 404); return; }

        db_run("DELETE FROM security_group_rules WHERE id = ?", [$ruleId]);
        db_run("UPDATE security_groups SET updated_at = NOW() WHERE id = ?", [$rule['security_group_id']]);

        $this->audit('delete-rule', 'security_group', (string)$rule['security_group_id'], "Deleted rule $ruleId");
        $this->ok(['deleted' => (int)$ruleId]);
    }

    // ── Instance Attachment ──

    private function attachToInstance(): void {
        if (!$this->requirePost()) return;
        $sgId     = $this->paramRequired('security_group_id'); if (!$sgId) return;
        $instName = $this->paramRequired('instance_name'); if (!$instName) return;
        $hostName = $this->param('host_name', '');

        $group = db_row("SELECT id FROM security_groups WHERE id = ?", [$sgId]);
        if (!$group) { $this->error('security group not found', 404); return; }

        $existing = db_row("SELECT id FROM instance_security_groups WHERE security_group_id = ? AND instance_name = ? AND host_name = ?", [$sgId, $instName, $hostName]);
        if ($existing) { $this->error('already attached', 409); return; }

        db_run("INSERT INTO instance_security_groups (security_group_id, instance_name, host_name) VALUES (?, ?, ?)", [$sgId, $instName, $hostName]);

        $this->audit('sg.attach', 'security_group', (string)$sgId, "instance=$instName host=$hostName");
        $this->ok(['attached' => true]);
    }

    private function detachFromInstance(): void {
        if (!$this->requirePost()) return;
        $sgId     = $this->paramRequired('security_group_id'); if (!$sgId) return;
        $instName = $this->paramRequired('instance_name'); if (!$instName) return;
        $hostName = $this->param('host_name', '');

        db_run("DELETE FROM instance_security_groups WHERE security_group_id = ? AND instance_name = ? AND host_name = ?", [$sgId, $instName, $hostName]);

        $this->audit('sg.detach', 'security_group', (string)$sgId, "instance=$instName host=$hostName");
        $this->ok(['detached' => true]);
    }

    private function listInstances(): void {
        $sgId = $this->paramRequired('security_group_id'); if (!$sgId) return;

        $group = db_row("SELECT id, name FROM security_groups WHERE id = ?", [$sgId]);
        if (!$group) { $this->error('security group not found', 404); return; }

        $instances = db_rows("
            SELECT instance_name, host_name, created_at
            FROM instance_security_groups
            WHERE security_group_id = ?
            ORDER BY created_at DESC
        ", [$sgId]);

        $this->json(['group' => $group['name'], 'instances' => $instances, 'total' => count($instances)]);
    }

    private function byInstance(): void {
        $instName = $this->paramRequired('instance_name'); if (!$instName) return;

        $groups = db_rows("
            SELECT sg.id, sg.name, sg.description, isg.created_at,
                   (SELECT COUNT(*) FROM security_group_rules WHERE security_group_id = sg.id) AS rule_count
            FROM instance_security_groups isg
            JOIN security_groups sg ON sg.id = isg.security_group_id
            WHERE isg.instance_name = ?
            ORDER BY sg.name
        ", [$instName]);

        $this->json(['instance_name' => $instName, 'groups' => $groups, 'total' => count($groups)]);
    }
}
