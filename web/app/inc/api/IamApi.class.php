<?php
/**
 * IamApi — Active Directory / Samba LDAP management
 * Endpoint: /api/iam/v1/
 */
require_once __DIR__ . '/ApiBase.class.php';

class IamApi extends ApiBase {

    private function adUser(): string { return $this->vault('stacksmith/ad', 'username', 'Administrator'); }
    private function adPass(): string { return $this->vault('stacksmith/ad', 'password'); }

    protected function handle(): void {
        match ($this->action) {
            'users'         => $this->listUsers(),
            'groups'        => $this->listGroups(),
            'computers'     => $this->listComputers(),
            'domain'        => $this->domainInfo(),
            'ou'            => $this->listOUs(),
            'spn'           => $this->listSPNs(),
            'add-user'      => $this->addUser(),
            'disable-user'  => $this->toggleUser(),
            'delete-user'   => $this->deleteUser(),
            'reset-password'=> $this->resetPassword(),
            'add-group'     => $this->addGroup(),
            'add-to-group'  => $this->addToGroup(),
            'remove-from-group' => $this->removeFromGroup(),
            default         => $this->error('unknown action: ' . $this->action),
        };
    }

    private function stool(string $cmd): string {
        return $this->exec("sudo samba-tool $cmd");
    }

    private function listUsers(): void {
        $raw = $this->stool("user list");
        $users = array_filter(array_map('trim', explode("\n", $raw)));
        $detailed = [];
        foreach ($users as $u) {
            $info = $this->stool("user show " . escapeshellarg($u));
            $data = ['username' => $u];
            if (preg_match('/displayName:\s*(.+)/', $info, $m)) $data['displayName'] = trim($m[1]);
            if (preg_match('/mail:\s*(.+)/', $info, $m)) $data['email'] = trim($m[1]);
            if (preg_match('/memberOf:\s*(.+)/', $info, $m)) $data['memberOf'] = trim($m[1]);
            if (preg_match('/userAccountControl:\s*(\d+)/', $info, $m)) $data['uac'] = (int)$m[1];
            $data['enabled'] = !isset($data['uac']) || !($data['uac'] & 2);
            $detailed[] = $data;
        }
        $this->json(['users' => $detailed, 'count' => count($detailed)]);
    }

    private function listGroups(): void {
        $raw = $this->stool("group list");
        $groups = array_filter(array_map('trim', explode("\n", $raw)));
        $detailed = [];
        foreach ($groups as $g) {
            $members = trim($this->stool("group listmembers " . escapeshellarg($g)));
            $detailed[] = [
                'name' => $g,
                'members' => $members ? explode("\n", $members) : [],
                'member_count' => $members ? count(explode("\n", $members)) : 0,
            ];
        }
        $this->json(['groups' => $detailed, 'count' => count($detailed)]);
    }

    private function listComputers(): void {
        $raw = $this->stool("computer list");
        $computers = array_filter(array_map('trim', explode("\n", $raw)));
        $this->json(['computers' => $computers, 'count' => count($computers)]);
    }

    private function domainInfo(): void {
        $level = trim($this->stool("domain level show"));
        $info = $this->stool("domain info 127.0.0.1");
        $fsmo = $this->stool("fsmo show");
        $this->json(['level' => $level, 'info' => $info, 'fsmo' => $fsmo]);
    }

    private function listOUs(): void {
        $raw = $this->exec("sudo ldbsearch -H /var/lib/samba/private/sam.ldb '(objectClass=organizationalUnit)' dn 2>/dev/null");
        $ous = [];
        foreach (explode("\n", $raw) as $line) {
            if (preg_match('/^dn:\s*(.+)/', $line, $m)) $ous[] = trim($m[1]);
        }
        $this->json(['ous' => $ous, 'count' => count($ous)]);
    }

    private function listSPNs(): void {
        $raw = $this->stool("spn list '*'");
        $this->json(['spns' => $raw]);
    }

    private function addUser(): void {
        if (!$this->requirePost()) return;
        $username = $this->paramRequired('username'); if (!$username) return;
        $password = $this->paramRequired('password'); if (!$password) return;
        $givenname = $this->param('givenname', '');
        $surname = $this->param('surname', '');
        $cmd = "user create " . escapeshellarg($username) . " " . escapeshellarg($password);
        if ($givenname) $cmd .= " --given-name=" . escapeshellarg($givenname);
        if ($surname) $cmd .= " --surname=" . escapeshellarg($surname);
        $o = $this->stool($cmd);
        $this->audit('ad.create_user', 'user', $username, '');
        $this->output($o);
    }

    private function toggleUser(): void {
        if (!$this->requirePost()) return;
        $username = $this->paramRequired('username'); if (!$username) return;
        $action = $this->param('toggle_action', 'disable');
        $o = $this->stool("user $action " . escapeshellarg($username));
        $this->audit("ad.{$action}_user", 'user', $username, '');
        $this->output($o);
    }

    private function deleteUser(): void {
        if (!$this->requirePost()) return;
        if (!$this->requireAdmin()) return;
        $username = $this->paramRequired('username'); if (!$username) return;
        $o = $this->stool("user delete " . escapeshellarg($username));
        $this->audit('ad.delete_user', 'user', $username, '');
        $this->output($o);
    }

    private function resetPassword(): void {
        if (!$this->requirePost()) return;
        $username = $this->paramRequired('username'); if (!$username) return;
        $password = $this->paramRequired('password'); if (!$password) return;
        $o = $this->stool("user setpassword " . escapeshellarg($username) . " --newpassword=" . escapeshellarg($password));
        $this->audit('ad.reset_password', 'user', $username, '');
        $this->output($o);
    }

    private function addGroup(): void {
        if (!$this->requirePost()) return;
        $name = $this->paramRequired('name'); if (!$name) return;
        $o = $this->stool("group add " . escapeshellarg($name));
        $this->audit('ad.create_group', 'group', $name, '');
        $this->output($o);
    }

    private function addToGroup(): void {
        if (!$this->requirePost()) return;
        $group = $this->paramRequired('group'); if (!$group) return;
        $member = $this->paramRequired('member'); if (!$member) return;
        $o = $this->stool("group addmembers " . escapeshellarg($group) . " " . escapeshellarg($member));
        $this->audit('ad.add_to_group', 'group', $group, "member=$member");
        $this->output($o);
    }

    private function removeFromGroup(): void {
        if (!$this->requirePost()) return;
        $group = $this->paramRequired('group'); if (!$group) return;
        $member = $this->paramRequired('member'); if (!$member) return;
        $o = $this->stool("group removemembers " . escapeshellarg($group) . " " . escapeshellarg($member));
        $this->audit('ad.remove_from_group', 'group', $group, "member=$member");
        $this->output($o);
    }
}
