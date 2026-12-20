<?php
$page_id = 'about'; $page_title = 'About StackSmith';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
$version = defined('SS_APP_VERSION') ? SS_APP_VERSION : '1.1.1-beta';
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">

<div style="max-width:900px;margin:0 auto;padding:2rem 1rem">

<!-- Hero -->
<div style="text-align:center;margin-bottom:3rem">
    <svg viewBox="0 0 80 80" style="width:80px;height:80px;margin-bottom:1rem">
        <defs>
            <linearGradient id="gAbout1" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#0ea5e9"/><stop offset="1" stop-color="#22c55e"/></linearGradient>
            <linearGradient id="gAbout2" x1="0" y1="0" x2="0" y2="1"><stop stop-color="#475569"/><stop offset="1" stop-color="#1e293b"/></linearGradient>
        </defs>
        <rect x="10" y="8" width="60" height="20" rx="4" fill="url(#gAbout2)"/>
        <rect x="16" y="13" width="8" height="5" rx="1.5" fill="#fff" opacity=".85"/>
        <rect x="16" y="20" width="5" height="3" rx="1" fill="#fff" opacity=".45"/>
        <circle cx="58" cy="18" r="4" fill="#4ade80"/>
        <rect x="10" y="32" width="60" height="20" rx="4" fill="url(#gAbout2)" opacity=".8"/>
        <rect x="16" y="37" width="8" height="5" rx="1.5" fill="#fff" opacity=".85"/>
        <circle cx="58" cy="42" r="4" fill="#0ea5e9"/>
        <rect x="10" y="56" width="60" height="20" rx="4" fill="url(#gAbout2)" opacity=".6"/>
        <rect x="16" y="61" width="8" height="5" rx="1.5" fill="#fff" opacity=".85"/>
        <circle cx="58" cy="66" r="4" fill="#fbbf24"/>
        <path d="M40 2L32 8h16L40 2z" fill="url(#gAbout1)" opacity=".7"/>
    </svg>
    <h1 style="font-size:2rem;font-weight:800;color:var(--text-primary);margin:0">The StackSmith Story</h1>
    <p style="font-size:1.1rem;color:var(--text-secondary);margin:.5rem 0">Version <?= h($version) ?></p>
</div>

<!-- Creator -->
<div style="background:var(--bg-white);border:1px solid var(--border-light);border-radius:12px;padding:2rem;margin-bottom:2rem">
    <h2 style="font-size:1.25rem;font-weight:700;margin:0 0 1rem;color:var(--text-primary)">Creator & Inventor</h2>
    <div style="display:flex;gap:1.5rem;align-items:flex-start;flex-wrap:wrap">
        <div style="width:80px;height:80px;border-radius:50%;background:var(--gradient-brand);display:flex;align-items:center;justify-content:center;font-size:2rem;font-weight:800;color:#fff;flex-shrink:0">DS</div>
        <div style="flex:1;min-width:250px">
            <h3 style="margin:0 0 .25rem;font-size:1.1rem;font-weight:700">Dave St. John</h3>
            <p style="margin:0 0 .5rem;color:var(--text-secondary);font-size:.88rem">Seasoned DevSecOps Engineer &bull; AI Prompt Engineer &bull; Full-Stack Builder</p>
            <p style="margin:0;color:var(--text-secondary);font-size:.85rem;line-height:1.6">
                With 20+ years across DevOps, cloud infrastructure, audio/broadcast engineering, and full-stack development,
                Dave built StackSmith as a personal mission — proving that a single engineer armed with AI can architect
                and deploy an enterprise-grade private cloud platform from bare metal to production.
            </p>
        </div>
    </div>
</div>

<!-- The Story -->
<div style="background:var(--bg-white);border:1px solid var(--border-light);border-radius:12px;padding:2rem;margin-bottom:2rem">
    <h2 style="font-size:1.25rem;font-weight:700;margin:0 0 1rem;color:var(--text-primary)">The Story</h2>
    <div style="color:var(--text-secondary);font-size:.88rem;line-height:1.8">
        <p>StackSmith was born out of necessity and ambition. Between career roles in late 2024, rather than waiting for the next opportunity, Dave chose to build one.</p>
        <p>Starting with a collection of surplus enterprise servers, consumer hardware, and a residential internet connection in Lynden, Washington, Dave set out to replicate the core services of AWS, Azure, and GCP — entirely self-hosted, entirely open source, entirely from scratch.</p>
        <p>The result is a fully functional private cloud lab spanning 6 hypervisors (3 KVM + 3 Hyper-V), 2 Kubernetes clusters, 30+ virtual machines, a 3-tier DNS cluster, its own PKI certificate authority chain, Samba Active Directory, mail infrastructure, object storage, container registries, and a custom management platform — all orchestrated through StackSmith.</p>
        <p>Every line of the C++ daemon, every PHP page, every Go agent binary, and every Ansible playbook was crafted with the assistance of AI (Claude by Anthropic) — demonstrating that the future of infrastructure engineering isn't about replacing humans with AI, but about amplifying a skilled engineer's capability by orders of magnitude.</p>
        <p style="font-weight:600;color:var(--text-primary)">"Stop theorizing. Start building."</p>
    </div>
</div>

<!-- Architecture -->
<div style="background:var(--bg-white);border:1px solid var(--border-light);border-radius:12px;padding:2rem;margin-bottom:2rem">
    <h2 style="font-size:1.25rem;font-weight:700;margin:0 0 1rem;color:var(--text-primary)">Architecture — The Celenite Stack</h2>
    <p style="color:var(--text-secondary);font-size:.88rem;margin-bottom:1rem">The "C" in Celenite = C++. A compiled core owns the privilege boundary.</p>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1rem">
        <div style="background:var(--bg-accent);border-radius:8px;padding:1rem;text-align:center">
            <div style="font-size:1.5rem;font-weight:800;color:var(--professional-blue)">C++ 20</div>
            <div style="font-size:.78rem;color:var(--text-secondary)">Compiled HTTP/TLS Daemon<br>Root privilege boundary</div>
        </div>
        <div style="background:var(--bg-accent);border-radius:8px;padding:1rem;text-align:center">
            <div style="font-size:1.5rem;font-weight:800;color:var(--dnas-green)">PHP 8.4</div>
            <div style="font-size:.78rem;color:var(--text-secondary)">FastCGI Web Frontend<br>JSON-only REST APIs</div>
        </div>
        <div style="background:var(--bg-accent);border-radius:8px;padding:1rem;text-align:center">
            <div style="font-size:1.5rem;font-weight:800;color:var(--mcaster-blue)">Go 1.26</div>
            <div style="font-size:.78rem;color:var(--text-secondary)">StackSmith Agent<br>Cross-platform REST daemon</div>
        </div>
        <div style="background:var(--bg-accent);border-radius:8px;padding:1rem;text-align:center">
            <div style="font-size:1.5rem;font-weight:800;color:var(--purple)">Qt 6</div>
            <div style="font-size:.78rem;color:var(--text-secondary)">Desktop Client<br>(Phase 6 — planned)</div>
        </div>
    </div>
</div>

<!-- Infrastructure Inventory -->
<div style="background:var(--bg-white);border:1px solid var(--border-light);border-radius:12px;padding:2rem;margin-bottom:2rem">
    <h2 style="font-size:1.25rem;font-weight:700;margin:0 0 1rem;color:var(--text-primary)">Infrastructure at a Glance</h2>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:.75rem">
        <?php
        $stats = [
            ['6', 'Hypervisors', '3 KVM + 3 Hyper-V'],
            ['2', 'K8s Clusters', 'mcaster1k8 + MC1KS'],
            ['30+', 'Virtual Machines', 'Debian 13 + Windows'],
            ['3', 'DNS Servers', 'BIND + Unbound'],
            ['5', 'Agents Deployed', 'Go REST on HTTPS'],
            ['4-Tier', 'PKI Chain', 'Root → Leaf'],
            ['3', 'Mail Domains', 'Postfix + Dovecot'],
            ['9', 'Mailboxes', 'Multi-domain virtual'],
            ['8', 'Instance Types', 'mc1.nano → mc1.metal'],
            ['36+', 'Web Pages', 'All puppeteer-tested'],
            ['12', 'REST APIs', 'JSON-only'],
            ['1', 'AD Domain', 'bthlcorp.local'],
        ];
        foreach ($stats as $s): ?>
        <div style="background:var(--bg-accent);border-radius:8px;padding:.75rem;text-align:center">
            <div style="font-size:1.3rem;font-weight:800;color:var(--mcaster-blue)"><?= $s[0] ?></div>
            <div style="font-size:.82rem;font-weight:600;color:var(--text-primary)"><?= $s[1] ?></div>
            <div style="font-size:.72rem;color:var(--text-secondary)"><?= $s[2] ?></div>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- Tech Stack -->
<div style="background:var(--bg-white);border:1px solid var(--border-light);border-radius:12px;padding:2rem;margin-bottom:2rem">
    <h2 style="font-size:1.25rem;font-weight:700;margin:0 0 1rem;color:var(--text-primary)">Technology Stack</h2>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1rem;font-size:.84rem;color:var(--text-secondary)">
        <div>
            <h3 style="font-size:.9rem;font-weight:700;color:var(--text-primary);margin:0 0 .5rem">Compute</h3>
            <ul style="margin:0;padding-left:1.2rem;line-height:1.8">
                <li>KVM/QEMU + Hyper-V hypervisors</li>
                <li>Kubernetes 1.32 (Flannel CNI)</li>
                <li>Podman containers</li>
                <li>containerd 2.2</li>
            </ul>
        </div>
        <div>
            <h3 style="font-size:.9rem;font-weight:700;color:var(--text-primary);margin:0 0 .5rem">Networking</h3>
            <ul style="margin:0;padding-left:1.2rem;line-height:1.8">
                <li>BIND 9 + Samba AD DNS</li>
                <li>Unbound caching resolver</li>
                <li>Traefik v3 reverse proxy</li>
                <li>MetalLB load balancer</li>
            </ul>
        </div>
        <div>
            <h3 style="font-size:.9rem;font-weight:700;color:var(--text-primary);margin:0 0 .5rem">Security</h3>
            <ul style="margin:0;padding-left:1.2rem;line-height:1.8">
                <li>Samba Active Directory</li>
                <li>Teleport SSH CA (WebAuthn)</li>
                <li>HashiCorp Vault</li>
                <li>Keycloak OIDC/SAML</li>
                <li>4-tier PKI (SAN wildcard)</li>
            </ul>
        </div>
        <div>
            <h3 style="font-size:.9rem;font-weight:700;color:var(--text-primary);margin:0 0 .5rem">Storage & Mail</h3>
            <ul style="margin:0;padding-left:1.2rem;line-height:1.8">
                <li>MinIO S3-compatible</li>
                <li>Longhorn block storage</li>
                <li>Postfix + Dovecot 2.4</li>
                <li>Rspamd spam filter</li>
                <li>Snappymail webmail</li>
            </ul>
        </div>
    </div>
</div>

<!-- Built With -->
<div style="background:var(--bg-white);border:1px solid var(--border-light);border-radius:12px;padding:2rem;margin-bottom:2rem">
    <h2 style="font-size:1.25rem;font-weight:700;margin:0 0 .5rem;color:var(--text-primary)">Built With AI</h2>
    <p style="color:var(--text-secondary);font-size:.88rem;line-height:1.6;margin:0">
        StackSmith was built in collaboration with <strong>Claude</strong> by Anthropic — using Claude Code as the primary development partner.
        Every infrastructure decision, code generation, deployment script, and debugging session was a human-AI collaboration.
        Dave provided the architecture vision, domain expertise, and operational judgment. Claude provided the implementation velocity.
        The result: an enterprise-grade platform built in weeks, not months.
    </p>
</div>

<!-- Footer -->
<div style="text-align:center;padding:2rem 0;color:var(--text-light);font-size:.78rem">
    <p>Mcaster1 StackSmith v<?= h($version) ?> &bull; Celenite Stack Architecture</p>
    <p>&copy; <?= date('Y') ?> Beyond The Horizon Labs &bull; Dave St. John &bull; Lynden, WA</p>
</div>

</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
