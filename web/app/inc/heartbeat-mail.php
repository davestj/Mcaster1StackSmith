<?php
declare(strict_types=1);
/**
 * heartbeat-mail.php — Mc1Watch heartbeat alert email.
 *
 * Recipients are BOTH dstjohn@mcaster1.local AND dstjohn@mcaster1.net per
 * Phase 0.5 spec. Delivery uses raw SMTP to mc1-mail.bthlcorp.local:25 since
 * (a) we want both internal-only and externally-relayable addresses to reach
 * Dave, and (b) mc1-mail accepts both.
 *
 * If mc1-mail is unreachable we fall back to the configured Zoho relay
 * (SS_SMTP_*) for the @mcaster1.net address only. The .local address is
 * homelab-only and has no public MX so external relays cannot deliver it.
 *
 * Failure to send is logged to host_heartbeat_actions but never throws.
 */

require_once __DIR__ . '/traits.db.class.php';

const SS_HB_TO_LOCAL = 'dstjohn@mcaster1.local';
const SS_HB_TO_NET   = 'dstjohn@mcaster1.net';

/**
 * Send via SMTP socket. Returns [bool ok, string detail].
 */
function ss_smtp_send_raw(
    string $smtpHost, int $smtpPort,
    string $envFrom, array $rcpts,
    string $subject, string $body,
    ?string $authUser = null, ?string $authPass = null,
    bool $useStarttls = false,
    int $timeout = 10
): array {
    $errno = 0; $errstr = '';
    $sock = @stream_socket_client(
        "tcp://{$smtpHost}:{$smtpPort}",
        $errno, $errstr, $timeout
    );
    if (!$sock) return [false, "connect failed: $errstr ($errno)"];
    stream_set_timeout($sock, $timeout);

    $expect = function (int $code) use ($sock): array {
        $resp = '';
        while (!feof($sock)) {
            $line = fgets($sock, 4096);
            if ($line === false) return [false, 'read failed'];
            $resp .= $line;
            if (strlen($line) >= 4 && $line[3] === ' ') break;
        }
        $got = (int)substr($resp, 0, 3);
        return [$got === $code, $resp];
    };
    $send = function (string $cmd) use ($sock): bool {
        return (bool)fwrite($sock, $cmd . "\r\n");
    };

    [$ok, $banner] = $expect(220);
    if (!$ok) { fclose($sock); return [false, "banner: $banner"]; }

    $heloName = gethostname() ?: 'stacksmith.bthlcorp.local';
    $send("EHLO $heloName");
    [$ok, $resp] = $expect(250);
    if (!$ok) { fclose($sock); return [false, "EHLO: $resp"]; }

    if ($useStarttls) {
        $send("STARTTLS");
        [$ok, $resp] = $expect(220);
        if (!$ok) { fclose($sock); return [false, "STARTTLS: $resp"]; }
        if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($sock); return [false, 'TLS upgrade failed'];
        }
        $send("EHLO $heloName");
        [$ok, $resp] = $expect(250);
        if (!$ok) { fclose($sock); return [false, "EHLO post-TLS: $resp"]; }
    }

    if ($authUser !== null && $authPass !== null) {
        $send("AUTH LOGIN");
        [$ok, $resp] = $expect(334);
        if (!$ok) { fclose($sock); return [false, "AUTH: $resp"]; }
        $send(base64_encode($authUser));
        [$ok, $resp] = $expect(334);
        if (!$ok) { fclose($sock); return [false, "AUTH user: $resp"]; }
        $send(base64_encode($authPass));
        [$ok, $resp] = $expect(235);
        if (!$ok) { fclose($sock); return [false, "AUTH pass: $resp"]; }
    }

    $send("MAIL FROM:<$envFrom>");
    [$ok, $resp] = $expect(250);
    if (!$ok) { fclose($sock); return [false, "MAIL FROM: $resp"]; }

    $accepted = [];
    foreach ($rcpts as $r) {
        $send("RCPT TO:<$r>");
        [$ok, $resp] = $expect(250);
        if ($ok) $accepted[] = $r;
    }
    if (!$accepted) { fclose($sock); return [false, 'no recipients accepted']; }

    $send("DATA");
    [$ok, $resp] = $expect(354);
    if (!$ok) { fclose($sock); return [false, "DATA: $resp"]; }

    $headers = [
        'Date: ' . date('r'),
        "From: Mcaster1 Watcher <$envFrom>",
        'To: ' . implode(', ', $accepted),
        'Subject: ' . $subject,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'X-Mailer: Mcaster1StackSmith/MC1Watch',
        'Auto-Submitted: auto-generated',
        'Precedence: bulk',
    ];
    $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;
    // RFC 5321 dot-stuffing.
    $message = preg_replace('/(^|\r\n)\./', '$1..', $message);
    $send($message);
    $send('.');
    [$ok, $resp] = $expect(250);
    $send('QUIT');
    fclose($sock);
    if (!$ok) return [false, "DATA end: $resp"];
    return [true, 'delivered to ' . implode(',', $accepted)];
}

/**
 * Compose + send the heartbeat alert. Tries mc1-mail first, falls back
 * to Zoho for the @mcaster1.net address only on failure. Logs result.
 */
function ss_heartbeat_send(string $hostname, string $newState, string $priorState, array $detail): array {
    $sevTag = strtoupper($newState);
    $age    = (int)($detail['silent_for_sec'] ?? 0);
    $ip     = (string)($detail['primary_ip'] ?? '');
    $lastAt = (string)($detail['last_seen_at'] ?? '');
    $boot   = (string)($detail['boot_time'] ?? '');
    $intv   = (int)($detail['expected_every_sec'] ?? 60);

    $subject = "[MC1Watch][$sevTag] $hostname silent for " . _hb_human($age);

    $body = <<<EOT
SEVERITY  : $sevTag
HOST      : $hostname
PRIMARY IP: $ip
LAST SEEN : $lastAt UTC ({$age}s ago)
EXPECTED  : every {$intv}s
BOOT TIME : $boot
PRIOR     : $priorState

The agent on $hostname stopped phoning home.

Possible causes:
  - host hibernated / suspended / powered down
  - agent process crashed (check: ssh in + systemctl status stacksmith-agent-public)
  - network split (host -> stacksmith.bthlcorp.local:9580 is down)
  - clock skew / token rotation (very rare)

Open in StackSmith:
  https://stacksmith.bthlcorp.local:9580/heartbeats.php?host={$hostname}

-- MC1Watch on Mcaster1StackSmith
EOT;

    // Dual-relay always — mc1-mail handles .local internally, Zoho handles .net.
    [$okLocal, $detailLocal] = ss_smtp_send_raw(
        'mc1-mail.bthlcorp.local', 25,
        'alerts@bthlcorp.local',
        [SS_HB_TO_LOCAL],
        $subject,
        $body
    );
    [$okNet, $detailNet] = ss_smtp_send_raw(
        SS_SMTP_HOST, SS_SMTP_PORT,
        SS_SMTP_FROM,
        [SS_HB_TO_NET],
        $subject,
        $body,
        SS_SMTP_USER, SS_SMTP_PASS,
        true /* STARTTLS */
    );
    $msg = ".local: " . ($okLocal ? "OK ($detailLocal)" : "FAIL ($detailLocal)")
         . " | .net: "   . ($okNet   ? "OK ($detailNet)"   : "FAIL ($detailNet)");
    return [($okLocal || $okNet), $msg];
}

function ss_heartbeat_send_recovery(string $hostname, string $priorState): void {
    $subject = "[MC1Watch][RECOVERED] $hostname back online";
    $body = "Host $hostname resumed phoning home.\nPrior state: " . strtoupper($priorState) . "\n\n-- MC1Watch";
    // Dual-relay (.local via mc1-mail, .net via Zoho).
    ss_smtp_send_raw(
        'mc1-mail.bthlcorp.local', 25,
        'alerts@bthlcorp.local',
        [SS_HB_TO_LOCAL], $subject, $body
    );
    ss_smtp_send_raw(
        SS_SMTP_HOST, SS_SMTP_PORT,
        SS_SMTP_FROM, [SS_HB_TO_NET],
        $subject, $body,
        SS_SMTP_USER, SS_SMTP_PASS, true
    );
}

function _hb_human(int $sec): string {
    if ($sec < 60) return "{$sec}s";
    if ($sec < 3600) return floor($sec / 60) . 'm ' . ($sec % 60) . 's';
    $h = floor($sec / 3600); $m = floor(($sec % 3600) / 60);
    return "{$h}h {$m}m";
}
