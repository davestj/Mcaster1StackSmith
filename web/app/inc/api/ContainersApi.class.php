<?php
/**
 * ContainersApi — Podman container + registry management
 * Endpoint: /api/containers/v1/
 */
require_once __DIR__ . '/ApiBase.class.php';

class ContainersApi extends ApiBase {

    private string $podmanSock = '/run/podman/podman.sock';
    private string $registryUrl = 'https://registry.mcaster1.local:5000';

    protected function handle(): void {
        match ($this->action) {
            // Containers
            'list'          => $this->listContainers(),
            'inspect'       => $this->inspectContainer(),
            'start'         => $this->containerAction('start'),
            'stop'          => $this->containerAction('stop'),
            'restart'       => $this->containerAction('restart'),
            'remove'        => $this->removeContainer(),
            'logs'          => $this->containerLogs(),
            'stats'         => $this->containerStats(),

            // Images
            'images'        => $this->listImages(),
            'pull-image'    => $this->pullImage(),
            'remove-image'  => $this->removeImage(),
            'tag-image'     => $this->tagImage(),
            'push-image'    => $this->pushImage(),

            // Registry (MC1R)
            'registry-catalog'  => $this->registryCatalog(),
            'registry-tags'     => $this->registryTags(),
            'registry-delete'   => $this->registryDelete(),
            'registry-info'     => $this->registryInfo(),
            'registry-all'      => $this->registryAll(),
            'run-container'     => $this->runContainer(),
            'registry-pull-deploy' => $this->pullTagPushDeploy(),
            'search-hub'    => $this->searchDockerHub(),

            // Volumes
            'volumes'       => $this->listVolumes(),
            'create-volume' => $this->createVolume(),
            'remove-volume' => $this->removeVolume(),

            // Networks
            'networks'      => $this->listNetworks(),

            default => $this->error('unknown action: ' . $this->action),
        };
    }

    // ── Podman API helper ──

    private function podman(string $method, string $endpoint, string $body = ''): array {
        $raw = $this->exec("sudo curl -s --unix-socket {$this->podmanSock} -X $method " .
            ($body ? "-H 'Content-Type: application/json' -d " . escapeshellarg($body) . " " : "") .
            "'http://localhost/v4.0.0/libpod{$endpoint}'");
        return json_decode($raw, true) ?? [];
    }

    // ── Containers ──

    private function listContainers(): void {
        $all = $this->param('all', '1');
        $containers = $this->podman('GET', "/containers/json?all=" . ($all ? 'true' : 'false'));
        $result = [];
        foreach ($containers as $c) {
            $names = is_array($c['Names'] ?? null) ? $c['Names'] : [$c['Names'] ?? ''];
            $ports = [];
            foreach (($c['Ports'] ?? []) as $p) {
                if (isset($p['hostPort']) && $p['hostPort'] > 0) {
                    $ports[] = ($p['hostIP'] ?? '0.0.0.0') . ':' . $p['hostPort'] . '->' . ($p['containerPort'] ?? '') . '/' . ($p['protocol'] ?? 'tcp');
                }
            }
            $result[] = [
                'id' => substr($c['Id'] ?? '', 0, 12),
                'name' => ltrim($names[0] ?? '', '/'),
                'image' => $c['Image'] ?? '',
                'state' => $c['State'] ?? 'unknown',
                'status' => $c['Status'] ?? '',
                'created' => $c['Created'] ?? 0,
                'ports' => $ports,
                'mounts' => count($c['Mounts'] ?? []),
            ];
        }
        $this->json(['containers' => $result, 'total' => count($result)]);
    }

    private function inspectContainer(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $this->json($this->podman('GET', "/containers/" . escapeshellarg($id) . "/json"));
    }

    private function containerAction(string $action): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $this->podman('POST', "/containers/$id/$action");
        $this->audit("container.$action", 'container', $id, '');
        $this->ok(['action' => $action, 'container' => $id]);
    }

    private function removeContainer(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $force = $this->param('force', 'true');
        $this->podman('DELETE', "/containers/$id?force=$force");
        $this->audit('container.remove', 'container', $id, '');
        $this->ok(['removed' => $id]);
    }

    private function containerLogs(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $tail = $this->paramInt('tail', 100);
        $logs = $this->exec("sudo podman logs --tail=$tail " . escapeshellarg($id));
        $this->json(['logs' => $logs, 'container' => $id]);
    }

    private function containerStats(): void {
        $id = $this->paramRequired('id'); if (!$id) return;
        $stats = $this->podman('GET', "/containers/$id/stats?stream=false");
        $this->json($stats);
    }

    // ── Images ──

    private function listImages(): void {
        $images = $this->podman('GET', '/images/json');
        $result = [];
        foreach ($images as $img) {
            $names = $img['RepoTags'] ?? $img['Names'] ?? [];
            $repo = ''; $tag = '';
            if ($names) {
                $parts = explode(':', $names[0]);
                $repo = $parts[0] ?? '';
                $tag = $parts[1] ?? 'latest';
            }
            $result[] = [
                'id' => substr($img['Id'] ?? '', 0, 12),
                'repo' => $repo,
                'tag' => $tag,
                'size' => $img['Size'] ?? 0,
                'created' => $img['Created'] ?? 0,
            ];
        }
        $this->json(['images' => $result, 'total' => count($result)]);
    }

    private function pullImage(): void {
        if (!$this->requirePost()) return;
        $image = $this->paramRequired('image'); if (!$image) return;
        $o = $this->exec("sudo podman pull " . escapeshellarg($image));
        $this->audit('image.pull', 'image', $image, '');
        $this->output($o);
    }

    private function removeImage(): void {
        if (!$this->requirePost()) return;
        $id = $this->paramRequired('id'); if (!$id) return;
        $o = $this->exec("sudo podman rmi " . escapeshellarg($id));
        $this->audit('image.remove', 'image', $id, '');
        $this->output($o);
    }

    private function tagImage(): void {
        if (!$this->requirePost()) return;
        $source = $this->paramRequired('source'); if (!$source) return;
        $target = $this->paramRequired('target'); if (!$target) return;
        $o = $this->exec("sudo podman tag " . escapeshellarg($source) . " " . escapeshellarg($target));
        $this->audit('image.tag', 'image', $source, "tagged as $target");
        $this->output($o);
    }

    private function pushImage(): void {
        if (!$this->requirePost()) return;
        $image = $this->paramRequired('image'); if (!$image) return;
        $o = $this->exec("sudo podman push --tls-verify=false " . escapeshellarg($image));
        $this->audit('image.push', 'image', $image, '');
        $this->output($o);
    }

    // ── Registry (MC1R) ──

    private function registryCatalog(): void {
        $raw = $this->exec("curl -s {$this->registryUrl}/v2/_catalog");
        $catalog = json_decode($raw, true) ?? ['repositories' => []];
        // Get tags for each repo
        $repos = [];
        foreach ($catalog['repositories'] as $r) {
            $tagsRaw = $this->exec("curl -s {$this->registryUrl}/v2/" . urlencode($r) . "/tags/list");
            $tags = json_decode($tagsRaw, true);
            $repos[] = [
                'name' => $r,
                'tags' => $tags['tags'] ?? [],
                'tag_count' => count($tags['tags'] ?? []),
            ];
        }
        $this->json(['repositories' => $repos, 'total' => count($repos), 'endpoint' => $this->registryUrl]);
    }

    private function registryTags(): void {
        $repo = $this->paramRequired('repo'); if (!$repo) return;
        $raw = $this->exec("curl -s {$this->registryUrl}/v2/" . urlencode($repo) . "/tags/list");
        $this->json(json_decode($raw, true) ?? ['tags' => []]);
    }

    private function registryDelete(): void {
        if (!$this->requirePost()) return;
        $repo = $this->paramRequired('repo'); if (!$repo) return;
        $tag = $this->paramRequired('tag'); if (!$tag) return;
        // Get digest first
        $digest = trim($this->exec("curl -s -H 'Accept: application/vnd.docker.distribution.manifest.v2+json' -I {$this->registryUrl}/v2/$repo/manifests/$tag 2>&1 | grep -i Docker-Content-Digest | awk '{print \$2}'"));
        if ($digest) {
            $this->exec("curl -s -X DELETE {$this->registryUrl}/v2/$repo/manifests/$digest");
            $this->audit('registry.delete', 'image', "$repo:$tag", '');
            $this->ok(['deleted' => "$repo:$tag"]);
        } else {
            $this->error("Could not find digest for $repo:$tag");
        }
    }

    private function registryInfo(): void {
        $v2 = $this->exec("curl -s {$this->registryUrl}/v2/");
        $catalog = json_decode($this->exec("curl -s {$this->registryUrl}/v2/_catalog"), true);
        $this->json([
            'endpoint' => $this->registryUrl,
            'dns' => ['registry.mcaster1.local', 'ecr.mcaster1.local'],
            'port' => 5000,
            'protocol' => 'HTTP',
            'tls' => false,
            'repositories' => count($catalog['repositories'] ?? []),
            'healthy' => ($v2 === '{}'),
        ]);
    }

    // ── Volumes ──

    private function listVolumes(): void {
        $this->json($this->podman('GET', '/volumes'));
    }

    private function createVolume(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $result = $this->podman('POST', '/volumes/create', json_encode(['Name' => $name]));
        $this->audit('volume.create', 'volume', $name, '');
        $this->json($result);
    }

    private function removeVolume(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $this->podman('DELETE', "/volumes/$name");
        $this->audit('volume.remove', 'volume', $name, '');
        $this->ok(['removed' => $name]);
    }

    // ── Networks ──

    private function listNetworks(): void {
        $this->json($this->podman('GET', '/networks'));
    }

    // ── Multi-Registry ──

    private function registryAll(): void {
        $endpoints = [
            ['name' => 'ecr.mcaster1.local', 'url' => 'https://ecr.mcaster1.local:5000', 'host' => 'mc1desktop', 'ip' => '10.3.3.179'],
            ['name' => 'ecr-kvm1.mcaster1.local', 'url' => 'https://ecr-kvm1.mcaster1.local:5000', 'host' => 'mc1-kvm-1', 'ip' => '10.3.3.228'],
            ['name' => 'ecr-git.mcaster1.local', 'url' => 'https://ecr-git.mcaster1.local:5000', 'host' => 'gitlocal', 'ip' => '10.3.3.16'],
        ];
        $result = [];
        foreach ($endpoints as $ep) {
            $catalog = json_decode($this->exec("sudo curl -sk {$ep['url']}/v2/_catalog"), true);
            $repos = [];
            foreach (($catalog['repositories'] ?? []) as $r) {
                $tags = json_decode($this->exec("sudo curl -sk {$ep['url']}/v2/$r/tags/list"), true);
                $repos[] = ['name' => $r, 'tags' => $tags['tags'] ?? [], 'tag_count' => count($tags['tags'] ?? [])];
            }
            $healthy = $this->exec("sudo curl -sk -o /dev/null -w '%{http_code}' {$ep['url']}/v2/") === '200';
            $result[] = array_merge($ep, ['healthy' => $healthy, 'repositories' => $repos, 'repo_count' => count($repos)]);
        }
        $this->json(['endpoints' => $result, 'total_endpoints' => count($result), 'total_repos' => array_sum(array_column($result, 'repo_count'))]);
    }

    // ── Run Container from Image ──

    private function runContainer(): void {
        if (!$this->requirePost()) return;
        $image = $this->paramRequired('image'); if (!$image) return;
        $name = $this->param('name', '');
        $ports = $this->param('ports', ''); // e.g. "8080:80"
        $env = $this->param('env', []); // array of KEY=VALUE
        $detach = $this->param('detach', true);
        $restart = $this->param('restart', 'always');

        $cmd = "sudo podman run -d --restart=$restart";
        if ($name) $cmd .= " --name " . escapeshellarg($name);
        if ($ports) $cmd .= " -p " . escapeshellarg($ports);
        if (is_array($env)) foreach ($env as $e) $cmd .= " -e " . escapeshellarg($e);
        $cmd .= " " . escapeshellarg($image);

        $o = $this->exec($cmd);
        $this->audit('container.run', 'container', $name ?: $image, "image=$image ports=$ports");
        $this->json(['output' => $o, 'container_id' => substr(trim($o), 0, 12)]);
    }

    // ── Pull + Tag + Push + Deploy in one shot ──

    private function pullTagPushDeploy(): void {
        if (!$this->requirePost()) return;
        $source = $this->paramRequired('source'); if (!$source) return;
        $ecrHost = $this->param('ecr', 'ecr.mcaster1.local:5000');
        $repoTag = $this->paramRequired('repo_tag'); if (!$repoTag) return;
        $deploy = $this->param('deploy', false); // deploy as container after push
        $deployName = $this->param('deploy_name', '');
        $deployPorts = $this->param('deploy_ports', '');

        $steps = [];

        // Pull
        $steps[] = ['step' => 'pull', 'output' => $this->exec("sudo podman pull " . escapeshellarg($source))];

        // Tag
        $target = "$ecrHost/$repoTag";
        $this->exec("sudo podman tag " . escapeshellarg($source) . " " . escapeshellarg($target));
        $steps[] = ['step' => 'tag', 'target' => $target];

        // Push
        $steps[] = ['step' => 'push', 'output' => $this->exec("sudo podman push --tls-verify=false " . escapeshellarg($target))];

        // Deploy
        if ($deploy && $deployName) {
            $cmd = "sudo podman run -d --restart=always --name " . escapeshellarg($deployName);
            if ($deployPorts) $cmd .= " -p " . escapeshellarg($deployPorts);
            $cmd .= " " . escapeshellarg($target);
            $steps[] = ['step' => 'deploy', 'output' => $this->exec($cmd)];
        }

        $this->audit('ecr.pull_push_deploy', 'image', $repoTag, "source=$source ecr=$ecrHost deploy=$deploy");
        $this->json(['steps' => $steps, 'image' => $target]);
    }


    private function searchDockerHub(): void {
        $query = $this->paramRequired('q'); if (!$query) return;
        $limit = $this->paramInt('limit', 15);
        $raw = $this->exec("curl -s 'https://hub.docker.com/v2/search/repositories/?query=" . urlencode($query) . "&page_size=$limit'");
        $data = json_decode($raw, true);
        $results = [];
        foreach (($data['results'] ?? []) as $r) {
            $results[] = [
                'name' => $r['repo_name'] ?? '',
                'description' => substr($r['short_description'] ?? '', 0, 120),
                'stars' => $r['star_count'] ?? 0,
                'official' => $r['is_official'] ?? false,
                'pulls' => $r['pull_count'] ?? 0,
            ];
        }
        $this->json(['results' => $results, 'total' => count($results), 'query' => $query]);
    }

}
