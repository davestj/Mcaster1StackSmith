<?php
$page_id = 'containers'; $page_title = 'MC1 Containers & Registry (MC1R)';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
require_once __DIR__ . "/app/inc/infra-hosts.php";
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-cicd.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>MC1 Containers & Registry (MC1R)</h1><p>Podman container management + private container registry at <code><?= h(infraSetting("registry_endpoint", "ecr.mcaster1.local:5000")) ?></code></p></div>

<div class="tabs">
<button class="tab active" data-t="containers">Containers</button>
<button class="tab" data-t="images">Images</button>
<button class="tab" data-t="registry">Registry (MC1R)</button>
<button class="tab" data-t="volumes">Volumes</button>
<button class="tab" data-t="networks">Networks</button>
</div>

<div class="tab-content active" id="t-containers">
<div class="card"><div class="card-header">Running Containers <button class="btn btn-sm btn-ghost" onclick="loadContainers()">Refresh</button></div><div id="ct-list">Loading...</div></div>
</div>

<div class="tab-content" id="t-images">
<div style="margin-bottom:.8rem"><button class="btn btn-primary btn-sm" onclick="let i=prompt('Pull image (e.g. nginx:alpine):');if(i)P('pull-image',{image:i}).then(r=>{ssToast(r?.output?.substring(0,80)||'Pulled','');loadImages();})">Pull Image</button>
<button class="btn btn-ghost btn-sm" onclick="let s=prompt('Source image:');if(!s)return;let t=prompt('Tag as (e.g. <?= h(infraSetting("registry_endpoint", "ecr.mcaster1.local:5000")) ?>/myapp:v1):');if(t)P('tag-image',{source:s,target:t}).then(r=>{ssToast(r?.output||'Tagged','');loadImages();})">Tag</button>
<button class="btn btn-ghost btn-sm" onclick="let i=prompt('Push image (must be tagged for registry):');if(i)P('push-image',{image:i}).then(r=>{ssToast(r?.output?.substring(0,80)||'Pushed','');})">Push to MC1R</button>
</div>
<div class="card"><div class="card-header">Local Images</div><div id="img-list">Loading...</div></div>
</div>

<div class="tab-content" id="t-registry">
<div class="grid-2" style="margin-bottom:1rem">
<div class="stat-card"><div class="stat-value" id="ecr-repos">--</div><div class="stat-label">Repositories</div></div>
<div class="stat-card"><div class="stat-value">ecr.mcaster1.local</div><div class="stat-label" style="font-size:.68rem">Endpoint (port 5000)</div></div>
</div>
<div class="card"><div class="card-header">Registry Repositories <button class="btn btn-sm btn-ghost" onclick="loadRegistry()">Refresh</button></div><div id="ecr-list">Loading...</div>
<div style="padding:.8rem;border-top:1px solid var(--border-light)">
<p style="font-size:.82rem;color:var(--text-secondary);margin-bottom:.5rem"><strong>Push an image to MC1R:</strong></p>
<pre style="background:var(--bg-accent);padding:.6rem;border-radius:6px;font-size:.78rem;line-height:1.6">podman tag myapp:latest <?= h(infraSetting("registry_endpoint", "ecr.mcaster1.local:5000")) ?>/myapp:latest
podman push --tls-verify=false <?= h(infraSetting("registry_endpoint", "ecr.mcaster1.local:5000")) ?>/myapp:latest</pre>
<p style="font-size:.78rem;color:var(--text-secondary);margin-top:.5rem">DNS aliases: <code>registry.mcaster1.local</code>, <code>ecr.mcaster1.local</code>, <code>containers.mcaster1.local</code> — all resolve to <code>10.3.3.179:5000</code></p>
</div></div>
</div>

<div class="tab-content" id="t-volumes"><div class="card"><div class="card-header">Volumes <button class="btn btn-primary btn-sm" onclick="let n=prompt('Volume name:');if(n)P('create-volume',{name:n}).then(()=>{ssToast('Created','');loadVolumes();})">Create</button></div><div id="vol-list">Loading...</div></div></div>
<div class="tab-content" id="t-networks"><div class="card"><div class="card-header">Networks</div><div id="net-list">Loading...</div></div></div>

<script>
const CA='/api/containers/v1/?action=';
let cTab='containers';
document.querySelectorAll('.tab').forEach(t=>t.addEventListener('click',()=>{document.querySelectorAll('.tab').forEach(x=>x.classList.remove('active'));document.querySelectorAll('.tab-content').forEach(x=>x.classList.remove('active'));t.classList.add('active');cTab=t.dataset.t;document.getElementById('t-'+cTab).classList.add('active');lTab(cTab);}));

async function F(a){try{const r=await fetch(CA+a,{credentials:'same-origin'});if(!r.ok)return null;return await r.json();}catch{return null;}}
async function P(a,d){try{const r=await fetch(CA+a,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d),credentials:'same-origin'});return r.ok?await r.json():null;}catch{return null;}}

function badge(s){const m={running:'badge-green',exited:'badge-red',created:'badge-amber',paused:'badge-amber'};return '<span class="badge '+(m[s]||'badge-gray')+'">'+s+'</span>';}
function fmtBytes(b){if(b<1024)return b+' B';if(b<1048576)return (b/1024).toFixed(1)+' KB';if(b<1073741824)return (b/1048576).toFixed(1)+' MB';return (b/1073741824).toFixed(2)+' GB';}

async function loadContainers(){
    const d=await F('list');if(!d)return;
    let h='<table><tr><th>Name</th><th>Image</th><th>State</th><th>Ports</th><th>Created</th><th>Actions</th></tr>';
    d.containers.forEach(c=>{
        h+='<tr><td><strong>'+c.name+'</strong></td><td style="font-size:.78rem">'+c.image.split('/').pop()+'</td><td>'+badge(c.state)+'</td><td><code>'+(c.ports.join(', ')||'—')+'</code></td><td style="font-size:.78rem">'+new Date(c.created*1000).toLocaleDateString()+'</td><td>';
        if(c.state==='running') h+='<button class="btn btn-xs btn-ghost" onclick="P(\'stop\',{id:\''+c.id+'\'}).then(()=>{ssToast(\'Stopped\',\'\');loadContainers();})">Stop</button> <button class="btn btn-xs btn-ghost" onclick="P(\'restart\',{id:\''+c.id+'\'}).then(()=>{ssToast(\'Restarted\',\'\');loadContainers();})">Restart</button> ';
        else h+='<button class="btn btn-xs btn-ghost" onclick="P(\'start\',{id:\''+c.id+'\'}).then(()=>{ssToast(\'Started\',\'\');loadContainers();})">Start</button> ';
        h+='<button class="btn btn-xs btn-ghost" onclick="F(\'logs&id='+c.id+'&tail=100\').then(d=>{if(d)window.open().document.write(\'<pre style=background:#1e1e2e;color:#cdd6f4;font-size:11px;padding:1rem>\'+d.logs.replace(/</g,\'&lt;\')+\'</pre>\');})">Logs</button>';
        h+=' <button class="btn btn-xs" style="color:var(--red)" onclick="if(confirm(\'Remove '+c.name+'?\'))P(\'remove\',{id:\''+c.id+'\'}).then(()=>{ssToast(\'Removed\',\'\');loadContainers();})">Remove</button></td></tr>';
    });
    document.getElementById('ct-list').innerHTML=h+'</table><p style="font-size:.75rem;color:var(--text-secondary);padding:.5rem">'+d.total+' containers</p>';
}

async function loadImages(){
    const d=await F('images');if(!d)return;
    let h='<table><tr><th>Repository</th><th>Tag</th><th>Size</th><th>Created</th><th>Actions</th></tr>';
    d.images.forEach(i=>{
        h+='<tr><td style="font-size:.82rem">'+i.repo+'</td><td><span class="badge badge-blue">'+i.tag+'</span></td><td>'+fmtBytes(i.size)+'</td><td style="font-size:.78rem">'+new Date(i.created*1000).toLocaleDateString()+'</td><td><button class="btn btn-xs" style="color:var(--red)" onclick="if(confirm(\'Remove image?\'))P(\'remove-image\',{id:\''+i.id+'\'}).then(()=>{ssToast(\'Removed\',\'\');loadImages();})">Remove</button></td></tr>';
    });
    document.getElementById('img-list').innerHTML=h+'</table><p style="font-size:.75rem;color:var(--text-secondary);padding:.5rem">'+d.total+' images</p>';
}

async function loadRegistry(){
    const d=await F('registry-catalog');if(!d)return;
    document.getElementById('ecr-repos').textContent=d.total;
    if(d.total===0){
        document.getElementById('ecr-list').innerHTML='<p style="padding:1.5rem;text-align:center;color:var(--text-secondary)">No images pushed yet. Tag and push with the commands below.</p>';
        return;
    }
    let h='<table><tr><th>Repository</th><th>Tags</th><th>Actions</th></tr>';
    d.repositories.forEach(r=>{
        h+='<tr><td><strong>'+r.name+'</strong></td><td>'+r.tags.map(t=>'<span class="badge badge-blue" style="margin:1px">'+t+'</span>').join(' ')+'</td><td><button class="btn btn-xs btn-ghost" onclick="F(\'registry-tags&repo='+r.name+'\').then(d=>{if(d)alert(JSON.stringify(d.tags))})">Tags</button></td></tr>';
    });
    document.getElementById('ecr-list').innerHTML=h+'</table>';
}

async function loadVolumes(){
    const d=await F('volumes');if(!d)return;
    const vols=Array.isArray(d)?d:(d.Volumes||d.volumes||[]);
    let h='<table><tr><th>Name</th><th>Driver</th><th>Mountpoint</th><th>Actions</th></tr>';
    vols.forEach(v=>{h+='<tr><td>'+v.Name+'</td><td>'+(v.Driver||'local')+'</td><td style="font-size:.72rem"><code>'+(v.Mountpoint||'')+'</code></td><td><button class="btn btn-xs" style="color:var(--red)" onclick="if(confirm(\'Remove volume?\'))P(\'remove-volume\',{name:\''+v.Name+'\'}).then(()=>{ssToast(\'Removed\',\'\');loadVolumes();})">Remove</button></td></tr>';});
    document.getElementById('vol-list').innerHTML=h+'</table>';
}

async function loadNetworks(){
    const d=await F('networks');if(!d)return;
    const nets=Array.isArray(d)?d:[];
    let h='<table><tr><th>Name</th><th>Driver</th><th>Subnet</th><th>Gateway</th></tr>';
    nets.forEach(n=>{
        const sub=(n.Subnets||n.subnets||[]).map(s=>s.Subnet||s.subnet||'').join(', ');
        const gw=(n.Subnets||n.subnets||[]).map(s=>s.Gateway||s.gateway||'').join(', ');
        h+='<tr><td><strong>'+(n.Name||n.name||'')+'</strong></td><td>'+(n.Driver||n.driver||'')+'</td><td><code>'+sub+'</code></td><td><code>'+gw+'</code></td></tr>';
    });
    document.getElementById('net-list').innerHTML=h+'</table>';
}

function lTab(t){switch(t){case'containers':loadContainers();break;case'images':loadImages();break;case'registry':loadRegistry();break;case'volumes':loadVolumes();break;case'networks':loadNetworks();break;}}
loadContainers();
setInterval(()=>lTab(cTab),30000);
</script>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
