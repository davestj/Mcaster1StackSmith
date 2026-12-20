<?php
$page_id = 'iam'; $page_title = 'IAM & Active Directory';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-security.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>IAM & Active Directory</h1><p>Samba AD DC — bthlcorp.local</p></div>

<div class="grid-4" style="margin-bottom:1rem">
<div class="stat-card"><div class="stat-value" id="iam-users">--</div><div class="stat-label">AD Users</div></div>
<div class="stat-card"><div class="stat-value" id="iam-groups">--</div><div class="stat-label">Groups</div></div>
<div class="stat-card"><div class="stat-value" id="iam-computers">--</div><div class="stat-label">Computers</div></div>
<div class="stat-card"><div class="stat-value">desktop</div><div class="stat-label" style="font-size:.68rem">Domain Controller</div></div>
</div>

<div class="tabs">
<button class="tab active" data-t="users">Users</button>
<button class="tab" data-t="groups">Groups</button>
<button class="tab" data-t="computers">Computers</button>
<button class="tab" data-t="domain">Domain Info</button>
<button class="tab" data-t="create">Create User</button>
</div>

<div class="tab-content active" id="t-users"><div class="card"><div class="card-header">AD Users <button class="btn btn-sm btn-ghost" onclick="loadAdUsers()">Refresh</button></div><div id="ad-users">Loading...</div></div></div>
<div class="tab-content" id="t-groups"><div class="card"><div class="card-header">AD Groups <button class="btn btn-sm btn-ghost" onclick="loadAdGroups()">Refresh</button></div><div id="ad-groups">Loading...</div></div></div>
<div class="tab-content" id="t-computers"><div class="card"><div class="card-header">Domain Computers <button class="btn btn-sm btn-ghost" onclick="loadAdComputers()">Refresh</button></div><div id="ad-computers">Loading...</div></div></div>
<div class="tab-content" id="t-domain"><div class="card"><div class="card-header">Domain Information</div><div id="ad-domain">Loading...</div></div></div>
<div class="tab-content" id="t-create"><div class="card"><div class="card-header">Create AD User</div>
<form onsubmit="event.preventDefault();createAdUser()" style="padding:.8rem;display:grid;grid-template-columns:1fr 1fr;gap:.8rem">
<div><label style="font-size:.78rem;color:var(--text-secondary)">Username</label><input id="cu-user" required style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Password</label><input id="cu-pass" type="password" required minlength="8" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">First Name</label><input id="cu-first" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Last Name</label><input id="cu-last" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div style="grid-column:1/-1"><button type="submit" class="btn btn-primary">Create User</button> <span id="cu-result" style="font-size:.82rem;margin-left:.5rem"></span></div>
</form></div></div>

<script>
var IA='/api/iam/v1/?action=';
var cTab='users';

document.querySelectorAll('.tab').forEach(function(t){t.addEventListener('click',function(){
    document.querySelectorAll('.tab').forEach(function(x){x.classList.remove('active');});
    document.querySelectorAll('.tab-content').forEach(function(x){x.classList.remove('active');});
    t.classList.add('active'); cTab=t.dataset.t;
    document.getElementById('t-'+cTab).classList.add('active');
    if(cTab==='users') loadAdUsers();
    if(cTab==='groups') loadAdGroups();
    if(cTab==='computers') loadAdComputers();
    if(cTab==='domain') loadAdDomain();
});});

function iamFetch(action){return fetch(IA+action,{credentials:'same-origin'}).then(function(r){return r.ok?r.json():null;}).catch(function(){return null;});}
function iamPost(action,data){return fetch(IA+action,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(data),credentials:'same-origin'}).then(function(r){return r.ok?r.json():null;}).catch(function(){return null;});}

function loadAdUsers(){
    iamFetch('users').then(function(d){
        if(!d){document.getElementById('ad-users').innerHTML='<p style="color:var(--red);padding:1rem">Failed to load users</p>';return;}
        document.getElementById('iam-users').textContent=d.count;
        var h='<table><tr><th>Username</th><th>Display Name</th><th>Email</th><th>Status</th><th>Actions</th></tr>';
        d.users.forEach(function(u){
            var enabled=u.enabled!==false;
            h+='<tr><td><strong>'+u.username+'</strong></td><td>'+(u.displayName||'')+'</td><td>'+(u.email||'')+'</td>';
            h+='<td><span class="badge '+(enabled?'badge-green':'badge-red')+'">'+(enabled?'Enabled':'Disabled')+'</span></td>';
            h+='<td><button class="btn btn-xs btn-ghost" data-toggle-user="'+u.username+'" data-enabled="'+enabled+'">'+(enabled?'Disable':'Enable')+'</button>';
            h+=' <button class="btn btn-xs btn-ghost" data-reset-pw="'+u.username+'">Reset PW</button></td></tr>';
        });
        h+='</table>';
        document.getElementById('ad-users').innerHTML=h;
        document.querySelectorAll('[data-toggle-user]').forEach(function(b){
            b.addEventListener('click',function(){
                var usr=this.dataset.toggleUser;
                var act=this.dataset.enabled==='true'?'disable':'enable';
                if(!confirm(act+' user '+usr+'?')) return;
                iamPost('disable-user',{username:usr,toggle_action:act}).then(function(){loadAdUsers();});
            });
        });
        document.querySelectorAll('[data-reset-pw]').forEach(function(b){
            b.addEventListener('click',function(){
                var usr=this.dataset.resetPw;
                var pw=prompt('New password for '+usr+':');
                if(!pw) return;
                iamPost('reset-password',{username:usr,password:pw}).then(function(r){ssToast(r&&r.output||'Done','');});
            });
        });
    });
}

function loadAdGroups(){
    iamFetch('groups').then(function(d){
        if(!d){document.getElementById('ad-groups').innerHTML='<p style="color:var(--red);padding:1rem">Failed</p>';return;}
        document.getElementById('iam-groups').textContent=d.count;
        var h='<table><tr><th>Group</th><th>Members</th><th>Actions</th></tr>';
        d.groups.forEach(function(g){
            h+='<tr><td><strong>'+g.name+'</strong></td><td id="grp-'+g.name.replace(/[^a-zA-Z0-9]/g,'_')+'"><em style="color:var(--text-secondary);font-size:.78rem">click Show</em></td><td><button class="btn btn-xs btn-ghost" data-show-members="'+g.name+'">Show</button></td></tr>';
        });
        h+='</table>';
        document.getElementById('ad-groups').innerHTML=h;
        document.querySelectorAll('[data-show-members]').forEach(function(b){
            b.addEventListener('click',function(){
                var grp=this.dataset.showMembers;
                var cell=document.getElementById('grp-'+grp.replace(/[^a-zA-Z0-9]/g,'_'));
                if(cell) cell.innerHTML='<em style="color:var(--text-secondary);font-size:.78rem">loading...</em>';
                iamFetch('group-members&group='+encodeURIComponent(grp)).then(function(d){
                    if(cell && d) cell.innerHTML='<span style="font-size:.78rem">'+d.members.join(', ')+'</span> <span class="badge badge-gray">'+d.count+'</span>';
                });
            });
        });
    });
}

function loadAdComputers(){
    iamFetch('computers').then(function(d){
        if(!d) return;
        document.getElementById('iam-computers').textContent=d.count;
        var h='<table><tr><th>Computer Name</th></tr>';
        d.computers.forEach(function(c){h+='<tr><td><code>'+c+'</code></td></tr>';});
        h+='</table><p style="font-size:.75rem;color:var(--text-secondary);padding:.5rem">'+d.count+' computers joined to domain</p>';
        document.getElementById('ad-computers').innerHTML=h;
    });
}

function loadAdDomain(){
    iamFetch('domain').then(function(d){
        if(!d) return;
        document.getElementById('ad-domain').innerHTML='<pre style="padding:1rem;font-size:.82rem;line-height:1.6;background:var(--bg-accent);border-radius:8px">=== Domain Level ===\n'+d.level+'\n\n=== Domain Info ===\n'+d.info+'\n\n=== FSMO Roles ===\n'+d.fsmo+'</pre>';
    });
}

function createAdUser(){
    var body={
        username:document.getElementById('cu-user').value,
        password:document.getElementById('cu-pass').value,
        givenname:document.getElementById('cu-first').value,
        surname:document.getElementById('cu-last').value,
    };
    iamPost('add-user',body).then(function(r){
        document.getElementById('cu-result').innerHTML=r?'<span style="color:var(--dnas-green)">'+(r.output||'Created')+'</span>':'<span style="color:var(--red)">Failed</span>';
        loadAdUsers();
    });
}

window.addEventListener('load',function(){loadAdUsers();});
</script>
<style>.tab-content{display:none;}.tab-content.active{display:block;}</style>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
