<?php
$page_id = 'registries'; $page_title = 'Container Registry (MC1R)';
require_once __DIR__ . '/app/inc/header.php';
$user = ss_require_auth(); if (!$user) return;
?>
<link rel="stylesheet" href="/app/css/mc1-cloud.css">
<div class="ec2-layout">
<?php require_once __DIR__ . '/app/inc/mc1-sidebar-cicd.php'; ?>
<main class="ec2-main" style="padding:1rem">
<div class="page-header"><h1>Container Registry (MC1R)</h1><p>3 private registries — TLS enabled — pull, push, delete, deploy to MC1 Containers or K8s</p></div>

<div class="grid-4" style="margin-bottom:1rem">
<div class="stat-card"><div class="stat-value" id="ecr-ep-count">--</div><div class="stat-label">Endpoints</div></div>
<div class="stat-card"><div class="stat-value" id="ecr-repo-count">--</div><div class="stat-label">Repositories</div></div>
<div class="stat-card"><div class="stat-value">TLS</div><div class="stat-label">*.mcaster1.local</div></div>
<div class="stat-card"><div class="stat-value">v<?= h(SS_APP_VERSION) ?></div><div class="stat-label">StackSmith</div></div>
</div>

<div class="tabs">
<button class="tab active" data-t="overview">Overview</button>
<button class="tab" data-t="catalog">Image Catalog</button>
<button class="tab" data-t="pull">Pull Image</button>
<button class="tab" data-t="pipeline">Pull → Push → Deploy</button>
<button class="tab" data-t="deploy">Run Container</button>
<button class="tab" data-t="k8s">K8s Deploy</button>
</div>

<div class="tab-content active" id="t-overview"><div id="ecr-overview">Loading...</div></div>

<div class="tab-content" id="t-catalog"><div class="card"><div class="card-header">All Repositories Across All MC1R Endpoints <button class="btn btn-sm btn-ghost" onclick="loadEcrEndpoints()">Refresh</button></div><div id="ecr-catalog">Loading...</div></div></div>

<div class="tab-content" id="t-pull">
<div class="card"><div class="card-header">Pull Image from Public Registry</div>
<form onsubmit="event.preventDefault();doPull()" style="padding:.8rem">
<div class="grid-2" style="gap:.8rem">
<div><label style="font-size:.78rem;color:var(--text-secondary)">Source Image</label><input id="pull-src" placeholder="docker.io/library/nginx:alpine" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary" style="width:100%">Pull to mc1desktop</button></div>
</div>
<div id="pull-out" style="margin-top:.5rem;font-size:.82rem"></div>
</form></div></div>

<div class="tab-content" id="t-pipeline">
<div class="card"><div class="card-header">Full Pipeline: Pull → Tag → Push to MC1R → Optional Deploy</div>
<form onsubmit="event.preventDefault();doPipeline()" style="padding:.8rem">
<div class="grid-2" style="gap:.8rem">
<div><label style="font-size:.78rem;color:var(--text-secondary)">Source Image (Docker Hub, Quay, etc.)</label><input id="pipe-src" placeholder="docker.io/library/redis:alpine" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Target MC1R Endpoint</label><select id="pipe-ecr" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px">
<option value="ecr.mcaster1.local:5000">ecr.mcaster1.local (mc1desktop)</option>
<option value="ecr-kvm1.mcaster1.local:5000">ecr-kvm1.mcaster1.local (mc1-kvm-1)</option>
<option value="ecr-git.mcaster1.local:5000">ecr-git.mcaster1.local (gitlocal)</option>
</select></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Repository:Tag in MC1R</label><input id="pipe-tag" placeholder="myapp:v1" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Auto-Deploy as Container?</label>
<div style="display:flex;gap:.5rem;align-items:center;margin-top:.3rem"><input type="checkbox" id="pipe-deploy"><label for="pipe-deploy" style="font-size:.82rem">Deploy after push</label></div>
<input id="pipe-deploy-name" placeholder="Container name" style="width:100%;padding:.4rem;border:1px solid var(--border-light);border-radius:6px;margin-top:.3rem;font-size:.82rem">
<input id="pipe-deploy-ports" placeholder="Host:Container ports (e.g. 8080:80)" style="width:100%;padding:.4rem;border:1px solid var(--border-light);border-radius:6px;margin-top:.3rem;font-size:.82rem">
</div>
</div>
<button type="submit" class="btn btn-primary" style="margin-top:.8rem">Execute Pipeline</button>
<div id="pipe-out" style="margin-top:.8rem"></div>
</form></div></div>

<div class="tab-content" id="t-deploy">
<div class="card"><div class="card-header">Run Container from MC1R Image</div>
<form onsubmit="event.preventDefault();doRun()" style="padding:.8rem">
<div class="grid-2" style="gap:.8rem">
<div><label style="font-size:.78rem;color:var(--text-secondary)">MC1R Image</label><input id="run-img" placeholder="ecr.mcaster1.local:5000/nginx:alpine" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Container Name</label><input id="run-name" placeholder="my-nginx" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Port Mapping (host:container)</label><input id="run-ports" placeholder="8080:80" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div style="display:flex;align-items:flex-end"><button type="submit" class="btn btn-primary" style="width:100%">Deploy Container</button></div>
</div>
<div id="run-out" style="margin-top:.5rem;font-size:.82rem"></div>
</form></div></div>

<div class="tab-content" id="t-k8s">
<div class="card"><div class="card-header">Deploy to Kubernetes from MC1R</div>
<form onsubmit="event.preventDefault();doK8sDeploy()" style="padding:.8rem">
<div class="grid-2" style="gap:.8rem">
<div><label style="font-size:.78rem;color:var(--text-secondary)">MC1R Image</label><input id="k8s-img" placeholder="ecr.mcaster1.local:5000/nginx:alpine" value="ecr.mcaster1.local:5000/nginx:alpine" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Deployment Name</label><input id="k8s-name" placeholder="my-nginx" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Namespace</label><input id="k8s-ns" value="default" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
<div><label style="font-size:.78rem;color:var(--text-secondary)">Replicas</label><input id="k8s-rep" type="number" value="2" min="1" style="width:100%;padding:.5rem;border:1px solid var(--border-light);border-radius:6px"></div>
</div>
<button type="submit" class="btn btn-primary" style="margin-top:.8rem">Deploy to K8s Cluster</button>
<div id="k8s-out" style="margin-top:.5rem;font-size:.82rem"></div>
</form></div></div>

<script>
const CA='/api/containers/v1/?action=';
const K8S='/api/k8s/v1/?cid=1&api=';
let cTab='overview';
document.querySelectorAll('.tab').forEach(t=>t.addEventListener('click',()=>{document.querySelectorAll('.tab').forEach(x=>x.classList.remove('active'));document.querySelectorAll('.tab-content').forEach(x=>x.classList.remove('active'));t.classList.add('active');cTab=t.dataset.t;document.getElementById('t-'+cTab).classList.add('active');if(cTab==='catalog')
// Docker Hub autocomplete search
var searchTimer=null, searchCache={};
document.getElementById('pull-img').addEventListener('input',function(e){
    const q=e.target.value.trim();
    clearTimeout(searchTimer);
    if(q.length<1){document.getElementById('search-results').style.display='none';return;}
    document.getElementById('search-status').textContent='Searching...';
    searchTimer=setTimeout(async function(){
        if(searchCache[q]){renderSearch(searchCache[q],q);return;}
        const d=await fetch(CA+'search-hub&q='+encodeURIComponent(q)+'&limit=12',{credentials:'same-origin'}).then(r=>r.json()).catch(()=>null);
        if(d&&d.results){searchCache[q]=d.results;renderSearch(d.results,q);}
        else{document.getElementById('search-status').textContent='Search failed';document.getElementById('search-results').style.display='none';}
    },300);
});

function renderSearch(results,query){
    const el=document.getElementById('search-results');
    const status=document.getElementById('search-status');
    if(!results.length){el.style.display='none';status.textContent='No results for "'+query+'"';return;}
    status.textContent=results.length+' results for "'+query+'"';
    let h='';
    results.forEach(function(r){
        const official=r.official?'<span class="badge badge-blue" style="font-size:.6rem;margin-left:.3rem">Official</span>':'';
        const stars=r.stars>0?'<span style="color:var(--text-secondary);font-size:.72rem">★'+r.stars.toLocaleString()+'</span>':'';
        const pulls=r.pulls>0?'<span style="color:var(--text-secondary);font-size:.72rem">↓'+formatPulls(r.pulls)+'</span>':'';
        const imgName=r.name.includes('/')?'docker.io/'+r.name:'docker.io/library/'+r.name;
        h+='<div data-img="'+imgName+'" style="padding:.5rem .8rem;cursor:pointer;border-bottom:1px solid var(--border-light);transition:background .1s" onmouseover="this.style.background=\'var(--bg-accent)\'" onmouseout="this.style.background=\'\'">';
        h+='<div style="display:flex;justify-content:space-between;align-items:center"><strong style="font-size:.85rem">'+r.name+'</strong><div style="display:flex;gap:.5rem;align-items:center">'+stars+' '+pulls+official+'</div></div>';
        if(r.description) h+='<div style="font-size:.72rem;color:var(--text-secondary);margin-top:.1rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">'+r.description+'</div>';
        h+='</div>';
    });
    el.innerHTML=h;
    el.style.display='block';
    el.querySelectorAll('[data-img]').forEach(function(div){
        div.addEventListener('click',function(){
            document.getElementById('pull-img').value=this.dataset.img+':latest';
            el.style.display='none';
            status.textContent='Selected: '+this.dataset.img;
        });
    });
}

function formatPulls(n){if(n>=1e9)return(n/1e9).toFixed(1)+'B';if(n>=1e6)return(n/1e6).toFixed(1)+'M';if(n>=1e3)return(n/1e3).toFixed(1)+'K';return n;}

// Close search on click outside
document.addEventListener('click',function(e){if(!e.target.closest('#pull-img')&&!e.target.closest('#search-results'))document.getElementById('search-results').style.display='none';});


loadEcrEndpoints();}));

async function F(url){try{const r=await fetch(url,{credentials:'same-origin'});return r.ok?await r.json():null;}catch{return null;}}
async function P(url,d){try{const r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(d),credentials:'same-origin'});return r.ok?await r.json():null;}catch{return null;}}

async function loadEcrEndpoints(){
    const d=await F(CA+'registry-all');
    if(!d){document.getElementById('ecr-overview').innerHTML='<p style="color:var(--red);padding:1rem">Failed to load</p>';return;}
    document.getElementById('ecr-ep-count').textContent=d.total_endpoints;
    document.getElementById('ecr-repo-count').textContent=d.total_repos;

    // Overview cards
    let h='<div class="grid-3">';
    d.endpoints.forEach(ep=>{
        h+='<div class="card" style="'+(ep.healthy?'border-color:var(--dnas-green)':'')+'">';
        h+='<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem"><h3 style="margin:0">'+ep.host+'</h3><span class="badge '+(ep.healthy?'badge-green':'badge-red')+'">'+(ep.healthy?'Healthy':'Down')+'</span></div>';
        h+='<table style="font-size:.82rem"><tr><td style="color:var(--text-secondary);width:50px">DNS</td><td><code>'+ep.name+'</code></td></tr>';
        h+='<tr><td style="color:var(--text-secondary)">IP</td><td><code>'+ep.ip+':5000</code></td></tr>';
        h+='<tr><td style="color:var(--text-secondary)">TLS</td><td><span class="badge badge-green">*.mcaster1.local</span></td></tr>';
        h+='<tr><td style="color:var(--text-secondary)">Repos</td><td><strong>'+ep.repo_count+'</strong></td></tr></table>';
        if(ep.repositories.length>0){
            h+='<div style="margin-top:.5rem;border-top:1px solid var(--border-light);padding-top:.5rem">';
            ep.repositories.forEach(r=>{
                h+='<div style="margin-bottom:.4rem"><strong>'+r.name+'</strong> ';
                r.tags.forEach(t=>{h+='<span class="badge badge-blue" style="margin:1px;cursor:pointer" onclick="deleteTag(\''+ep.url+'\',\''+r.name+'\',\''+t+'\')">'+t+' ✕</span> ';});
                h+='</div>';
            });
            h+='</div>';
        }
        h+='</div>';
    });
    h+='</div>';
    document.getElementById('ecr-overview').innerHTML=h;

    // Catalog
    let cat='<table><tr><th>Registry</th><th>Repository</th><th>Tags</th><th>Actions</th></tr>';
    d.endpoints.forEach(ep=>{
        ep.repositories.forEach(r=>{
            cat+='<tr><td><code>'+ep.name+'</code></td><td><strong>'+r.name+'</strong></td><td>';
            r.tags.forEach(t=>{cat+='<span class="badge badge-blue" style="margin:1px">'+t+'</span> ';});
            cat+='</td><td><button class="btn btn-xs btn-ghost" onclick="document.getElementById(\'run-img\').value=\''+ep.name+':5000/'+r.name+':'+r.tags[0]+'\';showTab(\'deploy\')">Deploy</button> <button class="btn btn-xs btn-ghost" onclick="document.getElementById(\'k8s-img\').value=\''+ep.name+':5000/'+r.name+':'+r.tags[0]+'\';showTab(\'k8s\')">Deploy K8s</button></td></tr>';
        });
    });
    cat+='</table>';
    document.getElementById('ecr-catalog').innerHTML=cat;
}

function showTab(t){document.querySelectorAll('.tab').forEach(x=>x.classList.remove('active'));document.querySelectorAll('.tab-content').forEach(x=>x.classList.remove('active'));document.querySelector('[data-t="'+t+'"]').classList.add('active');document.getElementById('t-'+t).classList.add('active');}

async function deleteTag(ecrUrl,repo,tag){
    if(!confirm('Delete '+repo+':'+tag+' from registry?'))return;
    const r=await P(CA+'registry-delete',{repo:repo,tag:tag});
    ssToast(r?'Deleted '+repo+':'+tag:'Failed','');
    
// Docker Hub autocomplete search



loadEcrEndpoints().catch(function(e){document.getElementById("ecr-overview").innerHTML="<p style=color:red>loadEcrEndpoints error: "+e.message+"</p>";console.error(e);});
}

async function doPull(){
    const src=document.getElementById('pull-src').value;if(!src)return;
    document.getElementById('pull-out').innerHTML='<span style="color:var(--text-secondary)">Pulling '+src+'...</span>';
    const r=await P(CA+'pull-image',{image:src});
    document.getElementById('pull-out').innerHTML=r?'<span style="color:var(--dnas-green)">'+(r.output||'Done').substring(0,150)+'</span>':'<span style="color:var(--red)">Failed</span>';
}

async function doPipeline(){
    const src=document.getElementById('pipe-src').value;
    const ecr=document.getElementById('pipe-ecr').value;
    const tag=document.getElementById('pipe-tag').value;
    if(!src||!tag){ssToast('Source + repo:tag required','error');return;}
    const deploy=document.getElementById('pipe-deploy').checked;
    const body={source:src,ecr:ecr,repo_tag:tag,deploy:deploy,deploy_name:document.getElementById('pipe-deploy-name').value,deploy_ports:document.getElementById('pipe-deploy-ports').value};
    document.getElementById('pipe-out').innerHTML='<span style="color:var(--text-secondary)">Executing pipeline...</span>';
    const r=await P(CA+'registry-pull-deploy',body);
    if(r&&r.steps){
        let h='<table><tr><th>Step</th><th>Result</th></tr>';
        r.steps.forEach(s=>{h+='<tr><td><strong>'+s.step+'</strong></td><td style="font-size:.78rem">'+(s.output||s.target||'OK').substring(0,100)+'</td></tr>';});
        h+='</table><p style="color:var(--dnas-green);margin-top:.5rem">Pipeline complete: '+r.image+'</p>';
        document.getElementById('pipe-out').innerHTML=h;
        
// Docker Hub autocomplete search



    } else document.getElementById('pipe-out').innerHTML='<span style="color:var(--red)">Pipeline failed</span>';
}

async function doRun(){
    const img=document.getElementById('run-img').value;
    const name=document.getElementById('run-name').value;
    const ports=document.getElementById('run-ports').value;
    if(!img){ssToast('Image required','error');return;}
    document.getElementById('run-out').innerHTML='<span style="color:var(--text-secondary)">Deploying...</span>';
    const r=await P(CA+'run-container',{image:img,name:name,ports:ports});
    document.getElementById('run-out').innerHTML=r?'<span style="color:var(--dnas-green)">Container deployed: '+(r.container_id||'')+'</span>':'<span style="color:var(--red)">Failed</span>';
}

async function doK8sDeploy(){
    const img=document.getElementById('k8s-img').value;
    const name=document.getElementById('k8s-name').value;
    const ns=document.getElementById('k8s-ns').value;
    const rep=parseInt(document.getElementById('k8s-rep').value)||1;
    if(!img||!name){ssToast('Image + name required','error');return;}
    document.getElementById('k8s-out').innerHTML='<span style="color:var(--text-secondary)">Deploying to K8s...</span>';
    const r=await P(K8S+'create-deployment',{name:name,namespace:ns,image:img,replicas:rep,port:80});
    document.getElementById('k8s-out').innerHTML=r?'<span style="color:var(--dnas-green)">'+(r.output||'Deployed')+'</span>':'<span style="color:var(--red)">Failed</span>';
}


// Docker Hub autocomplete search




var _ecrCache = null, _ecrCacheTs = 0;

function getEcrData(cb) {
    var now = Date.now();
    if (_ecrCache && (now - _ecrCacheTs) < 5000) { cb(_ecrCache); return; }
    F(CA+'registry-all').then(function(d) {
        if (d) { _ecrCache = d; _ecrCacheTs = Date.now(); cb(d); }
        else { document.getElementById('ecr-overview').textContent = 'API error'; }
    });
}

window.addEventListener('load', function() {
    getEcrData(function(d) {
        document.getElementById('ecr-ep-count').textContent = d.total_endpoints;
        document.getElementById('ecr-repo-count').textContent = d.total_repos;
        loadEcrEndpoints();
    });
});
</script>
</main>
</div>
<?php require_once __DIR__ . '/app/inc/footer.php'; ?>
