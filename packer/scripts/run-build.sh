#!/bin/bash
# Build a golden tier, then auto-register it as an MC1M (like EC2 AMI registration).
size="${1:-small}"
cd /opt/stacksmith/imgbuild/packer || exit 1
export PKR_VAR_agent_token="$(cat /opt/stacksmith/imgbuild/.agent-token)"
export PKR_VAR_access_pubkey="$(cat /opt/stacksmith/etc/stacksmith-golden-access.pub)"
export PKR_VAR_ssh_private_key_file=/opt/stacksmith/etc/stacksmith-golden-access
export PKR_VAR_output_dir=/opt/stacksmith/imgbuild/output
sg kvm -c "cd $(pwd) && packer build -var-file=${size}.pkrvars.hcl ."
rc=$?
if [ "$rc" -eq 0 ]; then
  vf="${size}.pkrvars.hcl"
  disk=$(grep -oE 'disk_size[^0-9]*[0-9]+' "$vf" | grep -oE '[0-9]+' | head -1)
  cpu=$(grep -oE 'build_cpus[^0-9]*[0-9]+' "$vf" | grep -oE '[0-9]+' | head -1)
  mem=$(grep -oE 'build_memory[^0-9]*[0-9]+' "$vf" | grep -oE '[0-9]+' | head -1)
  img="/opt/stacksmith/imgbuild/output/debian13-${size}/debian-golden-${size}.qcow2"
  echo "=== auto-registering MC1M ==="
  php /opt/stacksmith/imgbuild/register-mc1m.php --name="golden-debian13-${size}" --qcow2="$img" \
    --os-family=debian --os-version=13 --cpu="$cpu" --mem-mb="$mem" --disk-gb="$disk" --user=mediacast1 \
    --desc="Debian 13 golden (${size} tier) — nginx+php-fpm+StackSmith agent"
else
  echo "build failed (rc=$rc) — not registering"
fi
exit "$rc"
