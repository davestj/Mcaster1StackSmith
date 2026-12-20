<?php
$page_id = 'certificates'; $page_title = 'Certificate Manager';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<?php
$certs = [];
foreach (['bthlcorp.local','mcaster1.local','casterclub.local'] as $domain) {
    $dir = "/etc/ssl/$domain";
    if (!is_dir($dir)) continue;
    foreach (glob("$dir/*.crt") as $f) {
        $p = openssl_x509_parse(file_get_contents($f));
        if ($p) $certs[] = ['file'=>basename($f), 'domain'=>$domain, 'cn'=>$p['subject']['CN']??'', 'issuer'=>$p['issuer']['CN']??'', 'from'=>date('Y-m-d',$p['validFrom_time_t']??0), 'to'=>date('Y-m-d',$p['validTo_time_t']??0), 'days_left'=>max(0,round(($p['validTo_time_t']-time())/86400))];
    }
}
$cas = [];
foreach (glob("/usr/local/share/ca-certificates/*.crt") as $f) {
    $p = openssl_x509_parse(file_get_contents($f));
    if ($p) $cas[] = ['file'=>basename($f), 'cn'=>$p['subject']['CN']??'', 'issuer'=>$p['issuer']['CN']??'', 'to'=>date('Y-m-d',$p['validTo_time_t']??0)];
}
?>
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-security.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>Certificate Manager</h1><p>4-tier PKI — <?= count($certs) ?> leaf certs, <?= count($cas) ?> trusted CAs</p></div>
<div class="card"><div class="card-header">Wildcard Certificates</div>
<table><tr><th>File</th><th>Domain</th><th>CN</th><th>Issuer</th><th>Valid From</th><th>Valid To</th><th>Days Left</th></tr>
<?php foreach ($certs as $c):
$dc = $c['days_left'] > 90 ? 'badge-green' : ($c['days_left'] > 30 ? 'badge-amber' : 'badge-red');
?>
<tr><td><code><?= h($c['file']) ?></code></td><td><?= h($c['domain']) ?></td><td><?= h($c['cn']) ?></td><td style="font-size:.78rem"><?= h($c['issuer']) ?></td><td><?= $c['from'] ?></td><td><?= $c['to'] ?></td><td><span class="badge <?= $dc ?>"><?= $c['days_left'] ?>d</span></td></tr>
<?php endforeach; ?></table></div>
<div class="card" style="margin-top:1rem"><div class="card-header">Trusted CA Certificates</div>
<table><tr><th>File</th><th>CN</th><th>Issuer</th><th>Expires</th></tr>
<?php foreach ($cas as $ca): ?>
<tr><td><code><?= h($ca['file']) ?></code></td><td><?= h($ca['cn']) ?></td><td style="font-size:.78rem"><?= h($ca['issuer']) ?></td><td><?= $ca['to'] ?></td></tr>
<?php endforeach; ?></table></div>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>