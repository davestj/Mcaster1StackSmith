</main>

<script>
// ── StackSmith Core JS ──
function ssApi(method, path, body) {
    const opts = { method, headers: {'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'}, credentials:'same-origin' };
    if (body) opts.body = JSON.stringify(body);
    return fetch(path, opts).then(r => r.json()).catch(e => ({ok:false,error:e.message}));
}

function ssToast(msg, type) {
    const t = document.createElement('div');
    t.style.cssText = 'padding:.6rem 1rem;border-radius:8px;font-size:.82rem;font-weight:600;max-width:380px;box-shadow:0 4px 12px rgba(0,0,0,.15);';
    t.style.background = type === 'error' ? '#ef4444' : type === 'warn' ? '#f59e0b' : '#22c55e';
    t.style.color = '#fff';
    t.textContent = msg;
    document.getElementById('ss-toast').appendChild(t);
    setTimeout(() => t.remove(), 4000);
}

function ssFmt(bytes) {
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1048576) return (bytes/1024).toFixed(1) + ' KB';
    if (bytes < 1073741824) return (bytes/1048576).toFixed(1) + ' MB';
    return (bytes/1073741824).toFixed(2) + ' GB';
}
ssFmt.esc = function(s) {
    if (!s && s !== 0) return '';
    var d = document.createElement('div');
    d.textContent = String(s);
    return d.innerHTML;
};

// ── Zone Selector Navigation ──
const zoneRoutes = {
    compute: '/kubernetes.php',
    storage: '/mc1obs.php',
    networking: '/dns.php',
    cicd: '/helm.php',
    security: '/iam.php',
    observability: '/monitoring.php'
};
const zonePages = {
    compute: ['dashboard','kubernetes','containers','compose','vms'],
    storage: ['s3','volumes','registries'],
    networking: ['networking','dns','loadbalancers','nginx'],
    cicd: ['helm','pipelines','images','packages'],
    security: ['iam','credentials','certificates','alerts','preferences'],
    observability: ['monitoring','audit','agents']
};

function switchZone(zone) {
    if (zoneRoutes[zone]) window.location.href = zoneRoutes[zone];
}

// Auto-select zone dropdown based on current page
(function() {
    const activeLink = document.querySelector('.sidebar a.active');
    const sel = document.getElementById('zone-selector');
    if (sel && activeLink) {
        const page = (activeLink.getAttribute('href') || '').replace('/','').replace('.php','');
        for (const [z, pages] of Object.entries(zonePages)) {
            if (pages.includes(page)) { sel.value = z; break; }
        }
    }
})();
</script>

<footer style="text-align:center;padding:.8rem;font-size:.72rem;color:var(--text-light);border-top:1px solid var(--border-light);background:var(--bg-white)">
    Mcaster1StackSmith v<?= h(SS_APP_VERSION ?? '0.1.0') ?> &mdash; Celenite Stack &mdash; BTHLCorp OpsEngineering
</footer>
</body>
</html>
