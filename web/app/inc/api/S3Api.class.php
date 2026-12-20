<?php
/**
 * S3Api — MC1OS (MinIO S3-compatible) object storage management
 * Endpoint: /api/s3/v1/
 */
require_once __DIR__ . '/ApiBase.class.php';

class S3Api extends ApiBase {

    private string $mc = 'sudo podman exec minio mc';

    protected function handle(): void {
        match ($this->action) {
            'buckets'       => $this->listBuckets(),
            'objects'       => $this->listObjects(),
            'bucket-info'   => $this->bucketInfo(),
            'create-bucket' => $this->createBucket(),
            'delete-bucket' => $this->deleteBucket(),
            'upload'        => $this->uploadObject(),
            'delete-object' => $this->deleteObject(),
            'presign'       => $this->presignUrl(),
            'server-info'   => $this->serverInfo(),
            'disk-usage'    => $this->diskUsage(),
            'policies'      => $this->listPolicies(),
            'bucket-policy' => $this->getBucketPolicy(),
            'set-policy'    => $this->setBucketPolicy(),
            'versioning'    => $this->getVersioning(),
            'set-versioning'=> $this->setVersioning(),
            'events'        => $this->getEvents(),
'users'         => $this->listUsers(),            'create-user'   => $this->createUser(),            'delete-user'   => $this->deleteUser(),            'access-keys'   => $this->listAccessKeys(),            'create-access-key' => $this->createAccessKey(),            'delete-access-key' => $this->deleteAccessKey(),            'iam-policies'  => $this->listIamPolicies(),            'create-policy' => $this->createIamPolicy(),            'set-user-policy' => $this->setUserPolicy(),            'lifecycle'     => $this->getLifecycle(),            'set-lifecycle' => $this->setLifecycle(),            'replication'   => $this->getReplication(),            'encryption'    => $this->getEncryption(),            'set-encryption'=> $this->setEncryption(),            'tags'          => $this->getTags(),            'set-tags'      => $this->setTags(),            'quota'         => $this->getQuota(),            'set-quota'     => $this->setQuota(),            'retention'     => $this->getRetention(),            'set-retention' => $this->setRetention(),            'notifications' => $this->getNotifications(),            'metrics'       => $this->getMetrics(),            'server-config' => $this->getServerConfig(),            'set-config'    => $this->setServerConfig(),            'trace'         => $this->getTrace(),            'heal'          => $this->startHeal(),            'service'       => $this->serviceAction(),            'mirror'        => $this->mirrorBucket(),            'copy'          => $this->copyObject(),            'stat'          => $this->statObject(),            'tree'          => $this->treeBucket(),            'find'          => $this->findObjects(),
            default         => $this->error('unknown action: ' . $this->action),
        };
    }

    private function mc(string $cmd): string {
        return $this->exec("{$this->mc} $cmd");
    }

    private function listBuckets(): void {
        $raw = $this->mc("ls lab/ --json");
        $buckets = [];
        foreach (explode("\n", trim($raw)) as $line) {
            $d = json_decode($line, true);
            if ($d && isset($d['key'])) {
                $name = rtrim($d['key'], '/');
                $du = $this->mc("du lab/$name --json");
                $duData = json_decode($du, true);
                $buckets[] = [
                    'name' => $name,
                    'lastModified' => $d['lastModified'] ?? '',
                    'size' => $duData['size'] ?? 0,
                    'objects' => $duData['objectsCount'] ?? 0,
                ];
            }
        }
        $this->json(['buckets' => $buckets, 'total' => count($buckets)]);
    }

    private function listObjects(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        if (!preg_match('/^[a-zA-Z0-9._-]+$/', $bucket)) { $this->error('invalid bucket'); return; }
        $prefix = $this->param('prefix', '');
        $path = "lab/$bucket/" . ($prefix ? "$prefix" : '');
        $raw = $this->mc("ls " . escapeshellarg($path) . " --json");
        $objects = [];
        foreach (explode("\n", trim($raw)) as $line) {
            $d = json_decode($line, true);
            if ($d && isset($d['key'])) {
                $objects[] = [
                    'key' => $d['key'],
                    'size' => $d['size'] ?? 0,
                    'lastModified' => $d['lastModified'] ?? '',
                    'type' => ($d['type'] ?? '') === 'folder' ? 'folder' : 'file',
                    'etag' => $d['etag'] ?? '',
                ];
            }
        }
        $this->json(['bucket' => $bucket, 'prefix' => $prefix, 'objects' => $objects, 'total' => count($objects)]);
    }

    private function bucketInfo(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $du = json_decode($this->mc("du lab/$bucket --json"), true);
        $ver = $this->mc("version info lab/$bucket");
        $policy = $this->mc("anonymous get-json lab/$bucket 2>/dev/null");
        $this->json([
            'bucket' => $bucket,
            'size' => $du['size'] ?? 0,
            'objects' => $du['objectsCount'] ?? 0,
            'versioning' => str_contains($ver, 'enabled') ? 'enabled' : 'suspended',
            'policy' => $policy ?: 'none',
        ]);
    }

    private function createBucket(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $name)) { $this->error('invalid bucket name'); return; }
        $o = $this->mc("mb lab/$name");
        $this->audit('s3.create_bucket', 'bucket', $name, '');
        $this->output($o);
    }

    private function deleteBucket(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $force = $this->param('force', false);
        $o = $this->mc($force ? "rb --force lab/$name" : "rb lab/$name");
        $this->audit('s3.delete_bucket', 'bucket', $name, $force ? 'force' : '');
        $this->output($o);
    }

    private function deleteObject(): void {
        if (!$this->requirePost()) return;
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $key = $this->paramRequired('key'); if (!$key) return;
        $path = "lab/$bucket/$key";
        $o = $this->mc("rm " . escapeshellarg($path));
        $this->audit('s3.delete_object', 'object', "$bucket/$key", '');
        $this->output($o);
    }

    private function presignUrl(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $key = $this->paramRequired('key'); if (!$key) return;
        $expiry = $this->param('expiry', '1h');
        $url = trim($this->mc("share download --expire=$expiry lab/$bucket/$key"));
        $this->json(['url' => $url, 'bucket' => $bucket, 'key' => $key, 'expiry' => $expiry]);
    }

    private function uploadObject(): void {
        if (!$this->requirePost()) return;
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $key = $this->paramRequired('key'); if (!$key) return;
        $content = $this->param('content', '');
        if (!$content) { $this->error('content required'); return; }
        $tmp = tempnam('/tmp', 'ss_s3_');
        file_put_contents($tmp, $content);
        $o = $this->mc("cp $tmp lab/$bucket/$key");
        unlink($tmp);
        $this->audit('s3.upload', 'object', "$bucket/$key", strlen($content) . ' bytes');
        $this->output($o);
    }

    private function serverInfo(): void {
        $info = $this->mc("admin info lab/ 2>/dev/null");
        $buckets = count(explode("\n", trim($this->mc("ls lab/ 2>/dev/null"))));
        $this->json([
            'endpoint' => 'https://s3.bthlcorp.local',
            'dns' => ['s3.bthlcorp.local', 's3.mcaster1.local'],
            'region' => 'bthlcorp-lab-1',
            'buckets' => $buckets,
            'raw_info' => $info,
        ]);
    }

    private function diskUsage(): void {
        $raw = $this->mc("du lab/ --json");
        $this->json(json_decode($raw, true) ?? ['size' => 0]);
    }

    private function listPolicies(): void {
        $raw = $this->mc("admin policy list lab/ 2>/dev/null");
        $policies = array_filter(array_map('trim', explode("\n", $raw)));
        $this->json(['policies' => $policies]);
    }

    private function getBucketPolicy(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $raw = $this->mc("anonymous get-json lab/$bucket 2>/dev/null");
        $this->json(['bucket' => $bucket, 'policy' => $raw ?: 'none']);
    }

    private function setBucketPolicy(): void {
        if (!$this->requirePost()) return;
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $access = $this->param('access', 'none'); // none, download, upload, public
        $o = $this->mc("anonymous set $access lab/$bucket");
        $this->audit('s3.set_policy', 'bucket', $bucket, "access=$access");
        $this->output($o);
    }

    private function getVersioning(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $raw = $this->mc("version info lab/$bucket");
        $this->json(['bucket' => $bucket, 'versioning' => str_contains($raw, 'enabled') ? 'enabled' : 'suspended', 'raw' => $raw]);
    }

    private function setVersioning(): void {
        if (!$this->requirePost()) return;
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $enabled = $this->param('enabled', true);
        $o = $this->mc("version " . ($enabled ? "enable" : "suspend") . " lab/$bucket");
        $this->audit('s3.versioning', 'bucket', $bucket, $enabled ? 'enabled' : 'suspended');
        $this->output($o);
    }

    private function getEvents(): void {
        $bucket = $this->param('bucket', '');
        $raw = $this->mc("event list lab/" . ($bucket ? "$bucket" : '') . " 2>/dev/null");
        $this->json(['events' => $raw ?: 'No event notifications configured']);
    }

    // ═══ IAM Users ═══

    private function listUsers(): void {
        $raw = $this->mc("admin user list lab/ --json 2>/dev/null");
        $users = [];
        foreach (explode("\n", trim($raw)) as $line) {
            $d = json_decode($line, true);
            if ($d && isset($d['accessKey'])) $users[] = $d;
        }
        $this->json(['users' => $users, 'total' => count($users)]);
    }

    private function createUser(): void {
        if (!$this->requirePost()) return;
        $access = $this->paramRequired('access_key'); if (!$access) return;
        $secret = $this->paramRequired('secret_key'); if (!$secret) return;
        $o = $this->mc("admin user add lab/ " . escapeshellarg($access) . " " . escapeshellarg($secret));
        $this->audit('s3.create_user', 'user', $access, '');
        $this->output($o);
    }

    private function deleteUser(): void {
        if (!$this->requirePost()) return;
        $access = $this->paramRequired('access_key'); if (!$access) return;
        $o = $this->mc("admin user remove lab/ " . escapeshellarg($access));
        $this->audit('s3.delete_user', 'user', $access, '');
        $this->output($o);
    }

    // ═══ Access Keys (Service Accounts) ═══

    private function listAccessKeys(): void {
        $raw = $this->mc("admin accesskey list lab/ --json 2>/dev/null");
        $keys = [];
        foreach (explode("\n", trim($raw)) as $line) {
            $d = json_decode($line, true);
            if ($d) $keys[] = $d;
        }
        $this->json(['access_keys' => $keys, 'total' => count($keys)]);
    }

    private function createAccessKey(): void {
        if (!$this->requirePost()) return;
        $name = $this->param('name', '');
        $desc = $this->param('description', '');
        $cmd = "admin accesskey create lab/";
        if ($name) $cmd .= " --name " . escapeshellarg($name);
        if ($desc) $cmd .= " --description " . escapeshellarg($desc);
        $raw = $this->mc("$cmd --json 2>/dev/null");
        $result = json_decode($raw, true);
        $this->audit('s3.create_access_key', 'access_key', $name ?: 'auto', '');
        $this->json($result ?: ['output' => $raw]);
    }

    private function deleteAccessKey(): void {
        if (!$this->requirePost()) return;
        $key = $this->paramRequired('access_key'); if (!$key) return;
        $o = $this->mc("admin accesskey remove lab/ " . escapeshellarg($key));
        $this->audit('s3.delete_access_key', 'access_key', $key, '');
        $this->output($o);
    }

    // ═══ IAM Policies ═══

    private function listIamPolicies(): void {
        $raw = $this->mc("admin policy list lab/ --json 2>/dev/null");
        $policies = [];
        foreach (explode("\n", trim($raw)) as $line) {
            $d = json_decode($line, true);
            if ($d && isset($d['policy'])) $policies[] = $d;
        }
        if (empty($policies)) {
            $raw2 = $this->mc("admin policy list lab/ 2>/dev/null");
            foreach (explode("\n", trim($raw2)) as $p) {
                if (trim($p)) $policies[] = ['policy' => trim($p)];
            }
        }
        $this->json(['policies' => $policies, 'total' => count($policies)]);
    }

    private function createIamPolicy(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $policy_json = $this->paramRequired('policy'); if (!$policy_json) return;
        $tmp = tempnam('/tmp', 'ss_pol_');
        file_put_contents($tmp, $policy_json);
        // Copy into container
        $this->exec("sudo podman cp $tmp minio:/tmp/policy.json");
        $o = $this->mc("admin policy create lab/ " . escapeshellarg($name) . " /tmp/policy.json");
        unlink($tmp);
        $this->audit('s3.create_policy', 'policy', $name, '');
        $this->output($o);
    }

    private function setUserPolicy(): void {
        if (!$this->requirePost()) return;
        $user = $this->paramRequired('user'); if (!$user) return;
        $policy = $this->paramRequired('policy'); if (!$policy) return;
        $o = $this->mc("admin policy attach lab/ " . escapeshellarg($policy) . " --user " . escapeshellarg($user));
        $this->audit('s3.set_user_policy', 'user', $user, "policy=$policy");
        $this->output($o);
    }

    // ═══ Lifecycle (ILM) ═══

    private function getLifecycle(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $raw = $this->mc("ilm rule list lab/$bucket --json 2>/dev/null");
        $rules = [];
        foreach (explode("\n", trim($raw)) as $line) {
            $d = json_decode($line, true);
            if ($d) $rules[] = $d;
        }
        $this->json(['bucket' => $bucket, 'rules' => $rules, 'total' => count($rules)]);
    }

    private function setLifecycle(): void {
        if (!$this->requirePost()) return;
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $expiry = $this->paramInt('expiry_days', 0);
        $prefix = $this->param('prefix', '');
        $cmd = "ilm rule add lab/$bucket";
        if ($expiry > 0) $cmd .= " --expire-days $expiry";
        if ($prefix) $cmd .= " --prefix " . escapeshellarg($prefix);
        $o = $this->mc($cmd);
        $this->audit('s3.set_lifecycle', 'bucket', $bucket, "expiry=$expiry prefix=$prefix");
        $this->output($o);
    }

    // ═══ Encryption ═══

    private function getEncryption(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $raw = $this->mc("encrypt info lab/$bucket 2>/dev/null");
        $this->json(['bucket' => $bucket, 'encryption' => trim($raw) ?: 'none']);
    }

    private function setEncryption(): void {
        if (!$this->requirePost()) return;
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $algo = $this->param('algorithm', 'sse-s3');
        $o = $this->mc("encrypt set $algo lab/$bucket");
        $this->audit('s3.set_encryption', 'bucket', $bucket, "algo=$algo");
        $this->output($o);
    }

    // ═══ Tags ═══

    private function getTags(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $key = $this->param('key', '');
        $path = "lab/$bucket" . ($key ? "/$key" : '');
        $raw = $this->mc("tag list $path --json 2>/dev/null");
        $this->json(json_decode($raw, true) ?: ['tags' => []]);
    }

    private function setTags(): void {
        if (!$this->requirePost()) return;
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $tags = $this->paramRequired('tags'); if (!$tags) return;
        $key = $this->param('key', '');
        $path = "lab/$bucket" . ($key ? "/$key" : '');
        $o = $this->mc("tag set $path " . escapeshellarg($tags));
        $this->audit('s3.set_tags', 'bucket', $bucket, "tags=$tags");
        $this->output($o);
    }

    // ═══ Quota ═══

    private function getQuota(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $raw = $this->mc("quota info lab/$bucket --json 2>/dev/null");
        $this->json(json_decode($raw, true) ?: ['quota' => 'none']);
    }

    private function setQuota(): void {
        if (!$this->requirePost()) return;
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $size = $this->paramRequired('size'); if (!$size) return;
        $type = $this->param('type', 'hard');
        $o = $this->mc("quota set lab/$bucket --size $size --type $type");
        $this->audit('s3.set_quota', 'bucket', $bucket, "size=$size type=$type");
        $this->output($o);
    }

    // ═══ Retention (Object Locking) ═══

    private function getRetention(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $raw = $this->mc("retention info lab/$bucket --json 2>/dev/null");
        $this->json(json_decode($raw, true) ?: ['retention' => 'none']);
    }

    private function setRetention(): void {
        if (!$this->requirePost()) return;
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $mode = $this->param('mode', 'compliance');
        $days = $this->paramInt('days', 30);
        $o = $this->mc("retention set --default $mode lab/$bucket --expire-days $days");
        $this->audit('s3.set_retention', 'bucket', $bucket, "mode=$mode days=$days");
        $this->output($o);
    }

    // ═══ Event Notifications ═══

    private function getNotifications(): void {
        $bucket = $this->param('bucket', '');
        $path = $bucket ? "lab/$bucket" : "lab/";
        $raw = $this->mc("event list $path --json 2>/dev/null");
        $events = [];
        foreach (explode("\n", trim($raw)) as $line) {
            $d = json_decode($line, true);
            if ($d) $events[] = $d;
        }
        $this->json(['events' => $events ?: [], 'raw' => trim($raw ?: 'none')]);
    }

    // ═══ Metrics (Prometheus) ═══

    private function getMetrics(): void {
        $type = $this->param('type', 'cluster');
        $raw = $this->exec("sudo curl -s http://127.0.0.1:9000/minio/v2/metrics/$type 2>/dev/null | head -100");
        $this->json(['type' => $type, 'metrics' => $raw]);
    }

    // ═══ Server Config ═══

    private function getServerConfig(): void {
        $raw = $this->mc("admin config get lab/ 2>/dev/null");
        $this->json(['config' => $raw]);
    }

    private function setServerConfig(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $key = $this->paramRequired('key'); if (!$key) return;
        $value = $this->paramRequired('value'); if (!$value) return;
        $o = $this->mc("admin config set lab/ " . escapeshellarg("$key $value"));
        $this->audit('s3.set_config', 'config', $key, $value);
        $this->output($o);
    }

    // ═══ Trace / Debug ═══

    private function getTrace(): void {
        $raw = $this->mc("admin trace lab/ --json 2>/dev/null | head -20");
        $this->json(['trace' => $raw]);
    }

    // ═══ Heal ═══

    private function startHeal(): void {
        if (!$this->requirePost()) return;
        $bucket = $this->param('bucket', '');
        $cmd = $bucket ? "admin heal lab/$bucket --json 2>/dev/null | head -5" : "admin heal lab/ --json 2>/dev/null | head -5";
        $raw = $this->mc($cmd);
        $this->json(['heal' => $raw]);
    }

    // ═══ Service Management ═══

    private function serviceAction(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $action = $this->param('service_action', 'status');
        if (!in_array($action, ['restart', 'stop'])) { $this->error('invalid action'); return; }
        $o = $this->mc("admin service $action lab/");
        $this->audit('s3.service', 'minio', $action, '');
        $this->output($o);
    }

    // ═══ Replication ═══

    private function getReplication(): void {
        $bucket = $this->param('bucket', '');
        if ($bucket) {
            $raw = $this->mc("replicate status lab/$bucket --json 2>/dev/null");
        } else {
            $raw = $this->mc("admin replicate status lab/ --json 2>/dev/null");
        }
        $this->json(json_decode($raw, true) ?: ['replication' => 'not configured']);
    }

    // ═══ Object Operations ═══

    private function copyObject(): void {
        if (!$this->requirePost()) return;
        $source = $this->paramRequired('source'); if (!$source) return;
        $target = $this->paramRequired('target'); if (!$target) return;
        $o = $this->mc("cp lab/$source lab/$target");
        $this->audit('s3.copy', 'object', $source, "to $target");
        $this->output($o);
    }

    private function statObject(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $key = $this->paramRequired('key'); if (!$key) return;
        $raw = $this->mc("stat lab/$bucket/$key --json 2>/dev/null");
        $this->json(json_decode($raw, true) ?: ['error' => 'not found']);
    }

    private function treeBucket(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $depth = $this->paramInt('depth', 3);
        $raw = $this->mc("tree --depth $depth lab/$bucket 2>/dev/null");
        $this->json(['bucket' => $bucket, 'tree' => $raw]);
    }

    private function findObjects(): void {
        $bucket = $this->paramRequired('bucket'); if (!$bucket) return;
        $pattern = $this->param('pattern', '*');
        $raw = $this->mc("find lab/$bucket --name " . escapeshellarg($pattern) . " --json 2>/dev/null | head -50");
        $objects = [];
        foreach (explode("\n", trim($raw)) as $line) {
            $d = json_decode($line, true);
            if ($d) $objects[] = $d;
        }
        $this->json(['bucket' => $bucket, 'pattern' => $pattern, 'objects' => $objects]);
    }

    // ═══ Mirror (Sync) ═══

    private function mirrorBucket(): void {
        if (!$this->requirePost()) return;
        $source = $this->paramRequired('source'); if (!$source) return;
        $target = $this->paramRequired('target'); if (!$target) return;
        $o = $this->mc("mirror lab/$source lab/$target --json 2>/dev/null | tail -3");
        $this->audit('s3.mirror', 'bucket', $source, "to $target");
        $this->output($o);
    }

}
