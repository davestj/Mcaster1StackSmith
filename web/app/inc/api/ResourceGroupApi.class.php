<?php
/**
 * ResourceGroupApi — Azure-style resource group management
 * Endpoint: /api/resource-groups/v1/
 * JSON-only.
 */
require_once __DIR__ . '/ApiBase.class.php';

class ResourceGroupApi extends ApiBase {

    protected function handle(): void {
        match ($this->action) {
            'list'           => $this->listGroups(),
            'get'            => $this->getGroup(),
            'create'         => $this->createGroup(),
            'update'         => $this->updateGroup(),
            'delete'         => $this->deleteGroup(),
            'add-member'     => $this->addMember(),
            'remove-member'  => $this->removeMember(),
            'members'        => $this->listMembers(),
            'by-resource'    => $this->groupsByResource(),
            'config'         => $this->getConfig(),
            'set-config'     => $this->setConfig(),
            'agent-config'   => $this->agentConfig(),
            default          => $this->error('unknown action: ' . $this->action),
        };
    }

    private function listGroups(): void {
        $rows = db_rows("
            SELECT rg.*,
                (SELECT COUNT(*) FROM resource_group_members WHERE resource_group_id = rg.id) AS member_count
            FROM resource_groups rg
            ORDER BY rg.name
        ");
        $this->json(['groups' => $rows, 'total' => count($rows)]);
    }

    private function getGroup(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $group = db_row("SELECT * FROM resource_groups WHERE id = ?", [$id]);
        if (!$group) { $this->error('resource group not found', 404); return; }

        $members = db_rows("SELECT * FROM resource_group_members WHERE resource_group_id = ? ORDER BY resource_type, resource_name", [$id]);
        $configs = db_rows("SELECT config_key, config_value FROM agent_configs WHERE target_type = 'resource_group' AND target_id = ?", [$group['name']]);

        $group['members'] = $members;
        $group['config'] = [];
        foreach ($configs as $c) { $group['config'][$c['config_key']] = $c['config_value']; }

        $this->json($group);
    }

    private function createGroup(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $desc = $this->param('description', '');
        $color = $this->param('color', '#3b82f6');
        $tags = $this->param('tags', '');

        $existing = db_row("SELECT id FROM resource_groups WHERE name = ?", [$name]);
        if ($existing) { $this->error('resource group already exists', 409); return; }

        db_run("INSERT INTO resource_groups (name, description, color, tags) VALUES (?, ?, ?, ?)",
            [$name, $desc, $color, $tags ? json_encode($tags) : null]);
        $id = db_last_id();

        $this->audit('rg.create', 'resource_group', $name, '');
        $this->ok(['message' => "Resource group '$name' created", 'id' => $id]);
    }

    private function updateGroup(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $fields = [];
        $params = [];
        foreach (['name', 'description', 'color'] as $f) {
            $val = $this->param($f);
            if ($val !== null) { $fields[] = "$f = ?"; $params[] = $val; }
        }
        if (!$fields) { $this->error('no fields to update'); return; }
        $params[] = $id;
        db_run("UPDATE resource_groups SET " . implode(', ', $fields) . " WHERE id = ?", $params);
        $this->audit('rg.update', 'resource_group', (string)$id, '');
        $this->ok(['message' => 'Resource group updated']);
    }

    private function deleteGroup(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $group = db_row("SELECT name FROM resource_groups WHERE id = ?", [$id]);
        if (!$group) { $this->error('not found', 404); return; }
        db_run("DELETE FROM resource_group_members WHERE resource_group_id = ?", [$id]);
        db_run("DELETE FROM agent_configs WHERE target_type = 'resource_group' AND target_id = ?", [$group['name']]);
        db_run("DELETE FROM resource_groups WHERE id = ?", [$id]);
        $this->audit('rg.delete', 'resource_group', $group['name'], '');
        $this->ok(['message' => "Resource group '{$group['name']}' deleted"]);
    }

    private function addMember(): void {
        if (!$this->requirePost()) return;
        $rgId = $this->paramRequired('resource_group_id'); if (!$rgId) return;
        $type = $this->paramRequired('resource_type'); if (!$type) return;
        $resId = $this->paramRequired('resource_id'); if (!$resId) return;
        $resName = $this->param('resource_name', $resId);

        $existing = db_row("SELECT id FROM resource_group_members WHERE resource_group_id = ? AND resource_type = ? AND resource_id = ?",
            [$rgId, $type, $resId]);
        if ($existing) { $this->error('already a member', 409); return; }

        db_run("INSERT INTO resource_group_members (resource_group_id, resource_type, resource_id, resource_name) VALUES (?, ?, ?, ?)",
            [$rgId, $type, $resId, $resName]);
        $this->audit('rg.add_member', 'resource_group', (string)$rgId, "$type:$resId");
        $this->ok(['message' => "Added $type '$resName' to group"]);
    }

    private function removeMember(): void {
        if (!$this->requirePost()) return;
        $rgId = $this->paramRequired('resource_group_id'); if (!$rgId) return;
        $type = $this->paramRequired('resource_type'); if (!$type) return;
        $resId = $this->paramRequired('resource_id'); if (!$resId) return;

        db_run("DELETE FROM resource_group_members WHERE resource_group_id = ? AND resource_type = ? AND resource_id = ?",
            [$rgId, $type, $resId]);
        $this->audit('rg.remove_member', 'resource_group', (string)$rgId, "$type:$resId");
        $this->ok(['message' => 'Member removed']);
    }

    private function listMembers(): void {
        $rgId = $this->paramRequired('resource_group_id'); if (!$rgId) return;
        $members = db_rows("SELECT * FROM resource_group_members WHERE resource_group_id = ? ORDER BY resource_type, resource_name", [$rgId]);
        $this->json(['members' => $members, 'total' => count($members)]);
    }

    private function groupsByResource(): void {
        $resId = $this->paramRequired('resource_id'); if (!$resId) return;
        $groups = db_rows("
            SELECT rg.id, rg.name, rg.description, rg.color, m.resource_type, m.added_at
            FROM resource_group_members m
            JOIN resource_groups rg ON rg.id = m.resource_group_id
            WHERE m.resource_id = ?
            ORDER BY rg.name
        ", [$resId]);
        $this->json(['resource_id' => $resId, 'groups' => $groups, 'total' => count($groups)]);
    }

    private function getConfig(): void {
        $target = $this->paramRequired('target'); if (!$target) return;
        $type = $this->param('target_type', 'resource_group');
        $configs = db_rows("SELECT config_key, config_value FROM agent_configs WHERE target_type = ? AND target_id = ?", [$type, $target]);
        $result = [];
        foreach ($configs as $c) { $result[$c['config_key']] = $c['config_value']; }
        $this->json(['target' => $target, 'type' => $type, 'config' => $result]);
    }

    private function setConfig(): void {
        if (!$this->requirePost()) return;
        $target = $this->paramRequired('target'); if (!$target) return;
        $type = $this->param('target_type', 'resource_group');
        $key = $this->paramRequired('key'); if (!$key) return;
        $value = $this->paramRequired('value'); if (!$value) return;

        db_run("INSERT INTO agent_configs (target_type, target_id, config_key, config_value) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)", [$type, $target, $key, $value]);
        $this->audit('rg.set_config', 'agent_config', "$type:$target", "$key=$value");
        $this->ok(['message' => 'Config set']);
    }

    // Agent calls this on startup to get its assigned config
    private function agentConfig(): void {
        $hostName = $this->paramRequired('host'); if (!$hostName) return;

        // Get direct host configs
        $hostConfigs = db_rows("SELECT config_key, config_value FROM agent_configs WHERE target_type = 'host' AND target_id = ?", [$hostName]);

        // Get resource group configs (host inherits from its groups)
        $groupConfigs = db_rows("
            SELECT ac.config_key, ac.config_value, rg.name as group_name
            FROM resource_group_members m
            JOIN resource_groups rg ON rg.id = m.resource_group_id
            JOIN agent_configs ac ON ac.target_type = 'resource_group' AND ac.target_id = rg.name
            WHERE m.resource_id = ?
            ORDER BY rg.name
        ", [$hostName]);

        // Merge: host-level overrides group-level
        $config = [];
        foreach ($groupConfigs as $c) { $config[$c['config_key']] = $c['config_value']; }
        foreach ($hostConfigs as $c) { $config[$c['config_key']] = $c['config_value']; }

        // Get groups this host belongs to
        $groups = db_rows("
            SELECT rg.id, rg.name, rg.color
            FROM resource_group_members m
            JOIN resource_groups rg ON rg.id = m.resource_group_id
            WHERE m.resource_id = ?
        ", [$hostName]);

        $this->json([
            'host' => $hostName,
            'config' => $config,
            'groups' => $groups,
        ]);
    }
}
