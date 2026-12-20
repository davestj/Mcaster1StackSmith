<?php
/**
 * Cloud Agent REST API helper
 * Replaces SSH-based probes with REST calls to the public cloud agent (port 9590)
 */

define('CLOUD_AGENT_TOKEN', trim(@file_get_contents('/opt/stacksmith/public-agent-token') ?: 'DUMMY_STACKSMITH_APP_KEY_SET_VIA_VAULT'));

// Legacy aliases — new code should pass IP directly from cloud_servers table
define('CLOUD_AGENT_SERVERS', [
    'us-west' => '15.204.91.208',
    'us-east' => '135.148.27.174',
]);

/**
 * Get all registered cloud servers from the database.
 */
function cloudServers(): array {
    return db_rows("SELECT * FROM cloud_servers WHERE is_active = 1 ORDER BY name") ?: [];
}

/**
 * Get a single cloud server by ID.
 */
function cloudServerById(int $id): ?array {
    return db_row("SELECT * FROM cloud_servers WHERE id = ?", [$id]);
}

/**
 * Call a public cloud agent REST endpoint.
 *
 * @param string      $server  Server key ('us-west', 'us-east') or raw IP
 * @param string      $path    API path, e.g. '/profile', '/services', '/exec'
 * @param string      $method  HTTP method (GET or POST)
 * @param array|null  $body    JSON body for POST requests
 * @return array|null          Decoded JSON response, or null on failure
 */
function cloudAgent(string $server, string $path, string $method = 'GET', ?array $body = null): ?array {
    $ip = CLOUD_AGENT_SERVERS[$server] ?? $server;
    $port = 9590;
    // Support passing "ip:port" format
    if (str_contains($ip, ':')) { [$ip, $port] = explode(':', $ip, 2); }
    $url = "https://$ip:$port/" . ltrim($path, '/');

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            "X-Agent-Token: " . CLOUD_AGENT_TOKEN,
            "Content-Type: application/json",
        ],
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);

    if ($method === 'POST' && $body !== null) {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    } elseif ($method === 'PUT') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
    } elseif ($method === 'PATCH') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
    } elseif ($method === 'DELETE') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
    }

    $resp = curl_exec($ch);
    curl_close($ch);

    return $resp ? json_decode($resp, true) : null;
}
