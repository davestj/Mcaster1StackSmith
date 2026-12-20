<?php
/**
 * Infrastructure hosts helper — reads from infrastructure_hosts table.
 * Replaces all hardcoded IP/hostname arrays across StackSmith.
 */

function infraHosts(string $zone = '', string $type = ''): array {
    $sql = "SELECT * FROM infrastructure_hosts WHERE is_active = 1";
    $params = [];
    if ($zone) { $sql .= " AND zone = ?"; $params[] = $zone; }
    if ($type) { $sql .= " AND host_type = ?"; $params[] = $type; }
    $sql .= " ORDER BY name";
    return db_rows($sql, $params) ?: [];
}

function infraHostByIp(string $ip): ?array {
    return db_row("SELECT * FROM infrastructure_hosts WHERE ip = ? AND is_active = 1", [$ip]);
}

function infraHostById(int $id): ?array {
    return db_row("SELECT * FROM infrastructure_hosts WHERE id = ?", [$id]);
}

function infraSetting(string $key, string $default = ''): string {
    return db_scalar("SELECT setting_value FROM settings WHERE setting_key = ?", [$key]) ?: $default;
}
