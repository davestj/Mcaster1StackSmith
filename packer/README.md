# Packer Golden Image Builder

Bakes Debian 13 Trixie golden VM images on SPIRITWALKER (Hyper-V) using the
`null` builder. Packer connects to an existing base VM via SSH, provisions it
with Ansible (hostname, DNS, PKI, agent, base packages), then snapshots the VM
via Hyper-V `Checkpoint-VM`.

## Prerequisites

```bash
brew install packer          # macOS
packer plugins install github.com/hashicorp/ansible
```

## Usage

```bash
cd ~/dev/01_mcaster1.com/Mcaster1StackSmith/packer

# Initialize plugins
packer init .

# Build with a per-VM var file + vault password
packer build \
  -var-file=mc1-logs.pkrvars.hcl \
  -var "ssh_password=$(vault read -field=password secret/stacksmith/dstjohn)" \
  debian-golden.pkr.hcl

# Dry run (validate only)
packer validate -var-file=mc1-logs.pkrvars.hcl -var "ssh_password=dummy" debian-golden.pkr.hcl
```

## Per-VM var files

Create a `.pkrvars.hcl` per target VM:

- `mc1-logs.pkrvars.hcl` -- OpenSearch log aggregation
- `mc1-graylog.pkrvars.hcl` -- Graylog SIEM
- `mc1-radius.pkrvars.hcl` -- FreeRADIUS

Example content:

```hcl
vm_hostname    = "mc1-logs"
vm_fqdn        = "mc1-logs.bthlcorp.local"
vm_ip          = "10.3.3.240"
vm_role        = "opensearch"
```

## What gets baked into the image

- Hostname and `/etc/hosts` configured
- DNS resolver pointed at 10.3.3.179
- PKI CA chain (bthlcorp root, davestj intermediate, mcaster1 signing)
- TLS wildcard cert for mcaster1.local
- StackSmith agent installed and enabled
- Fluent Bit log shipper
- Base packages (curl, wget, jq, htop, vim, etc.)
- Cleaned: apt cache, machine-id, SSH host keys (regenerated on first boot)

AD join and DNS record creation are deferred to deploy time, not baked into the image.
