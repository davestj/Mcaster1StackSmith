<?php
// register-mc1m.php — upsert a baked golden image into the MC1M catalog (kvm_templates).
// Reuses the app's config/DB (no hardcoded creds). JSON out.
require_once '/opt/stacksmith/web/app/inc/config.php';
require_once '/opt/stacksmith/web/app/inc/traits.db.class.php';
$o = getopt('', ['name:','qcow2:','os-family::','os-version::','cpu::','mem-mb::','disk-gb::','user::','desc::']);
$name=$o['name']??''; $qcow2=$o['qcow2']??'';
if($name===''||$qcow2===''){fwrite(STDERR,"name and qcow2 required\n");exit(2);}
if(!is_file($qcow2)){fwrite(STDERR,"image not found: $qcow2\n");exit(3);}
$osF=$o['os-family']??'linux'; $osV=$o['os-version']??''; $cpu=(int)($o['cpu']??2);
$mem=(int)($o['mem-mb']??2048); $disk=(int)($o['disk-gb']??20); $user=$o['user']??'mediacast1'; $desc=$o['desc']??'';
$e=db_row("SELECT id FROM kvm_templates WHERE name=?",[$name]);
if($e){db_run("UPDATE kvm_templates SET os_family=?,os_version=?,min_cpu=?,min_mem_mb=?,min_disk_gb=?,default_user=?,qcow2_path=?,description=? WHERE id=?",
  [$osF,$osV,$cpu,$mem,$disk,$user,$qcow2,$desc,$e['id']]);$id=$e['id'];$a='updated';}
else{db_run("INSERT INTO kvm_templates (name,os_family,os_version,min_cpu,min_mem_mb,min_disk_gb,default_user,qcow2_path,description) VALUES (?,?,?,?,?,?,?,?,?)",
  [$name,$osF,$osV,$cpu,$mem,$disk,$user,$qcow2,$desc]);$id=db_last_id();$a='registered';}
echo json_encode(['ok'=>true,'action'=>$a,'id'=>$id,'mc1m_id'=>'mc1m-'.str_pad($id,5,'0',STR_PAD_LEFT),'name'=>$name,'qcow2_path'=>$qcow2])."\n";
