<?php
/**
 * ApiBase — Base class for all StackSmith API endpoints
 * Every /api/<service>/v1/index.php extends this.
 *
 * Handles: auth, JSON headers, input parsing, error responses, audit logging.
 * NEVER outputs HTML. NEVER includes header.php.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../traits.db.class.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../vault.class.php';

abstract class ApiBase {

    protected ?array $user = null;
    protected ?array $input = null;
    protected string $action = '';
    protected string $method = '';

    public function __construct() {
        header('Content-Type: application/json; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
    }

    /**
     * Run the API — authenticate, parse input, dispatch to handler
     */
    public function run(): void {
        $this->method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $this->action = $_GET['action'] ?? $_GET['api'] ?? '';

        // Auth check
        $this->user = ss_current_user();
        if (!$this->user) {
            $this->error('unauthorized', 401);
            return;
        }

        // Parse POST body
        if ($this->method === 'POST' || $this->method === 'PUT' || $this->method === 'PATCH') {
            $raw = file_get_contents('php://input');
            $this->input = json_decode($raw, true);
        }

        // Dispatch
        if (!$this->action) {
            $this->error('missing action parameter', 400);
            return;
        }

        $this->handle();
    }

    /**
     * Subclasses implement this to handle actions
     */
    abstract protected function handle(): void;

    // ── Response helpers ──

    protected function json(mixed $data): void {
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    protected function ok(array $data = []): void {
        $data['ok'] = true;
        $this->json($data);
    }

    protected function error(string $message, int $code = 400): void {
        http_response_code($code);
        $this->json(['error' => $message, 'code' => $code]);
    }

    protected function output(string $result): void {
        $this->json(['output' => $result]);
    }

    // ── Input helpers ──

    protected function requirePost(): bool {
        if ($this->method !== 'POST') {
            $this->error('POST required', 405);
            return false;
        }
        if (!$this->input) {
            $this->error('JSON body required', 400);
            return false;
        }
        return true;
    }

    protected function requireAdmin(): bool {
        if (($this->user['role'] ?? '') !== 'admin') {
            $this->error('admin role required', 403);
            return false;
        }
        return true;
    }

    protected function param(string $key, mixed $default = null): mixed {
        return $this->input[$key] ?? $_GET[$key] ?? $default;
    }

    protected function paramInt(string $key, int $default = 0): int {
        return (int)($this->input[$key] ?? $_GET[$key] ?? $default);
    }

    protected function paramRequired(string $key): ?string {
        $val = $this->input[$key] ?? $_GET[$key] ?? null;
        if ($val === null || $val === '') {
            $this->error("missing required parameter: $key", 400);
            return null;
        }
        return (string)$val;
    }

    // ── Shell execution helper ──

    protected function exec(string $cmd): string {
        return trim(shell_exec($cmd . ' 2>&1') ?? '');
    }

    // ── Audit ──

    protected function audit(string $action, string $entityType, string $entityId, string $details = ''): void {
        if (function_exists('audit_log') && $this->user) {
            audit_log($this->user['id'], $action, $entityType, $entityId, $details);
        }
    }

    // ── Vault secret retrieval ──

    protected function vault(string $path, string $key, string $default = ''): string {
        return VaultClient::instance()->secret($path, $key, $default);
    }

    // ── kubectl/helm wrappers ──

    protected function kubectl(string $kubeconfig): string {
        return "KUBECONFIG=" . escapeshellarg($kubeconfig) . " /usr/bin/kubectl";
    }

    protected function helm(string $kubeconfig): string {
        return "KUBECONFIG=" . escapeshellarg($kubeconfig) . " /usr/local/bin/helm";
    }
}
