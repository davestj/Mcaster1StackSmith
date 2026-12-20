<?php
/**
 * K8sApi — Kubernetes cluster management API
 * Endpoint: /api/k8s/v1/
 */

require_once __DIR__ . '/ApiBase.class.php';

class K8sApi extends ApiBase {

    private ?array $cluster = null;
    private string $kctl = '';
    private string $helmCmd = '';

    protected function handle(): void {
        // Load cluster context (except for cluster-level actions)
        if (!in_array($this->action, ['clusters', 'import-cluster', 'delete-cluster', 'create-cluster'])) {
            $cid = $this->paramInt('cid', 1);
            $this->cluster = db_row("SELECT * FROM k8s_clusters WHERE id=? AND is_active=1", [$cid]);
            if (!$this->cluster) { $this->error('Cluster not found', 404); return; }
            $kc = $this->cluster['kubeconfig_path'] ?? '/etc/kubernetes-mcaster1k8.yaml';
            $this->kctl = $this->kubectl($kc);
            $this->helmCmd = $this->helm($kc);
        }

        match ($this->action) {
            // ── Cluster management ──
            'clusters'          => $this->listClusters(),
            'cluster-info'      => $this->clusterInfo(),
            'import-cluster'    => $this->importCluster(),
            'delete-cluster'    => $this->deleteCluster(),
            'create-cluster'    => $this->createCluster(),

            // ── Read resources ──
            'nodes'             => $this->json(json_decode($this->exec("{$this->kctl} get nodes -o json") ?: '{"items":[]}', true)),
            'pods'              => $this->getPods(),
            'services'          => $this->json(json_decode($this->exec("{$this->kctl} get svc -A -o json") ?: '{"items":[]}', true)),
            'deployments'       => $this->json(json_decode($this->exec("{$this->kctl} get deployments -A -o json") ?: '{"items":[]}', true)),
            'statefulsets'      => $this->json(json_decode($this->exec("{$this->kctl} get statefulsets -A -o json") ?: '{"items":[]}', true)),
            'daemonsets'        => $this->json(json_decode($this->exec("{$this->kctl} get daemonsets -A -o json") ?: '{"items":[]}', true)),
            'namespaces'        => $this->json(json_decode($this->exec("{$this->kctl} get namespaces -o json") ?: '{"items":[]}', true)),
            'events'            => $this->getEvents(),
            'ingresses'         => $this->json(json_decode($this->exec("{$this->kctl} get ingress -A -o json") ?: '{"items":[]}', true)),
            'configmaps'        => $this->json(json_decode($this->exec("{$this->kctl} get configmaps -n " . escapeshellarg($this->param('ns', 'default')) . " -o json") ?: '{"items":[]}', true)),
            'secrets'           => $this->json(json_decode($this->exec("{$this->kctl} get secrets -n " . escapeshellarg($this->param('ns', 'default')) . " -o json") ?: '{"items":[]}', true)),
            'pvc'               => $this->json(json_decode($this->exec("{$this->kctl} get pvc -A -o json") ?: '{"items":[]}', true)),
            'storageclasses'    => $this->json(json_decode($this->exec("{$this->kctl} get storageclasses -o json") ?: '{"items":[]}', true)),
            'helm-releases'     => $this->json(json_decode($this->exec("{$this->helmCmd} list -A -o json") ?: '[]', true)),
            'pod-logs'          => $this->podLogs(),
            'describe'          => $this->describeResource(),
            'get-yaml'          => $this->getYaml(),
            'statefile'         => $this->stateFile(),

            // ── Write operations ──
            'scale'             => $this->scaleWorkload(),
            'restart'           => $this->restartWorkload(),
            'delete-pod'        => $this->deletePod(),
            'delete-resource'   => $this->deleteResource(),
            'cordon'            => $this->cordonNode(),
            'drain'             => $this->drainNode(),
            'apply-yaml'        => $this->applyYaml(),
            'create-deployment' => $this->createDeployment(),
            'create-service'    => $this->createService(),
            'create-namespace'  => $this->createNamespace(),
            'helm-install'      => $this->helmInstall(),
            'helm-uninstall'    => $this->helmUninstall(),
            'helm-rollback'     => $this->helmRollback(),

            default => $this->error('unknown action: ' . $this->action),
        };
    }

    // ── Cluster management ──

    private function listClusters(): void {
        $this->json(db_rows("SELECT * FROM k8s_clusters ORDER BY is_active DESC, name"));
    }

    private function clusterInfo(): void {
        $v = json_decode($this->exec("{$this->kctl} version -o json --client=false") ?: '{}', true);
        $n = $this->exec("{$this->kctl} get nodes --no-headers");
        $this->json([
            'version' => $v['serverVersion']['gitVersion'] ?? '?',
            'nodes_total' => count(array_filter(explode("\n", trim($n)))),
            'nodes_ready' => substr_count($n, ' Ready'),
            'pod_count' => (int)trim($this->exec("{$this->kctl} get pods -A --no-headers | wc -l")),
            'svc_count' => (int)trim($this->exec("{$this->kctl} get svc -A --no-headers | wc -l")),
            'ns_count' => (int)trim($this->exec("{$this->kctl} get ns --no-headers | wc -l")),
            'api_endpoint' => $this->cluster['api_server_url'],
            'collected_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function importCluster(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $yaml = $this->paramRequired('kubeconfig'); if (!$yaml) return;
        $url = $this->param('api_url', '');

        $path = "/opt/stacksmith/etc/kubeconfig-" . preg_replace('/[^a-zA-Z0-9_-]/', '', $name) . ".yaml";
        file_put_contents($path, $yaml);
        chmod($path, 0600);

        if (!$url && preg_match('/server:\s*(\S+)/', $yaml, $m)) $url = $m[1];

        db_run("INSERT INTO k8s_clusters (name,context,api_server_url,kubeconfig_path,auth_type,is_active) VALUES (?,?,?,?,'kubeconfig',1) ON DUPLICATE KEY UPDATE api_server_url=VALUES(api_server_url),kubeconfig_path=VALUES(kubeconfig_path),is_active=1",
            [$name, $name, $url, $path]);

        $test = $this->exec("KUBECONFIG=" . escapeshellarg($path) . " /usr/bin/kubectl cluster-info --request-timeout=5s");
        $ok = str_contains($test, 'running');
        if ($ok) db_run("UPDATE k8s_clusters SET last_ping=NOW() WHERE name=?", [$name]);

        $this->audit('k8s.import', 'cluster', $name, "Import: $url");
        $this->json(['ok' => $ok, 'name' => $name, 'path' => $path, 'test' => $test]);
    }

    private function deleteCluster(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramInt('id');
        db_run("UPDATE k8s_clusters SET is_active=0 WHERE id=?", [$id]);
        $this->ok();
    }

    private function createCluster(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;

        $config = [
            'name'           => $this->paramRequired('name'),
            'hypervisor'     => $this->paramRequired('hypervisor'),
            'k8s_version'    => $this->param('k8s_version', 'v1.32'),
            'cni'            => $this->param('cni', 'flannel'),
            'pod_cidr'       => $this->param('pod_cidr', '10.244.0.0/16'),
            'service_cidr'   => $this->param('service_cidr', '10.96.0.0/12'),
            'admin_ram_gb'   => $this->paramInt('admin_ram_gb', 8),
            'admin_cpu'      => $this->paramInt('admin_cpu', 4),
            'worker_count'   => $this->paramInt('worker_count', 3),
            'worker_ram_gb'  => $this->paramInt('worker_ram_gb', 6),
            'worker_cpu'     => $this->paramInt('worker_cpu', 4),
            'disk_gb'        => $this->paramInt('disk_gb', 60),
            'template'       => $this->param('template', ''),
            'join_ad'        => $this->param('join_ad', 'yes'),
            'install_agent'  => $this->param('install_agent', 'yes'),
            'deploy_pki'     => $this->param('deploy_pki', 'yes'),
        ];

        if (!$config['name'] || !$config['hypervisor']) return;

        // Register as pending cluster
        db_run("INSERT INTO k8s_clusters (name, context, api_server_url, kubeconfig_path, auth_type, is_active) VALUES (?, ?, 'pending', '', 'kubeconfig', 0)",
            [$config['name'], $config['name']]);
        $clusterId = db_last_id();

        $this->audit('k8s.create_cluster', 'cluster', $config['name'], json_encode($config));
        $this->ok([
            'message' => "Cluster '{$config['name']}' creation queued",
            'cluster_id' => $clusterId,
            'config' => $config,
            'status' => 'queued',
        ]);
    }

    // ── Read resources ──

    private function getPods(): void {
        $ns = $this->param('ns', '');
        $cmd = $ns ? "{$this->kctl} get pods -n " . escapeshellarg($ns) . " -o json" : "{$this->kctl} get pods -A -o json";
        $this->json(json_decode($this->exec($cmd) ?: '{"items":[]}', true));
    }

    private function getEvents(): void {
        $ns = $this->param('ns', '');
        $cmd = ($ns ? "{$this->kctl} get events -n " . escapeshellarg($ns) : "{$this->kctl} get events -A") . " --sort-by=.lastTimestamp -o json";
        $this->json(json_decode($this->exec($cmd) ?: '{"items":[]}', true));
    }

    private function podLogs(): void {
        $ns = escapeshellarg($this->param('ns', 'default'));
        $name = escapeshellarg($this->param('name', ''));
        $tail = $this->paramInt('tail', 100);
        $this->json(['logs' => $this->exec("{$this->kctl} logs -n $ns $name --tail=$tail")]);
    }

    private function describeResource(): void {
        $kind = escapeshellarg($this->param('kind', 'pod'));
        $name = escapeshellarg($this->param('name', ''));
        $ns = escapeshellarg($this->param('ns', 'default'));
        $this->json(['describe' => $this->exec("{$this->kctl} describe $kind $name -n $ns")]);
    }

    private function getYaml(): void {
        $kind = escapeshellarg($this->param('kind', 'pod'));
        $name = escapeshellarg($this->param('name', ''));
        $ns = escapeshellarg($this->param('ns', 'default'));
        $this->json(['yaml' => $this->exec("{$this->kctl} get $kind $name -n $ns -o yaml")]);
    }

    private function stateFile(): void {
        $sf = '/home/dstjohn/00_ansible_playbooks/mcaster1k8-cluster-state.yaml';
        $this->json(['content' => file_exists($sf) ? file_get_contents($sf) : 'Not found']);
    }

    // ── Write operations ──

    private function scaleWorkload(): void {
        if (!$this->requirePost()) return;
        $kind = escapeshellarg($this->param('kind', 'deployment'));
        $name = escapeshellarg($this->param('name', ''));
        $ns = escapeshellarg($this->param('namespace', 'default'));
        $replicas = $this->paramInt('replicas', 1);
        $o = $this->exec("{$this->kctl} scale $kind/$name -n $ns --replicas=$replicas");
        $this->audit('k8s.scale', $this->param('kind', ''), $this->param('name', ''), "replicas=$replicas");
        $this->output($o);
    }

    private function restartWorkload(): void {
        if (!$this->requirePost()) return;
        $kind = escapeshellarg($this->param('kind', 'deployment'));
        $name = escapeshellarg($this->param('name', ''));
        $ns = escapeshellarg($this->param('namespace', 'default'));
        $this->output($this->exec("{$this->kctl} rollout restart $kind/$name -n $ns"));
    }

    private function deletePod(): void {
        if (!$this->requirePost()) return;
        $name = escapeshellarg($this->param('name', ''));
        $ns = escapeshellarg($this->param('namespace', 'default'));
        $this->output($this->exec("{$this->kctl} delete pod $name -n $ns"));
    }

    private function deleteResource(): void {
        if (!$this->requirePost()) return;
        $kind = escapeshellarg($this->param('kind', ''));
        $name = escapeshellarg($this->param('name', ''));
        $ns = escapeshellarg($this->param('namespace', 'default'));
        $this->output($this->exec("{$this->kctl} delete $kind $name -n $ns"));
    }

    private function cordonNode(): void {
        if (!$this->requirePost()) return;
        $node = escapeshellarg($this->param('node', ''));
        $a = $this->param('action', 'cordon') === 'uncordon' ? 'uncordon' : 'cordon';
        $this->output($this->exec("{$this->kctl} $a $node"));
    }

    private function drainNode(): void {
        if (!$this->requirePost()) return;
        $node = escapeshellarg($this->param('node', ''));
        $this->output($this->exec("{$this->kctl} drain $node --ignore-daemonsets --delete-emptydir-data --force --timeout=120s"));
    }

    private function applyYaml(): void {
        if (!$this->requirePost()) return;
        $yaml = $this->paramRequired('yaml'); if (!$yaml) return;
        $t = tempnam('/tmp', 'ss_');
        file_put_contents($t, $yaml);
        $o = $this->exec("{$this->kctl} apply -f " . escapeshellarg($t));
        unlink($t);
        $this->audit('k8s.apply', 'yaml', 'inline', substr($o, -100));
        $this->output($o);
    }

    private function createDeployment(): void {
        if (!$this->requirePost()) return;
        $name = $this->param('name', '');
        $ns = $this->param('namespace', 'default');
        $image = $this->param('image', 'nginx:alpine');
        $replicas = $this->paramInt('replicas', 1);
        $port = $this->paramInt('port', 80);

        $y = "apiVersion: apps/v1\nkind: Deployment\nmetadata:\n  name: $name\n  namespace: $ns\nspec:\n  replicas: $replicas\n  selector:\n    matchLabels:\n      app: $name\n  template:\n    metadata:\n      labels:\n        app: $name\n    spec:\n      containers:\n      - name: $name\n        image: $image\n        ports:\n        - containerPort: $port";
        $t = tempnam('/tmp', 'ss_');
        file_put_contents($t, $y);
        $o = $this->exec("{$this->kctl} apply -f " . escapeshellarg($t));
        unlink($t);
        $this->audit('k8s.create_deployment', 'deployment', $name, $image);
        $this->output($o);
    }

    private function createService(): void {
        if (!$this->requirePost()) return;
        $name = $this->param('name', '');
        $ns = $this->param('namespace', 'default');
        $type = $this->param('type', 'ClusterIP');
        $port = $this->paramInt('port', 80);
        $targetPort = $this->paramInt('targetPort', 80);
        $selector = $this->param('selector', $name);

        $y = "apiVersion: v1\nkind: Service\nmetadata:\n  name: $name\n  namespace: $ns\nspec:\n  type: $type\n  ports:\n  - port: $port\n    targetPort: $targetPort\n  selector:\n    app: $selector";
        $t = tempnam('/tmp', 'ss_');
        file_put_contents($t, $y);
        $o = $this->exec("{$this->kctl} apply -f " . escapeshellarg($t));
        unlink($t);
        $this->audit('k8s.create_service', 'service', $name, $type);
        $this->output($o);
    }

    private function createNamespace(): void {
        if (!$this->requirePost()) return;
        $name = escapeshellarg($this->param('name', ''));
        $this->output($this->exec("{$this->kctl} create namespace $name"));
    }

    private function helmInstall(): void {
        if (!$this->requirePost()) return;
        $release = escapeshellarg($this->param('release', ''));
        $chart = escapeshellarg($this->param('chart', ''));
        $ns = escapeshellarg($this->param('namespace', 'default'));
        $this->output($this->exec("{$this->helmCmd} upgrade --install $release $chart -n $ns --create-namespace --wait --timeout 5m"));
    }

    private function helmUninstall(): void {
        if (!$this->requirePost()) return;
        $release = escapeshellarg($this->param('release', ''));
        $ns = escapeshellarg($this->param('namespace', 'default'));
        $this->output($this->exec("{$this->helmCmd} uninstall $release -n $ns"));
    }

    private function helmRollback(): void {
        if (!$this->requirePost()) return;
        $release = escapeshellarg($this->param('release', ''));
        $ns = escapeshellarg($this->param('namespace', 'default'));
        $rev = $this->paramInt('revision', 0);
        $this->output($this->exec("{$this->helmCmd} rollback $release $rev -n $ns"));
    }
}
