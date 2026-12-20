<?php
/**
 * /api/containers/v1/compose — Compose stack management
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/config.php';
require_once __DIR__ . '/../../../app/inc/traits.db.class.php';
require_once __DIR__ . '/../../../app/inc/auth.php';

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$user = ss_current_user();
if (!$user) { http_response_code(401); echo json_encode(['error' => 'unauthorized']); return; }

$input = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $input['action'] ?? $_GET['action'] ?? '';

switch ($action) {
    case 'save':
        $name = trim($input['name'] ?? '');
        $yaml = trim($input['yaml_content'] ?? '');
        if (!$name || !$yaml) { echo json_encode(['error' => 'name and yaml_content required']); return; }
        db_exec("INSERT INTO compose_stacks (name, host_id, yaml_content, status) VALUES (?, 1, ?, 'unknown')", [$name, $yaml]);
        echo json_encode(['ok' => true, 'message' => 'Stack saved']);
        return;

    case 'get':
        $id = (int)($input['id'] ?? $_GET['id'] ?? 0);
        $row = db_row("SELECT * FROM compose_stacks WHERE id = ?", [$id]);
        if (!$row) { http_response_code(404); echo json_encode(['error' => 'not found']); return; }
        echo json_encode(['ok' => true, 'name' => $row['name'], 'yaml_content' => $row['yaml_content'], 'status' => $row['status']]);
        return;

    case 'list':
        $rows = db_rows("SELECT id, name, status, created_at FROM compose_stacks ORDER BY name");
        echo json_encode(['stacks' => $rows, 'total' => count($rows)]);
        return;

    case 'delete':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error' => 'POST required']); return; }
        $id = (int)($input['id'] ?? 0);
        db_exec("DELETE FROM compose_stacks WHERE id = ?", [$id]);
        echo json_encode(['ok' => true, 'message' => 'Stack deleted']);
        return;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'unknown action: ' . $action]);
}
