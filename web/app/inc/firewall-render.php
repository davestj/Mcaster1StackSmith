<?php
declare(strict_types=1);
/**
 * firewall-render.php — compile a host's assigned security groups into an
 * applyable shell script.
 *
 *   $script = ss_render_firewall_script(string $hostname, string $backend);
 *
 * $backend ∈ {'ufw','iptables'}. The expansion logic:
 *   - Pull all `security_groups` joined to `security_group_assignments` for
 *     this host.
 *   - For each rule: if cidr == '__SUBNETS_ENV__', expand into one rule per
 *     entry in `trusted_subnets`. Otherwise emit literal CIDR.
 *   - Emit base ruleset header: deny incoming, allow outgoing, allow lo,
 *     conntrack established/related.
 *   - Persist the rendered text + sha256 into `security_group_renders`.
 *
 * Single source of truth for what runs on a host. Audit log is the renders
 * table.
 */

require_once __DIR__ . '/traits.db.class.php';

function ss_render_firewall_script(string $hostname, string $backend): array {
    if (!in_array($backend, ['ufw','iptables'], true)) {
        throw new \InvalidArgumentException("backend must be ufw or iptables");
    }

    $rules = db_rows("
        SELECT sg.id AS sg_id, sg.name AS sg_name, sg.slug AS sg_slug,
               r.protocol, r.port_from, r.port_to, r.cidr, r.description
          FROM security_group_assignments a
          JOIN security_groups sg ON sg.id = a.sg_id AND sg.is_active = 1
          JOIN security_group_rules r ON r.security_group_id = sg.id
         WHERE a.hostname = ? AND a.apply_state != 'skipped'
         ORDER BY sg.id, r.id", [$hostname]);

    $subnets = array_map(fn($r) => $r['cidr'],
        db_rows("SELECT cidr FROM trusted_subnets WHERE is_active = 1 ORDER BY id"));

    $script = ($backend === 'ufw')
        ? _render_ufw($hostname, $rules, $subnets)
        : _render_iptables($hostname, $rules, $subnets);

    $sha = hash('sha256', $script);
    db_run(
        "INSERT INTO security_group_renders (hostname, backend, rendered_script, sha256)
         VALUES (?, ?, ?, ?)",
        [$hostname, $backend, $script, $sha]
    );

    return ['script' => $script, 'sha256' => $sha, 'rule_count' => count($rules)];
}

function _hb_port_clause_ufw(array $rule): string {
    $proto = (string)($rule['protocol'] ?? 'tcp');
    if ($proto === 'all') $proto = 'tcp';
    if ($rule['port_from'] === null && $rule['port_to'] === null) {
        // No port = blanket allow from source.
        return "";
    }
    $pf = (int)$rule['port_from'];
    $pt = (int)($rule['port_to'] ?? $pf);
    if ($pt > $pf) {
        return "to any port $pf:$pt proto $proto";
    }
    return "to any port $pf proto $proto";
}

function _render_ufw(string $hostname, array $rules, array $subnets): string {
    $h = '#!/bin/bash
# Auto-rendered by Mcaster1StackSmith for ' . $hostname . ' at ' . date('c') . '
# DO NOT edit by hand — changes will be overwritten on next apply.
set -e

# Reset + base policy
ufw --force reset
ufw default deny incoming
ufw default allow outgoing
ufw allow in on lo
';

    $h .= "\n# ── Trusted SUBNETS source list (from trusted_subnets table) ──\n";
    foreach ($subnets as $cidr) {
        $h .= "# trusted: $cidr\n";
    }
    $h .= "\n";

    foreach ($rules as $r) {
        $cidr = (string)$r['cidr'];
        $note = $r['sg_slug'] . ' / ' . ($r['description'] ?? '');
        $portClause = _hb_port_clause_ufw($r);

        if ($cidr === '__SUBNETS_ENV__') {
            foreach ($subnets as $sn) {
                if ($portClause === "") {
                    $h .= "ufw allow from $sn comment '$note'\n";
                } else {
                    $h .= "ufw allow from $sn $portClause comment '$note'\n";
                }
            }
        } else {
            if ($cidr === '0.0.0.0/0' || $cidr === '') {
                if ($portClause === "") {
                    $h .= "# (skip: blanket-any with no port — refusing dangerous rule for $note)\n";
                } else {
                    // Translate "to any port N proto X" into ufw's "allow N/x" shorthand
                    $pf = (int)$r['port_from']; $pt = (int)($r['port_to'] ?? $pf);
                    $proto = (string)($r['protocol'] ?? 'tcp');
                    if ($pt > $pf) {
                        $h .= "ufw allow $pf:$pt/$proto comment '$note'\n";
                    } else {
                        $h .= "ufw allow $pf/$proto comment '$note'\n";
                    }
                }
            } else {
                if ($portClause === "") {
                    $h .= "ufw allow from $cidr comment '$note'\n";
                } else {
                    $h .= "ufw allow from $cidr $portClause comment '$note'\n";
                }
            }
        }
    }

    $h .= "\nufw --force enable\necho 'mc1 ufw apply complete on \$(hostname)'\n";
    return $h;
}

function _render_iptables(string $hostname, array $rules, array $subnets): string {
    $h = '#!/bin/bash
# Auto-rendered by Mcaster1StackSmith for ' . $hostname . ' at ' . date('c') . '
# DO NOT edit by hand — changes will be overwritten on next apply.
set -e

iptables -F
iptables -X
iptables -P INPUT   ACCEPT
iptables -P FORWARD ACCEPT
iptables -P OUTPUT  ACCEPT

iptables -A INPUT -i lo -j ACCEPT
iptables -A INPUT -m conntrack --ctstate ESTABLISHED,RELATED -j ACCEPT
iptables -A INPUT -m conntrack --ctstate INVALID -j DROP
';

    $h .= "\n# ── Trusted SUBNETS source list (from trusted_subnets table) ──\n";
    foreach ($subnets as $cidr) $h .= "# trusted: $cidr\n";
    $h .= "\n";

    $emit = function (string $cidr, array $r) {
        $proto = (string)($r['protocol'] ?? 'tcp');
        if ($proto === 'all') $proto = 'tcp';
        $pf = $r['port_from'];
        $pt = $r['port_to'] ?? $pf;
        $note = '#' . ($r['sg_slug'] ?? '') . ' ' . ($r['description'] ?? '');
        $src = $cidr === '0.0.0.0/0' ? '' : "-s $cidr";
        if ($pf === null) {
            return "iptables -A INPUT $src -j ACCEPT  $note\n";
        }
        if ($pt > $pf) {
            $portArg = "--dport $pf:$pt";
        } else {
            $portArg = "--dport " . (int)$pf;
        }
        return "iptables -A INPUT $src -p $proto -m $proto $portArg -j ACCEPT  $note\n";
    };

    foreach ($rules as $r) {
        $cidr = (string)$r['cidr'];
        if ($cidr === '__SUBNETS_ENV__') {
            foreach ($subnets as $sn) $h .= $emit($sn, $r);
        } else {
            $h .= $emit($cidr, $r);
        }
    }

    $h .= "\n# Final DROP\niptables -A INPUT   -j DROP\niptables -A FORWARD -j DROP\n";
    $h .= "\nif [ -d /etc/iptables ]; then iptables-save > /etc/iptables/rules.v4
elif [ -d /etc/sysconfig ]; then iptables-save > /etc/sysconfig/iptables
fi\n";
    $h .= "echo 'mc1 iptables apply complete on \$(hostname)'\n";
    return $h;
}
