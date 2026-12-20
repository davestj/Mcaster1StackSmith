<?php
/**
 * VaultClient — HashiCorp Vault KV v2 secret retrieval
 *
 * Reads secrets from Vault at runtime. Token is loaded from a file on disk,
 * NEVER hardcoded in source. Caches secrets in-process for the request lifetime.
 *
 * Usage:
 *   $v = VaultClient::instance();
 *   $pass = $v->secret('stacksmith/ad', 'password');
 */

class VaultClient {

    private static ?VaultClient $inst = null;

    private string $addr;
    private string $token;
    private array $cache = [];

    private function __construct(string $addr, string $token) {
        $this->addr  = rtrim($addr, '/');
        $this->token = $token;
    }

    public static function instance(): self {
        if (self::$inst) return self::$inst;

        $addr = defined('SS_VAULT_ADDR') ? SS_VAULT_ADDR : (getenv('VAULT_ADDR') ?: 'https://10.3.3.4:30820');
        $tokenFile = defined('SS_VAULT_TOKEN_FILE') ? SS_VAULT_TOKEN_FILE : (getenv('VAULT_TOKEN_FILE') ?: '/opt/stacksmith/vault-token');

        $token = '';
        if (file_exists($tokenFile)) {
            $token = trim(file_get_contents($tokenFile));
        } elseif (getenv('VAULT_TOKEN')) {
            $token = getenv('VAULT_TOKEN');
        }

        if (!$token) {
            error_log('VaultClient: no token — checked ' . $tokenFile . ' and VAULT_TOKEN env');
        }

        self::$inst = new self($addr, $token);
        return self::$inst;
    }

    /**
     * Read a single field from a KV v2 secret path
     * @param string $path  e.g. "stacksmith/ad" → reads from secret/data/stacksmith/ad
     * @param string $key   field name inside the secret data
     * @param string $default fallback if not found
     */
    public function secret(string $path, string $key, string $default = ''): string {
        $data = $this->read($path);
        return $data[$key] ?? $default;
    }

    /**
     * Read all fields from a KV v2 secret path
     * @param string $path  e.g. "stacksmith/ad"
     * @return array key-value pairs
     */
    public function read(string $path): array {
        if (isset($this->cache[$path])) return $this->cache[$path];

        $url = $this->addr . '/v1/secret/data/' . ltrim($path, '/');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['X-Vault-Token: ' . $this->token],
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code !== 200 || !$resp) {
            error_log("VaultClient: failed to read $path — HTTP $code");
            $this->cache[$path] = [];
            return [];
        }

        $json = json_decode($resp, true);
        $data = $json['data']['data'] ?? [];
        $this->cache[$path] = $data;
        return $data;
    }

    /**
     * Write a secret to KV v2 (for seeding from setup scripts)
     */
    public function write(string $path, array $data): bool {
        $url = $this->addr . '/v1/secret/data/' . ltrim($path, '/');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_POSTFIELDS     => json_encode(['data' => $data]),
            CURLOPT_HTTPHEADER     => [
                'X-Vault-Token: ' . $this->token,
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code !== 200 && $code !== 204) {
            error_log("VaultClient: failed to write $path — HTTP $code");
            return false;
        }
        unset($this->cache[$path]);
        return true;
    }
}
