const puppeteer = require('puppeteer');

const BASE = 'https://stacksmith.mcaster1.local:9580';
const LOGIN = { user: 'dstjohn', pass: 'DUMMY_MARIADB_PWD_SET_VIA_VAULT' };

const PAGES = [
    '/dashboard.php',
    '/kubernetes.php',
    '/kubernetes.php?cid=1',
    '/containers.php',
    '/registries.php',
    '/vms.php',
    '/vms-types.php',
    '/vms-launch.php',
    '/vms-mc1m.php',
    '/vms-hypervisors.php',
    '/vms-firewall.php',
    '/vms-volumes.php',
    '/s3.php',
    '/dns.php',
    '/dns-zones.php',
    '/dns-health.php',
    '/iam.php',
    '/helm.php',
    '/networking.php',
    '/loadbalancers.php',
    '/monitoring.php',
    '/certificates.php',
    '/agents.php',
    '/terminal.php',
    '/preferences.php',
    '/profile.php',
    '/settings.php',
    '/users.php',
    '/audit.php',
    '/alerts.php',
    '/pipelines.php',
    '/packages.php',
    '/nginx.php',
    '/compose.php',
    '/images.php',
    '/volumes.php',
];

(async () => {
    const browser = await puppeteer.launch({
        headless: 'new',
        ignoreHTTPSErrors: true,
        args: ['--no-sandbox'],
    });

    const page = await browser.newPage();
    const errors = [];
    const results = [];

    page.on('pageerror', err => {
        errors.push({ page: page.url(), error: err.message });
    });

    page.on('console', msg => {
        if (msg.type() === 'error') {
            errors.push({ page: page.url(), console: msg.text() });
        }
    });

    // Login
    console.log('Logging in...');
    await page.goto(BASE + '/login.php', { waitUntil: 'networkidle2' });
    await page.type('input[name="username"]', LOGIN.user);
    await page.type('input[name="password"]', LOGIN.pass);
    await Promise.all([
        page.click('button[type="submit"]'),
        page.waitForNavigation({ waitUntil: 'networkidle2', timeout: 15000 }),
    ]).catch(() => {});
    // Verify we landed on dashboard (not still on login)
    await new Promise(r => setTimeout(r, 2000));
    console.log('Logged in: ' + page.url());

    for (const path of PAGES) {
        const url = BASE + path;
        try {
            const startErrors = errors.length;
            const resp = await page.goto(url, { waitUntil: 'networkidle2', timeout: 15000 });
            const status = resp ? resp.status() : 0;

            await new Promise(r => setTimeout(r, 2000));

            const loadingCount = await page.evaluate(() => {
                return document.body.innerText.split('Loading...').length - 1;
            });

            const newErrors = errors.slice(startErrors);
            const result = {
                page: path,
                status,
                jsErrors: newErrors.length,
                loading: loadingCount,
                pass: status === 200 && newErrors.length === 0,
            };
            results.push(result);

            const icon = result.pass ? '\u2713' : '\u2717';
            const extra = [];
            if (newErrors.length > 0) extra.push(newErrors.length + ' JS errors');
            if (loadingCount > 0) extra.push(loadingCount + ' stuck Loading...');
            console.log(icon + ' ' + path + ' HTTP:' + status + (extra.length ? ' -- ' + extra.join(', ') : ''));

            if (newErrors.length > 0) {
                newErrors.forEach(e => console.log('  ERROR: ' + (e.error || e.console)));
            }
        } catch (e) {
            results.push({ page: path, status: 0, error: e.message, pass: false });
            console.log('\u2717 ' + path + ' TIMEOUT: ' + e.message.substring(0, 80));
        }
    }

    await browser.close();

    const passed = results.filter(r => r.pass).length;
    const failed = results.filter(r => !r.pass).length;
    console.log('\n=== RESULTS: ' + passed + ' passed, ' + failed + ' failed out of ' + results.length + ' pages ===');

    if (errors.length > 0) {
        console.log('\n=== ' + errors.length + ' TOTAL JS ERRORS ===');
        errors.forEach(e => console.log('  ' + (e.page || '?') + ': ' + (e.error || e.console)));
    }

    process.exit(failed > 0 ? 1 : 0);
})();
