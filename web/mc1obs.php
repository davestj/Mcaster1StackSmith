<?php
$page_id = 'mc1obs'; $page_title = 'MC1 Object Storage';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-storage.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>MC1 Object Storage</h1><p>Enterprise object &amp; block storage — region <code>bthlcorp-lab-1</code></p></div>
<div class="grid-4" style="margin-bottom:1rem">
<div class="stat-card"><div class="stat-value" id="s-bk">--</div><div class="stat-label">Buckets</div></div>
<div class="stat-card"><div class="stat-value" id="s-obj">--</div><div class="stat-label">Objects</div></div>
<div class="stat-card"><div class="stat-value" id="s-sz">--</div><div class="stat-label">Size</div></div>
<div class="stat-card"><div class="stat-value" id="s-pol">--</div><div class="stat-label">Policies</div></div>
</div>
<div class="tabs">
<button class="tab active" data-t="buckets">Buckets</button>
<button class="tab" data-t="browse">Browse</button>
<button class="tab" data-t="iam">IAM</button>
<button class="tab" data-t="lifecycle">Lifecycle</button>
<button class="tab" data-t="upload">Upload</button>
<button class="tab" data-t="policies">Policies</button>
<button class="tab" data-t="metrics">Metrics</button>
<button class="tab" data-t="config">Config</button>
</div>

<div class="tab-content active" id="t-buckets"><div class="card"><div class="card-header">Buckets <button class="btn btn-sm btn-ghost" onclick="lB()">Refresh</button> <button class="btn btn-sm btn-primary" onclick="let n=prompt('Bucket name (lowercase):');if(n)P('create-bucket',{name:n}).then(r=>{ssToast(r?.output||'Created','');try{lB();}catch(e){document.getElementById("bk").innerHTML="<p style=color:red>Error: "+e.message+"</p>";console.error(e);}})">Create</button></div><div id="bk">Loading...</div></div></div>

<div class="tab-content" id="t-browse"><div class="card"><div class="card-header"><select id="br-bk" onchange="bp='';lO()" style="padding:4px 8px;border:1px solid var(--border-light);border-radius:4px;font-size:.82rem"><option value="">Select...</option></select> <span id="br-path" style="font-size:.78rem;color:var(--text-secondary);margin-left:.5rem"></span> <button class="btn btn-xs btn-ghost" onclick="bp='';lO()">Root</button></div><div id="obj">Select a bucket</div></div></div>

<div class="tab-content" id="t-iam">
<div class="grid-2">
<div class="card"><div class="card-header">IAM Policies <button class="btn btn-sm btn-ghost" onclick="lIAM()">Refresh</button></div><div id="iam-pol">Loading...</div></div>
<div class="card"><div class="card-header">Access Keys <button class="btn btn-sm btn-primary" onclick="let n=prompt('Key name:');if(n)P('create-access-key',{name:n}).then(r=>{ssToast(JSON.stringify(r).substring(0,80),'');lIAM();})">Create</button></div><div id="iam-keys">Loading...</div></div>
</div></div>

<div class="tab-content" id="t-lifecycle"><div class="card"><div class="card-header">Lifecycle Rules <select id="lc-bk" onchange="lLC()" style="padding:4px;border:1px solid var(--border-light);border-radius:4px;font-size:.82rem"></select> <button class="btn btn-sm btn-primary" onclick="let d=prompt('Expire after N days:');if(d){let p=prompt('Prefix (blank=all):','');P('set-lifecycle',{bucket:document.getElementById('lc-bk').value,expiry_days:parseInt(d),prefix:p||''}).then(r=>{ssToast(r?.output||'Set','');lLC();})}">Add Rule</button></div><div id="lc-rules">Select a bucket</div></div></div>

<div class="tab-content" id="t-upload"><div class="card"><div class="card-header">Upload Object</div><form onsubmit="event.preventDefault();doUpload()" style="padding:.8rem"><div class="grid-2" style="gap:.8rem"><div><label style="font-size:.78rem;color:var(--text-secondary)">Bucket</label><select id="up-bk" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></select></div><div><label style="font-size:.78rem;color:var(--text-secondary)">Key (path/filename)</label><input id="up-key" placeholder="configs/app.yaml" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div><div style="grid-column:1/-1"><label style="font-size:.78rem;color:var(--text-secondary)">Content</label><textarea id="up-content" rows="8" placeholder="File content..." style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px;font-family:var(--mono);font-size:.78rem;resize:vertical"></textarea></div></div><button type="submit" class="btn btn-primary" style="margin-top:.5rem">Upload</button><div id="up-out" style="margin-top:.5rem;font-size:.82rem"></div></form></div></div>

<div class="tab-content" id="t-policies"><div class="card"><div class="card-header">Bucket Access & Versioning</div><div id="pol-list">Loading...</div><form onsubmit="event.preventDefault();setAccess()" style="padding:.8rem;border-top:1px solid var(--border-light);display:flex;gap:.5rem;align-items:center"><select id="pol-bk" style="padding:.4rem;border:1px solid var(--border-light);border-radius:4px;font-size:.82rem"></select><select id="pol-acc" style="padding:.4rem;border:1px solid var(--border-light);border-radius:4px;font-size:.82rem"><option value="none">private</option><option value="download">public-read</option><option value="upload">write-only</option><option value="public">public</option></select><button type="submit" class="btn btn-primary btn-sm">Set</button><span id="pol-out" style="font-size:.82rem"></span></form></div></div>

<div class="tab-content" id="t-metrics"><div class="card"><div class="card-header">Prometheus Metrics <select id="met-type" onchange="lMet()" style="padding:4px;border:1px solid var(--border-light);border-radius:4px;font-size:.82rem"><option value="cluster">Cluster</option><option value="node">Node</option><option value="bucket">Bucket</option></select></div><pre id="met-data" style="padding:.8rem;background:var(--bg-accent);border-radius:8px;font-size:.72rem;line-height:1.5;max-height:500px;overflow:auto">Loading...</pre></div></div>

<div class="tab-content" id="t-config"><div class="card"><div class="card-header">Server Configuration</div><table>
<tr><td>Endpoint</td><td><code>https://s3.bthlcorp.local</code></td></tr>
<tr><td>Alias</td><td><code>https://s3.mcaster1.local</code></td></tr>
<tr><td>Region</td><td><code>bthlcorp-lab-1</code></td></tr>
<tr><td>Auth</td><td>SigV4</td></tr>
<tr><td>Version</td><td>RELEASE.2025-09-07T16-13-09Z</td></tr>
<tr><td>Storage</td><td>EC:1 hot (1.2TB) + EC:2 cold (350GB)</td></tr>
<tr><td>Events</td><td>MariaDB audit (mc1_s3 schema)</td></tr>
<tr><td>TLS</td><td>BTHL 4-tier PKI</td></tr>
</table>
<div style="padding:.8rem;border-top:1px solid var(--border-light)"><pre style="background:var(--bg-accent);padding:.6rem;border-radius:6px;font-size:.78rem;line-height:1.6">export AWS_ENDPOINT_URL="https://s3.bthlcorp.local"
export AWS_REGION="bthlcorp-lab-1"
aws s3 ls</pre></div></div></div>

<script>
const S='/api/s3/v1/?action=';
let cTab='buckets',bp='',allBk=[];
document.querySelectorAll('.tab').forEach(t=>t.addEventListener('click',()=>{document.querySelectorAll('.tab').forEach(x=>x.classList.remove('active'));document.querySelectorAll('.tab-content').forEach(x=>x.classList.remove('active'));t.classList.add('active');cTab=t.dataset.t;document.getElementById('t-'+cTab).classList.add('active');if(cTab==='iam')lIAM();if(cTab==='metrics')lMet();if(cTab==='policies')lPol();}));
async function F(a){try{const r=await fetch(S+a,{credentials:'same-origin'});return r.ok?await r.json():null;}catch{return null;}}
async function P(a,d){try{const r=await fetch(S+a,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d),credentials:'same-origin'});return r.ok?await r.json():null;}catch{return null;}}
function fB(b){if(b<1024)return b+' B';if(b<1048576)return(b/1024).toFixed(1)+' KB';if(b<1073741824)return(b/1048576).toFixed(1)+' MB';return(b/1073741824).toFixed(2)+' GB';}

async function lB(){
    const d=await F('buckets');if(!d)return;allBk=d.buckets;
    document.getElementById('s-bk').textContent=d.total;
    let tO=0,tS=0;
    const purposes={backups:'Velero backups',artifacts:'CI/Helm',registry:'MC1R store',iso:'VM templates',velero:'Velero',homes:'User storage','mc1-public':'Public assets'};
    let h='<div class="grid-3" style="margin-top:.5rem">';
    d.buckets.forEach(b=>{tO+=b.objects;tS+=b.size;
        h+='<div class="card" style="cursor:pointer" onclick="selBk(\''+b.name+'\')"><div style="display:flex;justify-content:space-between;margin-bottom:.3rem"><h3 style="margin:0">'+b.name+'</h3><span class="badge badge-green">Active</span></div>';
        h+='<table style="font-size:.78rem"><tr><td style="color:var(--text-secondary)">Objects</td><td>'+b.objects+'</td></tr><tr><td style="color:var(--text-secondary)">Size</td><td>'+fB(b.size)+'</td></tr></table>';
        if(purposes[b.name])h+='<p style="font-size:.72rem;color:var(--text-secondary);margin-top:.2rem">'+purposes[b.name]+'</p>';
        h+='<div style="margin-top:.4rem;display:flex;gap:.3rem"><button class="btn btn-xs btn-ghost" onclick="event.stopPropagation();selBk(\''+b.name+'\')">Browse</button><button class="btn btn-xs" style="color:var(--red)" onclick="event.stopPropagation();if(confirm(\'Delete '+b.name+'?\'))P(\'delete-bucket\',{name:\''+b.name+'\',force:confirm(\'Force?\')}).then(()=>lB())">Del</button></div></div>';
    });
    h+='</div>';
    document.getElementById('s-obj').textContent=tO;document.getElementById('s-sz').textContent=fB(tS);
    document.getElementById('bk').innerHTML=h;
    ['br-bk','up-bk','pol-bk','lc-bk'].forEach(id=>{const s=document.getElementById(id);if(!s)return;const v=s.value;s.innerHTML=id==='br-bk'?'<option value="">Select...</option>':'';d.buckets.forEach(b=>{const o=document.createElement('option');o.value=b.name;o.textContent=b.name;s.appendChild(o);});if(v)s.value=v;});
}

function selBk(n){document.getElementById('br-bk').value=n;bp='';document.querySelectorAll('.tab').forEach(x=>x.classList.remove('active'));document.querySelectorAll('.tab-content').forEach(x=>x.classList.remove('active'));document.querySelector('[data-t="browse"]').classList.add('active');document.getElementById('t-browse').classList.add('active');lO();}

async function lO(){
    const bk=document.getElementById('br-bk').value;if(!bk)return;
    document.getElementById('br-path').textContent=bp?'/ '+bp:'';
    const d=await F('objects&bucket='+bk+(bp?'&prefix='+encodeURIComponent(bp):''));if(!d)return;
    if(!d.total){document.getElementById('obj').innerHTML='<p style="padding:1rem;color:var(--text-secondary)">Empty</p>';return;}
    let h='<table><tr><th>Name</th><th>Type</th><th>Size</th><th>Modified</th><th>Actions</th></tr>';
    if(bp)h+='<tr style="cursor:pointer" onclick="bp=bp.split(\'/\').slice(0,-2).join(\'/\');if(bp)bp+=\'/\';lO()"><td>.. (up)</td><td></td><td></td><td></td><td></td></tr>';
    d.objects.forEach(o=>{
        h+='<tr'+(o.type==='folder'?' style="cursor:pointer" data-folder="'+((bp||'')+o.key)+'"':'')+'>';
        h+='<td>'+(o.type==='folder'?'📁':'📄')+' '+o.key+'</td><td><span class="badge '+(o.type==='folder'?'badge-blue':'badge-gray')+'">'+o.type+'</span></td><td>'+(o.type==='file'?fB(o.size):'—')+'</td><td style="font-size:.72rem">'+(o.lastModified||'')+'</td><td>';
        if(o.type==='file')h+='<button class="btn btn-xs btn-ghost" onclick="event.stopPropagation();F(\'stat&bucket='+bk+'&key='+(bp||'')+o.key+'\').then(d=>{if(d)alert(JSON.stringify(d,null,2))})">Info</button> <button class="btn btn-xs btn-ghost" onclick="event.stopPropagation();F(\'presign&bucket='+bk+'&key='+encodeURIComponent((bp||'')+o.key)+'\').then(d=>{if(d&&d.url)window.open().document.write(\\x27<pre>\\x27+d.url+\\x27</pre>\\x27)})">URL</button> <button class="btn btn-xs" style="color:var(--red)" onclick="event.stopPropagation();if(confirm(\'Delete?\'))P(\'delete-object\',{bucket:\''+bk+'\',key:\''+(bp||'')+o.key+'\'}).then(()=>lO())">Del</button>';
        h+='</td></tr>';});
    document.getElementById('obj').innerHTML=h+'</table>';
    document.querySelectorAll('[data-folder]').forEach(function(tr){tr.addEventListener('click',function(){bp=this.dataset.folder;lO();});});
}

async function lIAM(){
    const [pol,keys]=await Promise.all([F('iam-policies'),F('access-keys')]);
    if(pol){let h='<table><tr><th>Policy</th><th>Actions</th></tr>';pol.policies.forEach(function(p){var pn=p.policy||p;h+='<tr><td><strong>'+pn+'</strong></td><td><button class="btn btn-xs btn-ghost" data-pol="'+pn+'">Attach</button></td></tr>';});document.getElementById('iam-pol').innerHTML=h+'</table>';document.getElementById('s-pol').textContent=pol.total;document.querySelectorAll('[data-pol]').forEach(function(b){b.onclick=function(){var u=prompt('Attach policy '+this.dataset.pol+' to user:');if(u)P('set-user-policy',{user:u,policy:this.dataset.pol}).then(function(r){ssToast(r&&r.output||'Done','');});};});}
    if(keys){let h='<table><tr><th>Access Key</th><th>Actions</th></tr>';(keys.access_keys||[]).forEach(k=>{const ak=k.user||k.accessKey||k.access_key||'unknown';h+='<tr><td><code>'+ak+'</code></td><td><button class="btn btn-xs" style="color:var(--red)" onclick="if(confirm(\'Delete key?\'))P(\'delete-access-key\',{access_key:\''+ak+'\'}).then(()=>lIAM())">Del</button></td></tr>';});document.getElementById('iam-keys').innerHTML=h+'</table>';}
}

async function lLC(){
    const bk=document.getElementById('lc-bk').value;if(!bk)return;
    const d=await F('lifecycle&bucket='+bk);if(!d)return;
    if(!d.rules||!d.rules.length||d.rules[0]?.status==='error'){document.getElementById('lc-rules').innerHTML='<p style="padding:1rem;color:var(--text-secondary)">No lifecycle rules for '+bk+'</p>';return;}
    let h='<table><tr><th>ID</th><th>Status</th><th>Prefix</th><th>Expiry</th></tr>';
    d.rules.forEach(r=>{if(r.status!=='error')h+='<tr><td>'+(r.id||'?')+'</td><td>'+(r.status||'?')+'</td><td>'+(r.prefix||'*')+'</td><td>'+(r.expiry||JSON.stringify(r))+'</td></tr>';});
    document.getElementById('lc-rules').innerHTML=h+'</table>';
}

async function lPol(){
    let h='<table><tr><th>Bucket</th><th>Versioning</th></tr>';
    for(const b of allBk){const d=await F('bucket-info&bucket='+b.name);if(d)h+='<tr><td><strong>'+b.name+'</strong></td><td><span class="badge '+(d.versioning==='enabled'?'badge-green':'badge-gray')+'">'+d.versioning+'</span></td></tr>';}
    document.getElementById('pol-list').innerHTML=h+'</table>';
}

async function setAccess(){const r=await P('set-policy',{bucket:document.getElementById('pol-bk').value,access:document.getElementById('pol-acc').value});document.getElementById('pol-out').innerHTML=r?'<span style="color:var(--dnas-green)">'+(r.output||'Set')+'</span>':'';}

async function doUpload(){
    const bk=document.getElementById('up-bk').value,key=document.getElementById('up-key').value,content=document.getElementById('up-content').value;
    if(!bk||!key||!content){ssToast('All fields required','error');return;}
    const r=await P('upload',{bucket:bk,key:key,content:content});
    document.getElementById('up-out').innerHTML=r?'<span style="color:var(--dnas-green)">Uploaded '+key+'</span>':'<span style="color:var(--red)">Failed</span>';
}

async function lMet(){const t=document.getElementById('met-type').value;const d=await F('metrics&type='+t);document.getElementById('met-data').textContent=d?.metrics||'No metrics';}

try{lB();}catch(e){document.getElementById("bk").innerHTML="<p style=color:red>Error: "+e.message+"</p>";console.error(e);}
</script>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
