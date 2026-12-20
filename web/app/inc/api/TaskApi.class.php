<?php
/**
 * TaskApi — Event Scheduler & Task Manager
 * Endpoint: /api/tasks/v1/
 * JSON-only. Dispatches commands to agents, tracks results.
 */
require_once __DIR__ . '/ApiBase.class.php';

class TaskApi extends ApiBase {

    private const AGENT_PORT = 9590;

    protected function handle(): void {
        match ($this->action) {
            'list'           => $this->listTasks(),
            'get'            => $this->getTask(),
            'create'         => $this->createTask(),
            'cancel'         => $this->cancelTask(),
            'results'        => $this->getResults(),
            'run-now'        => $this->runNow(),
            'pending'        => $this->pendingForHost(),
            default          => $this->error('unknown action: ' . $this->action),
        };
    }

    private function listTasks(): void {
        $status = $this->param('status', '');
        $where = $status ? "WHERE status = ?" : "";
        $params = $status ? [$status] : [];
        $rows = db_rows("SELECT * FROM scheduled_tasks $where ORDER BY created_at DESC LIMIT 100", $params);
        $this->json(['tasks' => $rows, 'total' => count($rows)]);
    }

    private function getTask(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $task = db_row("SELECT * FROM scheduled_tasks WHERE id = ?", [$id]);
        if (!$task) { $this->error('task not found', 404); return; }
        $results = db_rows("SELECT * FROM task_results WHERE task_id = ? ORDER BY executed_at", [$id]);
        $task['results'] = $results;
        $this->json($task);
    }

    private function createTask(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $taskType = $this->param('task_type', 'exec');
        $targetType = $this->param('target_type', 'host');
        $targetId = $this->paramRequired('target_id'); if (!$targetId) return;
        $payload = $this->param('payload', '{}');
        $scheduleType = $this->param('schedule_type', 'immediate');
        $cronExpr = $this->param('cron_expression', '');
        $scheduledAt = $this->param('scheduled_at', '');

        if (is_array($payload)) $payload = json_encode($payload);

        db_run("INSERT INTO scheduled_tasks (name, task_type, target_type, target_id, payload, schedule_type, cron_expression, scheduled_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$name, $taskType, $targetType, $targetId, $payload, $scheduleType, $cronExpr ?: null, $scheduledAt ?: null, $this->user['id'] ?? 0]);
        $taskId = db_last_id();

        // If immediate, execute right away
        if ($scheduleType === 'immediate') {
            $this->executeTask($taskId);
        }

        $this->audit('task.create', 'task', (string)$taskId, "$taskType on $targetType:$targetId");
        $task = db_row("SELECT * FROM scheduled_tasks WHERE id = ?", [$taskId]);
        $results = db_rows("SELECT * FROM task_results WHERE task_id = ?", [$taskId]);
        $task['results'] = $results;
        $this->json($task);
    }

    private function cancelTask(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        db_run("UPDATE scheduled_tasks SET status = 'cancelled' WHERE id = ? AND status = 'pending'", [$id]);
        $this->ok(['message' => 'Task cancelled']);
    }

    private function getResults(): void {
        $taskId = $this->paramRequired('task_id'); if (!$taskId) return;
        $results = db_rows("SELECT * FROM task_results WHERE task_id = ? ORDER BY executed_at", [$taskId]);
        $this->json(['results' => $results, 'total' => count($results)]);
    }

    private function runNow(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $this->executeTask((int)$id);
        $task = db_row("SELECT * FROM scheduled_tasks WHERE id = ?", [$id]);
        $results = db_rows("SELECT * FROM task_results WHERE task_id = ?", [$id]);
        $task['results'] = $results;
        $this->json($task);
    }

    private function pendingForHost(): void {
        $host = $this->paramRequired('host'); if (!$host) return;
        $tasks = db_rows("
            SELECT * FROM scheduled_tasks
            WHERE status = 'pending'
            AND ((target_type = 'host' AND target_id = ?)
                 OR target_type = 'all')
            ORDER BY created_at
        ", [$host]);
        $this->json(['tasks' => $tasks, 'total' => count($tasks)]);
    }

    // --- Execution engine ---

    private function executeTask(int $taskId): void {
        $task = db_row("SELECT * FROM scheduled_tasks WHERE id = ?", [$taskId]);
        if (!$task) return;

        db_run("UPDATE scheduled_tasks SET status = 'running', started_at = NOW() WHERE id = ?", [$taskId]);

        $hosts = $this->resolveTargetHosts($task['target_type'], $task['target_id']);
        $payload = json_decode($task['payload'], true) ?? [];
        $allSuccess = true;

        foreach ($hosts as $host) {
            $result = $this->executeOnHost($host, $task['task_type'], $payload);

            db_run("INSERT INTO task_results (task_id, host_name, exit_code, stdout, stderr, duration_ms) VALUES (?, ?, ?, ?, ?, ?)",
                [$taskId, $host['name'], $result['exit_code'] ?? -1, $result['stdout'] ?? '', $result['stderr'] ?? '', $result['duration_ms'] ?? 0]);

            if (($result['exit_code'] ?? -1) !== 0) $allSuccess = false;
        }

        $finalStatus = $allSuccess ? 'completed' : 'failed';
        db_run("UPDATE scheduled_tasks SET status = ?, completed_at = NOW() WHERE id = ?", [$finalStatus, $taskId]);
    }

    private function resolveTargetHosts(string $targetType, string $targetId): array {
        switch ($targetType) {
            case 'host':
                $host = db_row("SELECT name, ip_address, agent_enabled FROM kvm_hosts WHERE name = ?", [$targetId]);
                return $host ? [['name' => $host['name'], 'ip' => $host['ip_address'], 'agent' => $host['agent_enabled']]] : [];

            case 'resource_group':
                $members = db_rows("
                    SELECT h.name, h.ip_address, h.agent_enabled
                    FROM resource_group_members m
                    JOIN resource_groups rg ON rg.id = m.resource_group_id
                    JOIN kvm_hosts h ON h.name = m.resource_id
                    WHERE rg.name = ? AND m.resource_type = 'host'
                ", [$targetId]);
                return array_map(fn($m) => ['name' => $m['name'], 'ip' => $m['ip_address'], 'agent' => $m['agent_enabled']], $members);

            case 'all':
                $hosts = db_rows("SELECT name, ip_address, agent_enabled FROM kvm_hosts WHERE agent_enabled = 1");
                return array_map(fn($h) => ['name' => $h['name'], 'ip' => $h['ip_address'], 'agent' => $h['agent_enabled']], $hosts);

            default:
                return [];
        }
    }

    private function executeOnHost(array $host, string $taskType, array $payload): array {
        if (!$host['agent']) {
            return ['exit_code' => -1, 'stderr' => 'agent not enabled on ' . $host['name'], 'duration_ms' => 0];
        }

        $token = $this->agentToken();
        $url = "https://{$host['ip']}:" . self::AGENT_PORT;

        switch ($taskType) {
            case 'exec':
                return $this->agentPostRaw($url . '/exec', $token, $payload);

            case 'profile':
                $data = $this->agentGetRaw($url . '/profile', $token);
                return ['exit_code' => 0, 'stdout' => json_encode($data, JSON_PRETTY_PRINT), 'stderr' => '', 'duration_ms' => 0];

            case 'restart_agent':
                return ['exit_code' => 0, 'stdout' => 'Agent restart not yet implemented via remote', 'stderr' => '', 'duration_ms' => 0];

            default:
                return ['exit_code' => -1, 'stderr' => 'unsupported task type: ' . $taskType, 'duration_ms' => 0];
        }
    }

    private function agentToken(): string {
        static $token = null;
        if ($token === null) {
            $tokenFile = '/opt/stacksmith/agent-token';
            $token = file_exists($tokenFile) ? trim(file_get_contents($tokenFile)) : '';
        }
        return $token;
    }

    private function agentPostRaw(string $url, string $token, array $body): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['X-Agent-Token: ' . $token, 'Content-Type: application/json'],
            CURLOPT_TIMEOUT => 60,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        return json_decode($resp ?: '{}', true) ?: ['exit_code' => -1, 'stderr' => 'no response'];
    }

    private function agentGetRaw(string $url, string $token): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['X-Agent-Token: ' . $token],
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        return json_decode($resp ?: '{}', true) ?: [];
    }
}
