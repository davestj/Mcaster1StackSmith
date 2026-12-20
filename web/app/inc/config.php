<?php
/**
 * config.php — Mcaster1StackSmith Web Frontend Configuration
 * Celenite Stack: C++ core + PHP-FPM UI + Qt6 Desktop
 */
if (!defined('STACKSMITH_CONFIG')) define('STACKSMITH_CONFIG', true);

$hostname    = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
$environment = (str_contains($hostname, 'localhost') || str_contains($hostname, '127.0.0.1')) ? 'development' : 'production';

define('SS_APP_NAME',    'Mcaster1StackSmith');
define('SS_APP_VERSION', '1.1.1-beta');
define('SS_APP_URL',     'https://' . $hostname . ':9580');
define('SS_ENV',         $environment);

define('SS_API_BASE',    'https://127.0.0.1:9581');
define('SS_API_PORT',    9581);

// Database (env var override for Docker, fallback for bare-metal)
define('SS_DB_HOST',     getenv('DB_HOST') ?: '127.0.0.1');
define('SS_DB_PORT',     (int)(getenv('DB_PORT') ?: 3306));
define('SS_DB_NAME',     getenv('DB_NAME') ?: 'mcaster1_stacksmith');
define('SS_DB_USER',     getenv('DB_USER') ?: 'mc1local');
define('SS_DB_PASS',     getenv('DB_PASS') ?: 'Mc1L0cal!2026');

define('SS_SESSION_COOKIE', 'STACKSMITH_SESSION');
define('SS_SESSION_TTL',    28800);

// SMTP (Zoho)
define('SS_SMTP_HOST',      'smtppro.zoho.com');
define('SS_SMTP_PORT',      587);
define('SS_SMTP_USER',      'dstjohn@mcaster1.com');
define('SS_SMTP_PASS',      'G1i57Rvn6EVs');
define('SS_SMTP_FROM',      'info@mcaster1.com');
define('SS_SMTP_FROM_NAME', 'Mcaster1 StackSmith');
define('SS_ALERT_EMAIL',    'davestj@gmail.com');

// Master admin (first-run bootstrap)
define('SS_MASTER_USER',    'dstjohn');
define('SS_MASTER_PASS',    'changeme123');

// HashiCorp Vault (secrets management — token lives on disk, never in source)
define('SS_VAULT_ADDR',        getenv('VAULT_ADDR') ?: 'https://10.3.3.4:30820');
define('SS_VAULT_TOKEN_FILE',  getenv('VAULT_TOKEN_FILE') ?: '/opt/stacksmith/vault-token');

// Paths
define('SS_LOG_DIR',        getenv('LOG_DIR') ?: '/app/logs');

date_default_timezone_set('America/Los_Angeles');

// ── Load site YAML config (infrastructure constants) ──
$_ss_yaml_path = '/opt/stacksmith/etc/stacksmith.yaml';
$_ss_yaml = [];
if (function_exists('yaml_parse_file')) {
    $_ss_yaml = @yaml_parse_file($_ss_yaml_path) ?: [];
} else {
    // Fallback: simple YAML parser for flat/nested keys
    $raw = @file_get_contents($_ss_yaml_path);
    if ($raw) {
        foreach (explode("\n", $raw) as $line) {
            if (preg_match('/^(\w[\w.]+):\s*"?([^"#]+)"?\s*$/', trim($line), $m)) {
                $_ss_yaml[trim($m[1])] = trim($m[2], '" ');
            }
        }
    }
}

/** Get a YAML config value by dot-notation path. */
function ss_config(string $path, mixed $default = '') {
    global $_ss_yaml;
    $keys = explode('.', $path);
    $val = $_ss_yaml;
    foreach ($keys as $k) {
        if (!is_array($val) || !isset($val[$k])) return $default;
        $val = $val[$k];
    }
    return $val;
}

// PDO config for traits.db.class.php
$databases = [
    'main' => [
        'host'     => SS_DB_HOST,
        'port'     => SS_DB_PORT,
        'database' => SS_DB_NAME,
        'username' => SS_DB_USER,
        'password' => SS_DB_PASS,
        'charset'  => 'utf8mb4',
        'options'  => [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ],
    ],
];
