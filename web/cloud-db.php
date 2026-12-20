<?php
$page_id = 'cloud-db'; $page_title = 'Cloud Database';

/* ── POST handler MUST run before ANY HTML output ── */
$action_msg = '';
$action_err = '';
$cur_server = $_POST['server'] ?? ($_GET['server'] ?? 'us-west');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/app/inc/config.php';
    require_once __DIR__ . '/app/inc/traits.db.class.php';
    require_once __DIR__ . '/app/inc/auth.php';
    $user = ss_current_user();
    if (!$user) { http_response_code(401); echo json_encode(['error' => 'unauthorized']); exit; }
    require_once __DIR__ . '/app/inc/cloud-agent.php';
    if (!isset(CLOUD_AGENT_SERVERS[$cur_server])) $cur_server = 'us-west';

    $action = $_POST['action'] ?? '';

    if ($action === 'create_database') {
        $dbname  = trim($_POST['dbname'] ?? '');
        $charset = trim($_POST['charset'] ?? 'utf8mb4');
        if ($dbname) {
            $result = cloudAgent($cur_server, '/db/databases', 'POST', [
                'name'    => $dbname,
                'charset' => $charset,
            ]);
            if ($result && !isset($result['error'])) {
                $action_msg = "Database created: $dbname";
            } else {
                $action_err = $result['error'] ?? 'Failed to create database';
            }
        } else {
            $action_err = 'Database name is required';
        }
    } elseif ($action === 'drop_database') {
        $dbname  = trim($_POST['dbname'] ?? '');
        $confirm = trim($_POST['confirm_name'] ?? '');
        if ($dbname && $dbname === $confirm) {
            $result = cloudAgent($cur_server, '/db/databases/' . urlencode($dbname), 'DELETE');
            if ($result && !isset($result['error'])) {
                $action_msg = "Database dropped: $dbname";
            } else {
                $action_err = $result['error'] ?? 'Failed to drop database';
            }
        } else {
            $action_err = 'Database name confirmation does not match';
        }
    } elseif ($action === 'create_user') {
        $username = trim($_POST['username'] ?? '');
        $host     = trim($_POST['host'] ?? '%');
        $password = $_POST['password'] ?? '';
        $privs    = $_POST['privileges'] ?? [];
        if ($username && $password) {
            $result = cloudAgent($cur_server, '/db/users', 'POST', [
                'username'   => $username,
                'host'       => $host,
                'password'   => $password,
                'privileges' => $privs,
            ]);
            if ($result && !isset($result['error'])) {
                $action_msg = "User created: $username@$host";
            } else {
                $action_err = $result['error'] ?? 'Failed to create user';
            }
        } else {
            $action_err = 'Username and password are required';
        }
    } elseif ($action === 'drop_user') {
        $username = trim($_POST['username'] ?? '');
        $host     = trim($_POST['host'] ?? '%');
        if ($username) {
            $result = cloudAgent($cur_server, '/db/users', 'DELETE', [
                'username' => $username,
                'host'     => $host,
            ]);
            if ($result && !isset($result['error'])) {
                $action_msg = "User dropped: $username@$host";
            } else {
                $action_err = $result['error'] ?? 'Failed to drop user';
            }
        }
    } elseif ($action === 'replication_action') {
        $verb = $_POST['verb'] ?? '';
        if (in_array($verb, ['start','stop','skip','reset'])) {
            $result = cloudAgent($cur_server, '/db/replication', 'POST', ['action' => $verb]);
            if ($result && !isset($result['error'])) {
                $action_msg = "Replication action: $verb";
            } else {
                $action_err = $result['error'] ?? "Failed to $verb replication";
            }
        }
    } elseif ($action === 'backup') {
        $dbname = trim($_POST['dbname'] ?? '');
        if ($dbname) {
            $result = cloudAgent($cur_server, '/db/backup', 'POST', ['database' => $dbname]);
            if ($result && !isset($result['error'])) {
                $backup_file = $result['file'] ?? $result['path'] ?? '—';
                $backup_size = $result['size'] ?? $result['size_mb'] ?? '—';
                $action_msg = "Backup complete: $backup_file ($backup_size)";
            } else {
                $action_err = $result['error'] ?? 'Failed to create backup';
            }
        } else {
            $action_err = 'Select a database to backup';
        }
    }
}

/* ── Normal page render ── */
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . '/app/inc/cloud-agent.php';
if (!isset(CLOUD_AGENT_SERVERS[$cur_server])) $cur_server = 'us-west';

/* ── Fetch data from selected server ── */
$db_status      = cloudAgent($cur_server, '/db/status');
$db_databases   = cloudAgent($cur_server, '/db/databases');
$db_users       = cloudAgent($cur_server, '/db/users');
$db_replication = cloudAgent($cur_server, '/db/replication');
$db_processlist = cloudAgent($cur_server, '/db/processlist');

/* Normalize status */
$db_version    = '—';
$db_uptime     = '—';
$db_connections = 0;
$db_qps        = 0;
if ($db_status) {
    $db_version     = $db_status['version']     ?? '—';
    $db_uptime      = $db_status['uptime']      ?? $db_status['uptime_human'] ?? '—';
    $db_connections = (int)($db_status['connections'] ?? $db_status['threads_connected'] ?? 0);
    $db_qps        = (float)($db_status['qps']  ?? $db_status['queries_per_second'] ?? 0);
}

/* Normalize databases */
$databases = [];
if ($db_databases) {
    $databases = $db_databases['databases'] ?? (is_array($db_databases) && !isset($db_databases['error']) ? $db_databases : []);
}

/* Normalize users */
$users = [];
if ($db_users) {
    $users = $db_users['users'] ?? (is_array($db_users) && !isset($db_users['error']) ? $db_users : []);
}

/* Normalize processlist */
$processes = [];
if ($db_processlist) {
    $processes = $db_processlist['processes'] ?? $db_processlist['processlist'] ?? (is_array($db_processlist) && !isset($db_processlist['error']) ? $db_processlist : []);
}

/* Normalize replication */
$repl_io_thread     = '—';
$repl_sql_thread    = '—';
$repl_seconds_behind = '—';
$repl_gtid          = '—';
$repl_last_error    = '';
if ($db_replication) {
    $repl_io_thread     = $db_replication['io_thread']      ?? $db_replication['Slave_IO_Running']  ?? '—';
    $repl_sql_thread    = $db_replication['sql_thread']     ?? $db_replication['Slave_SQL_Running'] ?? '—';
    $repl_seconds_behind = $db_replication['seconds_behind'] ?? $db_replication['Seconds_Behind_Master'] ?? '—';
    $repl_gtid          = $db_replication['gtid_position']  ?? $db_replication['Executed_Gtid_Set'] ?? '—';
    $repl_last_error    = $db_replication['last_error']     ?? $db_replication['Last_Error']        ?? '';
}

$server_ip = CLOUD_AGENT_SERVERS[$cur_server] ?? $cur_server;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<main style="padding:1rem;max-width:1400px;margin:0 auto">

<!-- Page header -->
<div class="page-header">
    <h1>Cloud Database</h1>
    <p>MariaDB management on <?= h(strtoupper($cur_server)) ?> (<?= h($server_ip) ?>)</p>
</div>

<!-- Server selector -->
<div style="margin-bottom:1rem;display:flex;align-items:center;gap:.5rem">
    <label style="font-size:.82rem;font-weight:600;color:var(--text-secondary)">Server:</label>
    <?php foreach (CLOUD_AGENT_SERVERS as $key => $ip): ?>
        <a href="?server=<?= h($key) ?>" class="ec2-btn ec2-btn-sm <?= $key === $cur_server ? 'ec2-btn-primary' : '' ?>">
            <?= h(strtoupper($key)) ?> (<?= h($ip) ?>)
        </a>
    <?php endforeach; ?>
</div>

<!-- Action messages -->
<?php if ($action_msg): ?>
<div style="padding:.6rem 1rem;background:rgba(34,197,94,.12);border:1px solid rgba(34,197,94,.3);border-radius:var(--radius);margin-bottom:1rem;color:#22c55e;font-size:.85rem;font-weight:600">
    <?= h($action_msg) ?>
</div>
<?php endif; ?>
<?php if ($action_err): ?>
<div style="padding:.6rem 1rem;background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.3);border-radius:var(--radius);margin-bottom:1rem;color:#ef4444;font-size:.85rem;font-weight:600">
    <?= h($action_err) ?>
</div>
<?php endif; ?>

<!-- Stat cards -->
<div class="grid-4" style="margin-bottom:1.25rem">
    <div class="stat-card">
        <div class="stat-value" style="font-size:1rem"><?= h($db_version) ?></div>
        <div class="stat-label">MariaDB Version</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= h(is_numeric($db_uptime) ? gmdate('j\d H\h i\m', (int)$db_uptime) : $db_uptime) ?></div>
        <div class="stat-label">Uptime</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= $db_connections ?></div>
        <div class="stat-label">Connections</div>
    </div>
    <div class="stat-card">
        <div class="stat-value"><?= h(number_format($db_qps, 1)) ?></div>
        <div class="stat-label">Queries/sec</div>
    </div>
</div>

<!-- Tabs -->
<div class="tabs">
    <button class="tab active" data-t="overview">Overview</button>
    <button class="tab" data-t="databases">Databases</button>
    <button class="tab" data-t="sql">SQL Workspace</button>
    <button class="tab" data-t="users">Users</button>
    <button class="tab" data-t="replication">Replication</button>
    <button class="tab" data-t="backups">Backups</button>
</div>

<!-- ═══ TAB: Overview ═══ -->
<div class="tab-content active" id="t-overview">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">Server Status</div>
        <table class="data-table">
            <tr><td style="width:180px;font-weight:600;color:var(--text-secondary)">Version</td><td><?= h($db_version) ?></td></tr>
            <tr><td style="font-weight:600;color:var(--text-secondary)">Uptime</td><td><?= h(is_numeric($db_uptime) ? gmdate('j\d H\h i\m', (int)$db_uptime) : $db_uptime) ?></td></tr>
            <tr><td style="font-weight:600;color:var(--text-secondary)">Connections</td><td><?= $db_connections ?></td></tr>
            <tr><td style="font-weight:600;color:var(--text-secondary)">QPS</td><td><?= h(number_format($db_qps, 1)) ?></td></tr>
            <tr><td style="font-weight:600;color:var(--text-secondary)">Databases</td><td><?= count($databases) ?></td></tr>
            <tr><td style="font-weight:600;color:var(--text-secondary)">Users</td><td><?= count($users) ?></td></tr>
        </table>
    </div>

    <div class="card">
        <div class="card-header">
            <span>Process List <span style="font-weight:400;color:var(--text-light);font-size:.8rem">(<?= count($processes) ?>)</span></span>
        </div>
        <?php if (count($processes) > 0): ?>
        <div class="ec2-grid-container">
            <table class="ec2-grid">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>User</th>
                        <th>Host</th>
                        <th>Database</th>
                        <th>Command</th>
                        <th>Time</th>
                        <th>State</th>
                        <th>Info</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($processes as $p):
                    $pid   = $p['Id'] ?? $p['id'] ?? '';
                    $puser = $p['User'] ?? $p['user'] ?? '';
                    $phost = $p['Host'] ?? $p['host'] ?? '';
                    $pdb   = $p['db'] ?? $p['Database'] ?? '';
                    $pcmd  = $p['Command'] ?? $p['command'] ?? '';
                    $ptime = $p['Time'] ?? $p['time'] ?? '';
                    $pstate = $p['State'] ?? $p['state'] ?? '';
                    $pinfo = $p['Info'] ?? $p['info'] ?? '';
                    if (strlen($pinfo) > 80) $pinfo = substr($pinfo, 0, 77) . '...';
                ?>
                    <tr>
                        <td><?= h($pid) ?></td>
                        <td style="font-weight:600"><?= h($puser) ?></td>
                        <td style="font-size:.78rem"><?= h($phost) ?></td>
                        <td><?= h($pdb ?: '—') ?></td>
                        <td><span class="badge badge-blue"><?= h($pcmd) ?></span></td>
                        <td><?= h($ptime) ?></td>
                        <td style="font-size:.78rem;color:var(--text-secondary)"><?= h($pstate) ?></td>
                        <td style="font-size:.72rem;max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><code><?= h($pinfo ?: '—') ?></code></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="ec2-empty"><p>No active processes or agent unreachable.</p></div>
        <?php endif; ?>
    </div>
</div>

<!-- ═══ TAB: Databases ═══ -->
<div class="tab-content" id="t-databases">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">
            <span>Databases <span style="font-weight:400;color:var(--text-light);font-size:.8rem">(<?= count($databases) ?>)</span></span>
            <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="document.getElementById('create-db-form').style.display = document.getElementById('create-db-form').style.display === 'none' ? 'block' : 'none'">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Create Database
            </button>
        </div>

        <!-- Create DB form -->
        <div id="create-db-form" style="display:none;padding:.75rem;background:var(--bg-accent);border-radius:var(--radius);border:1px solid var(--border-light);margin-bottom:1rem">
            <form method="post" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="create_database">
                <div style="flex:1;min-width:200px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Database Name</label>
                    <input type="text" name="dbname" class="ec2-input" placeholder="my_database" required pattern="[a-zA-Z0-9_]+">
                </div>
                <div style="min-width:140px">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Character Set</label>
                    <select name="charset" class="ec2-input">
                        <option value="utf8mb4">utf8mb4</option>
                        <option value="utf8">utf8</option>
                        <option value="latin1">latin1</option>
                        <option value="ascii">ascii</option>
                    </select>
                </div>
                <button type="submit" class="ec2-btn ec2-btn-primary">Create</button>
                <button type="button" class="ec2-btn" onclick="document.getElementById('create-db-form').style.display='none'">Cancel</button>
            </form>
        </div>

        <?php if (count($databases) > 0): ?>
        <div class="ec2-grid-container">
            <table class="ec2-grid">
                <thead>
                    <tr>
                        <th>Database</th>
                        <th>Tables</th>
                        <th>Size (MB)</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($databases as $db):
                    $dname   = is_array($db) ? ($db['name'] ?? $db['Database'] ?? '') : $db;
                    $dtables = is_array($db) ? (int)($db['tables'] ?? $db['table_count'] ?? 0) : 0;
                    $dsize   = is_array($db) ? ($db['size_mb'] ?? $db['size'] ?? '—') : '—';
                ?>
                    <tr>
                        <td>
                            <a href="#" style="font-weight:600;text-decoration:none" onclick="event.preventDefault();showTables('<?= h($dname) ?>')">
                                <?= h($dname) ?>
                            </a>
                        </td>
                        <td><?= h($dtables) ?></td>
                        <td><?= h($dsize) ?></td>
                        <td style="white-space:nowrap">
                            <button class="ec2-btn ec2-btn-sm" style="font-size:.72rem" onclick="showTables('<?= h($dname) ?>')">Tables</button>
                            <button class="ec2-btn ec2-btn-sm ec2-btn-danger" style="font-size:.72rem" onclick="dropDatabase('<?= h($dname) ?>')">Drop</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="ec2-empty"><p>No databases found. Agent may be unreachable.</p></div>
        <?php endif; ?>
    </div>

    <!-- Tables/Columns detail panel -->
    <div class="card" id="db-detail-panel" style="display:none">
        <div class="card-header">
            <span id="db-detail-title">Tables</span>
            <button class="ec2-btn ec2-btn-sm" onclick="document.getElementById('db-detail-panel').style.display='none'">Close</button>
        </div>
        <div id="db-detail-content">
            <div class="ec2-loading">Loading...</div>
        </div>
    </div>
</div>

<!-- ═══ TAB: SQL Workspace ═══ -->
<div class="tab-content" id="t-sql">
    <div class="card">
        <div class="card-header">
            <span>SQL Workspace</span>
            <div style="display:flex;gap:.5rem;align-items:center">
                <select id="sql-db-select" class="ec2-input" style="width:auto;min-width:150px">
                    <option value="">-- Select Database --</option>
                    <?php foreach ($databases as $db):
                        $dname = is_array($db) ? ($db['name'] ?? $db['Database'] ?? '') : $db;
                    ?>
                        <option value="<?= h($dname) ?>"><?= h($dname) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div style="padding:1rem">
            <textarea id="sql-query" class="ec2-input" rows="12" style="font-family:var(--mono);font-size:.82rem;resize:vertical;margin-bottom:.5rem" placeholder="SELECT * FROM table_name LIMIT 100;"></textarea>
            <div style="display:flex;gap:.5rem;align-items:center;margin-bottom:1rem">
                <button class="ec2-btn ec2-btn-primary" onclick="executeSql()">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3"/></svg>
                    Execute
                </button>
                <button class="ec2-btn" onclick="document.getElementById('sql-query').value='';document.getElementById('sql-results').innerHTML=''">Clear</button>
                <button class="ec2-btn" id="sql-export-btn" style="display:none" onclick="exportCsv()">Export CSV</button>
                <span style="font-size:.72rem;color:var(--text-light)">Ctrl+Enter to execute</span>
            </div>
            <div id="sql-results"></div>
        </div>
    </div>
</div>

<!-- ═══ TAB: Users ═══ -->
<div class="tab-content" id="t-users">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">
            <span>Database Users <span style="font-weight:400;color:var(--text-light);font-size:.8rem">(<?= count($users) ?>)</span></span>
            <button class="ec2-btn ec2-btn-sm ec2-btn-primary" onclick="document.getElementById('create-user-form').style.display = document.getElementById('create-user-form').style.display === 'none' ? 'block' : 'none'">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Create User
            </button>
        </div>

        <!-- Create User form -->
        <div id="create-user-form" style="display:none;padding:.75rem;background:var(--bg-accent);border-radius:var(--radius);border:1px solid var(--border-light);margin-bottom:1rem">
            <form method="post">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="create_user">
                <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:.5rem">
                    <div style="flex:1;min-width:160px">
                        <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Username</label>
                        <input type="text" name="username" class="ec2-input" placeholder="username" required>
                    </div>
                    <div style="min-width:120px">
                        <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Host</label>
                        <input type="text" name="host" class="ec2-input" value="%" placeholder="%">
                    </div>
                    <div style="flex:1;min-width:160px">
                        <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.2rem">Password</label>
                        <input type="password" name="password" class="ec2-input" placeholder="Strong password" required>
                    </div>
                </div>
                <div style="margin-bottom:.5rem">
                    <label style="display:block;font-size:.78rem;font-weight:600;margin-bottom:.3rem">Privileges</label>
                    <div style="display:flex;gap:1rem;flex-wrap:wrap">
                        <?php foreach (['SELECT','INSERT','UPDATE','DELETE','CREATE','DROP','ALTER','INDEX','GRANT OPTION','ALL PRIVILEGES'] as $priv): ?>
                        <label style="font-size:.78rem;display:flex;align-items:center;gap:.3rem;cursor:pointer">
                            <input type="checkbox" name="privileges[]" value="<?= h($priv) ?>"> <?= h($priv) ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div style="display:flex;gap:.5rem">
                    <button type="submit" class="ec2-btn ec2-btn-primary">Create User</button>
                    <button type="button" class="ec2-btn" onclick="document.getElementById('create-user-form').style.display='none'">Cancel</button>
                </div>
            </form>
        </div>

        <?php if (count($users) > 0): ?>
        <div class="ec2-grid-container">
            <table class="ec2-grid">
                <thead>
                    <tr>
                        <th>Username</th>
                        <th>Host</th>
                        <th>Plugin</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u):
                    $uname = is_array($u) ? ($u['user'] ?? $u['User'] ?? $u['username'] ?? '') : $u;
                    $uhost = is_array($u) ? ($u['host'] ?? $u['Host'] ?? '%') : '%';
                    $uplugin = is_array($u) ? ($u['plugin'] ?? $u['authentication_string'] ?? '—') : '—';
                ?>
                    <tr>
                        <td style="font-weight:600"><?= h($uname) ?></td>
                        <td><code style="font-size:.75rem"><?= h($uhost) ?></code></td>
                        <td style="font-size:.78rem;color:var(--text-secondary)"><?= h($uplugin) ?></td>
                        <td>
                            <form method="post" style="display:inline" onsubmit="return confirm('Drop user <?= h($uname) ?>@<?= h($uhost) ?>? This cannot be undone.')">
                                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                                <input type="hidden" name="action" value="drop_user">
                                <input type="hidden" name="username" value="<?= h($uname) ?>">
                                <input type="hidden" name="host" value="<?= h($uhost) ?>">
                                <button type="submit" class="ec2-btn ec2-btn-sm ec2-btn-danger" style="font-size:.72rem">Drop</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
            <div class="ec2-empty"><p>No users found or agent unreachable.</p></div>
        <?php endif; ?>
    </div>
</div>

<!-- ═══ TAB: Replication ═══ -->
<div class="tab-content" id="t-replication">
    <div class="card" style="margin-bottom:1rem">
        <div class="card-header">Replication Status</div>
        <div class="grid-4" style="padding:.75rem">
            <div class="stat-card">
                <div class="stat-value" style="font-size:1rem">
                    <span class="badge <?= strtolower($repl_io_thread) === 'yes' ? 'badge-green' : 'badge-red' ?>"><?= h($repl_io_thread) ?></span>
                </div>
                <div class="stat-label">IO Thread</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="font-size:1rem">
                    <span class="badge <?= strtolower($repl_sql_thread) === 'yes' ? 'badge-green' : 'badge-red' ?>"><?= h($repl_sql_thread) ?></span>
                </div>
                <div class="stat-label">SQL Thread</div>
            </div>
            <div class="stat-card">
                <div class="stat-value"><?= h($repl_seconds_behind) ?></div>
                <div class="stat-label">Seconds Behind</div>
            </div>
            <div class="stat-card">
                <div class="stat-value" style="font-size:.72rem;word-break:break-all"><?= h(strlen($repl_gtid) > 40 ? substr($repl_gtid, 0, 37) . '...' : $repl_gtid) ?></div>
                <div class="stat-label">GTID Position</div>
            </div>
        </div>
        <?php if ($repl_last_error): ?>
        <div style="padding:.6rem 1rem;background:rgba(239,68,68,.08);border-top:1px solid var(--border-light);color:#ef4444;font-size:.82rem">
            <strong>Last Error:</strong> <?= h($repl_last_error) ?>
        </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-header">Replication Actions</div>
        <div style="padding:.75rem;display:flex;gap:.5rem;flex-wrap:wrap">
            <form method="post" style="display:inline">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="replication_action">
                <input type="hidden" name="verb" value="start">
                <button type="submit" class="ec2-btn ec2-btn-primary">Start Slave</button>
            </form>
            <form method="post" style="display:inline">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="replication_action">
                <input type="hidden" name="verb" value="stop">
                <button type="submit" class="ec2-btn">Stop Slave</button>
            </form>
            <form method="post" style="display:inline" onsubmit="return confirm('Skip current replication error?')">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="replication_action">
                <input type="hidden" name="verb" value="skip">
                <button type="submit" class="ec2-btn">Skip Error</button>
            </form>
            <form method="post" style="display:inline" onsubmit="return confirm('Reset slave position? This cannot be undone.')">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="replication_action">
                <input type="hidden" name="verb" value="reset">
                <button type="submit" class="ec2-btn ec2-btn-danger">Reset Slave</button>
            </form>
        </div>
    </div>
</div>

<!-- ═══ TAB: Backups ═══ -->
<div class="tab-content" id="t-backups">
    <div class="card">
        <div class="card-header">Trigger Database Backup</div>
        <div style="padding:1rem">
            <form method="post" style="display:flex;gap:.5rem;align-items:flex-end;flex-wrap:wrap">
                <input type="hidden" name="server" value="<?= h($cur_server) ?>">
                <input type="hidden" name="action" value="backup">
                <div style="flex:1;min-width:250px">
                    <label style="display:block;font-size:.82rem;font-weight:600;margin-bottom:.3rem">Database</label>
                    <select name="dbname" class="ec2-input" required>
                        <option value="">-- Select Database --</option>
                        <?php foreach ($databases as $db):
                            $dname = is_array($db) ? ($db['name'] ?? $db['Database'] ?? '') : $db;
                        ?>
                            <option value="<?= h($dname) ?>"><?= h($dname) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="ec2-btn ec2-btn-primary" onclick="return confirm('Create a backup of the selected database?')">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    Create Backup
                </button>
            </form>
            <p style="margin-top:.75rem;font-size:.78rem;color:var(--text-secondary)">
                Backups are created via <code>mysqldump</code> on the server. The resulting SQL file path and size will be shown upon completion.
            </p>
        </div>
    </div>
</div>

</main>

<script>
/* ── Tab switching ── */
document.querySelectorAll('.tab').forEach(function(t) {
    t.addEventListener('click', function() {
        document.querySelectorAll('.tab').forEach(function(x) { x.classList.remove('active'); });
        document.querySelectorAll('.tab-content').forEach(function(x) { x.classList.remove('active'); });
        t.classList.add('active');
        document.getElementById('t-' + t.dataset.t).classList.add('active');
    });
});

/* ── Show tables for a database ── */
function showTables(dbname) {
    var panel = document.getElementById('db-detail-panel');
    panel.style.display = 'block';
    document.getElementById('db-detail-title').textContent = 'Tables in: ' + dbname;
    document.getElementById('db-detail-content').innerHTML = '<div class="ec2-loading">Loading...</div>';

    fetch('https://<?= h($server_ip) ?>:9590/db/tables?database=' + encodeURIComponent(dbname), {
        headers: {'X-Agent-Token': 'DUMMY_STACKSMITH_APP_KEY_SET_VIA_VAULT'}
    }).then(function(r) { return r.json(); }).then(function(d) {
        var tables = d.tables || d || [];
        if (!Array.isArray(tables) || tables.length === 0) {
            document.getElementById('db-detail-content').innerHTML = '<div class="ec2-empty"><p>No tables found in ' + ssFmt.esc(dbname) + '</p></div>';
            return;
        }
        var h = '<div class="ec2-grid-container"><table class="ec2-grid"><thead><tr><th>Table</th><th>Engine</th><th>Rows</th><th>Size</th><th>Actions</th></tr></thead><tbody>';
        tables.forEach(function(t) {
            var tname = typeof t === 'string' ? t : (t.name || t.Name || t.TABLE_NAME || '');
            var engine = typeof t === 'object' ? (t.engine || t.Engine || '') : '';
            var rows = typeof t === 'object' ? (t.rows || t.Rows || t.TABLE_ROWS || '') : '';
            var size = typeof t === 'object' ? (t.size || t.data_length || '') : '';
            h += '<tr><td><a href="#" style="font-weight:600;text-decoration:none" onclick="event.preventDefault();showColumns(\'' + ssFmt.esc(dbname) + '\',\'' + ssFmt.esc(tname) + '\')">' + ssFmt.esc(tname) + '</a></td>';
            h += '<td style="font-size:.78rem">' + ssFmt.esc(engine) + '</td>';
            h += '<td>' + ssFmt.esc(rows) + '</td>';
            h += '<td style="font-size:.78rem">' + (size ? ssFmt(Number(size)) : '') + '</td>';
            h += '<td><button class="ec2-btn ec2-btn-sm" style="font-size:.72rem" onclick="showColumns(\'' + ssFmt.esc(dbname) + '\',\'' + ssFmt.esc(tname) + '\')">Columns</button></td></tr>';
        });
        h += '</tbody></table></div>';
        document.getElementById('db-detail-content').innerHTML = h;
    }).catch(function(e) {
        document.getElementById('db-detail-content').innerHTML = '<div class="ec2-empty"><p>Failed to load tables: ' + ssFmt.esc(e.message) + '</p></div>';
    });
}

/* ── Show columns for a table ── */
function showColumns(dbname, tname) {
    document.getElementById('db-detail-title').textContent = 'Columns in: ' + dbname + '.' + tname;
    document.getElementById('db-detail-content').innerHTML = '<div class="ec2-loading">Loading...</div>';

    fetch('https://<?= h($server_ip) ?>:9590/db/columns?database=' + encodeURIComponent(dbname) + '&table=' + encodeURIComponent(tname), {
        headers: {'X-Agent-Token': 'DUMMY_STACKSMITH_APP_KEY_SET_VIA_VAULT'}
    }).then(function(r) { return r.json(); }).then(function(d) {
        var cols = d.columns || d || [];
        if (!Array.isArray(cols) || cols.length === 0) {
            document.getElementById('db-detail-content').innerHTML = '<div class="ec2-empty"><p>No columns found</p></div>';
            return;
        }
        var h = '<div class="ec2-grid-container"><table class="ec2-grid"><thead><tr><th>Column</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th><th>Extra</th></tr></thead><tbody>';
        cols.forEach(function(c) {
            var cname = c.Field || c.name || c.COLUMN_NAME || '';
            var ctype = c.Type || c.type || c.COLUMN_TYPE || '';
            var cnull = c.Null || c.nullable || c.IS_NULLABLE || '';
            var ckey  = c.Key || c.key || c.COLUMN_KEY || '';
            var cdef  = c.Default !== undefined && c.Default !== null ? c.Default : (c.default_value || '');
            var cextra = c.Extra || c.extra || '';
            h += '<tr><td style="font-weight:600">' + ssFmt.esc(cname) + '</td>';
            h += '<td><code style="font-size:.75rem">' + ssFmt.esc(ctype) + '</code></td>';
            h += '<td>' + ssFmt.esc(cnull) + '</td>';
            h += '<td>' + (ckey ? '<span class="badge badge-amber">' + ssFmt.esc(ckey) + '</span>' : '') + '</td>';
            h += '<td style="font-size:.78rem">' + ssFmt.esc(cdef) + '</td>';
            h += '<td style="font-size:.78rem;color:var(--text-secondary)">' + ssFmt.esc(cextra) + '</td></tr>';
        });
        h += '</tbody></table></div>';
        document.getElementById('db-detail-content').innerHTML = h;
    }).catch(function(e) {
        document.getElementById('db-detail-content').innerHTML = '<div class="ec2-empty"><p>Failed to load columns: ' + ssFmt.esc(e.message) + '</p></div>';
    });
}

/* ── SQL Workspace ── */
var lastSqlResult = null;

function executeSql() {
    var db = document.getElementById('sql-db-select').value;
    var sql = document.getElementById('sql-query').value.trim();
    if (!sql) { ssToast('Enter a SQL query', 'error'); return; }

    document.getElementById('sql-results').innerHTML = '<div class="ec2-loading">Executing...</div>';
    document.getElementById('sql-export-btn').style.display = 'none';

    var body = {sql: sql};
    if (db) body.database = db;

    fetch('https://<?= h($server_ip) ?>:9590/db/query', {
        method: 'POST',
        headers: {
            'X-Agent-Token': 'DUMMY_STACKSMITH_APP_KEY_SET_VIA_VAULT',
            'Content-Type': 'application/json'
        },
        body: JSON.stringify(body)
    }).then(function(r) { return r.json(); }).then(function(d) {
        if (d.error) {
            document.getElementById('sql-results').innerHTML = '<div style="padding:.75rem;background:rgba(239,68,68,.08);border:1px solid rgba(239,68,68,.2);border-radius:6px;color:#ef4444;font-size:.82rem"><strong>Error:</strong> ' + ssFmt.esc(d.error) + '</div>';
            return;
        }

        var rows = d.rows || d.results || d.data || [];
        var cols = d.columns || d.fields || [];
        var affected = d.affected_rows || d.affected || null;

        if (affected !== null && (!rows || rows.length === 0)) {
            document.getElementById('sql-results').innerHTML = '<div style="padding:.75rem;background:rgba(34,197,94,.08);border:1px solid rgba(34,197,94,.2);border-radius:6px;color:#22c55e;font-size:.82rem">Query OK, ' + affected + ' rows affected</div>';
            return;
        }

        if (!rows || rows.length === 0) {
            document.getElementById('sql-results').innerHTML = '<div class="ec2-empty"><p>Query returned no results</p></div>';
            return;
        }

        /* Auto-detect columns from first row if not provided */
        if ((!cols || cols.length === 0) && rows.length > 0) {
            cols = Object.keys(rows[0]);
        }

        lastSqlResult = {columns: cols, rows: rows};
        document.getElementById('sql-export-btn').style.display = 'inline-flex';

        var h = '<div class="ec2-grid-container" style="max-height:500px;overflow:auto"><table class="ec2-grid"><thead><tr>';
        cols.forEach(function(c) { h += '<th>' + ssFmt.esc(typeof c === 'object' ? (c.name || c.Field || '') : c) + '</th>'; });
        h += '</tr></thead><tbody>';
        rows.forEach(function(r) {
            h += '<tr>';
            cols.forEach(function(c) {
                var key = typeof c === 'object' ? (c.name || c.Field || '') : c;
                var val = r[key];
                if (val === null) val = '<em style="color:var(--text-light)">NULL</em>';
                else val = ssFmt.esc(String(val));
                h += '<td style="font-size:.78rem">' + val + '</td>';
            });
            h += '</tr>';
        });
        h += '</tbody></table></div>';
        h += '<p style="font-size:.75rem;color:var(--text-secondary);padding:.5rem">' + rows.length + ' rows returned</p>';
        document.getElementById('sql-results').innerHTML = h;
    }).catch(function(e) {
        document.getElementById('sql-results').innerHTML = '<div style="padding:.75rem;background:rgba(239,68,68,.08);border:1px solid rgba(239,68,68,.2);border-radius:6px;color:#ef4444;font-size:.82rem">Request failed: ' + ssFmt.esc(e.message) + '</div>';
    });
}

/* ── Ctrl+Enter to execute ── */
document.getElementById('sql-query').addEventListener('keydown', function(e) {
    if (e.ctrlKey && e.key === 'Enter') { e.preventDefault(); executeSql(); }
});

/* ── Export CSV ── */
function exportCsv() {
    if (!lastSqlResult) return;
    var cols = lastSqlResult.columns.map(function(c) { return typeof c === 'object' ? (c.name || c.Field || '') : c; });
    var csv = cols.join(',') + '\n';
    lastSqlResult.rows.forEach(function(r) {
        csv += cols.map(function(c) {
            var val = r[c];
            if (val === null || val === undefined) return '';
            val = String(val).replace(/"/g, '""');
            return '"' + val + '"';
        }).join(',') + '\n';
    });
    var blob = new Blob([csv], {type: 'text/csv'});
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = 'query_results.csv';
    a.click();
    URL.revokeObjectURL(url);
    ssToast('CSV exported', '');
}

/* ── Drop database with confirmation ── */
function dropDatabase(dbname) {
    var confirm_name = prompt('Type the database name to confirm drop: ' + dbname);
    if (confirm_name !== dbname) {
        if (confirm_name !== null) ssToast('Name does not match', 'error');
        return;
    }
    var form = document.createElement('form');
    form.method = 'POST';
    form.innerHTML = '<input name="server" value="<?= h($cur_server) ?>"><input name="action" value="drop_database"><input name="dbname" value="' + ssFmt.esc(dbname) + '"><input name="confirm_name" value="' + ssFmt.esc(confirm_name) + '">';
    document.body.appendChild(form);
    form.submit();
}
</script>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
