# debian13-golden.pkr.hcl — StackSmith golden-image builder (Debian 13 "trixie").
#
# Builds a qcow2 golden image from the official Debian 13 genericcloud image via
# the QEMU builder (disk_image=true), grown to a tier size (small/medium/large),
# provisioned by ansible/golden-trixie.yml (users, nginx, php, StackSmith agent),
# then cleaned for cloning. Output lands in ${output_dir}/debian13-${size}/.
#
# Build one tier:
#   packer build -var-file=small.pkrvars.hcl  -var "agent_token=$(cat /opt/stacksmith/agent-token)" .

packer {
  required_plugins {
    qemu = {
      source  = "github.com/hashicorp/qemu"
      version = "~> 1"
    }
    ansible = {
      source  = "github.com/hashicorp/ansible"
      version = "~> 1"
    }
  }
}

# ── Tier sizing (overridden per size via *.pkrvars.hcl) ──
variable "size" {
  type    = string
  default = "small"
}
variable "disk_size" {
  type    = string
  default = "20G"
}
variable "build_memory" {
  type    = number
  default = 2048
}
variable "build_cpus" {
  type    = number
  default = 2
}

# ── Source image (Debian 13 genericcloud) ──
variable "iso_url" {
  type    = string
  default = "https://cloud.debian.org/images/cloud/trixie/latest/debian-13-genericcloud-amd64.qcow2"
}
variable "iso_checksum" {
  type    = string
  default = "file:https://cloud.debian.org/images/cloud/trixie/latest/SHA512SUMS"
}
variable "output_dir" {
  type    = string
  default = "/var/lib/libvirt/images/golden"
}

# ── Build-only credentials (cloud-init seed user; scrubbed from the final image) ──
variable "ssh_username" {
  type    = string
  default = "packer"
}
variable "ssh_password" {
  type      = string
  default   = "packerbuild"
  sensitive = true
}
# Private key matching access_pubkey — used by BOTH Packer and its Ansible
# provisioner for SSH. Key auth (not password) is the reliable path; missing/
# mismatched keys are the #1 cause of Packer build failures.
variable "ssh_private_key_file" {
  type    = string
  default = ""
}

# ── StackSmith agent enrollment (passed to the provisioner) ──
variable "agent_token" {
  type      = string
  default   = ""
  sensitive = true
}
variable "stacksmith_url" {
  type    = string
  default = "https://stacksmith.mcaster1.local:9580"
}

# General StackSmith SSH access public key (one key for all golden VMs).
# Pass at build time:  -var "access_pubkey=$(cat /opt/stacksmith/etc/stacksmith-golden-access.pub)"
variable "access_pubkey" {
  type    = string
  default = ""
}

locals {
  user_data = <<-EOT
    #cloud-config
    ssh_pwauth: true
    users:
      - name: ${var.ssh_username}
        groups: [sudo]
        shell: /bin/bash
        lock_passwd: false
        sudo: "ALL=(ALL) NOPASSWD:ALL"
        plain_text_passwd: ${var.ssh_password}
        ssh_authorized_keys:
          - ${var.access_pubkey}
    chpasswd:
      expire: false
    packages:
      - python3
    runcmd:
      - [ systemctl, enable, --now, ssh ]
  EOT
  meta_data = "instance-id: golden-${var.size}\nlocal-hostname: debian-golden\n"
}

source "qemu" "debian13" {
  iso_url      = var.iso_url
  iso_checksum = var.iso_checksum
  disk_image   = true # iso_url IS a bootable qcow2, not an installer ISO

  disk_size      = var.disk_size
  format         = "qcow2"
  disk_interface = "virtio"
  net_device     = "virtio-net"
  accelerator    = "kvm"
  headless       = true
  memory         = var.build_memory
  cpus           = var.build_cpus

  output_directory = "${var.output_dir}/debian13-${var.size}"
  vm_name          = "debian-golden-${var.size}.qcow2"

  # cloud-init NoCloud seed — Packer builds a labeled 'cidata' CD from this.
  cd_label = "cidata"
  cd_content = {
    "user-data" = local.user_data
    "meta-data" = local.meta_data
  }

  # SSH via the seed user (QEMU user-net auto-forwards a host port to :22).
  # Key-only auth: cloud-init authorized var.access_pubkey; Packer uses the
  # matching private key. (No ssh_password — avoids password-vs-key ambiguity.)
  communicator         = "ssh"
  ssh_username         = var.ssh_username
  ssh_private_key_file = var.ssh_private_key_file
  ssh_timeout          = "15m"
  shutdown_command     = "sudo shutdown -P now"
}

build {
  name    = "debian13-golden"
  sources = ["source.qemu.debian13"]

  provisioner "ansible" {
    playbook_file = "${path.root}/../ansible/golden-trixie.yml"
    user          = var.ssh_username
    # Proxy mode: Ansible → Packer's local proxy (ephemeral key) → VM over the
    # communicator (our access key). The VM only needs the one authorized key.
    use_proxy = true
    extra_arguments = [
      "--extra-vars", "ansible_become_password=${var.ssh_password}",
      "--extra-vars", "golden_size=${var.size}",
      "--extra-vars", "agent_token=${var.agent_token}",
      "--extra-vars", "stacksmith_url=${var.stacksmith_url}",
      "--extra-vars", "{\"stacksmith_access_pubkey\":\"${var.access_pubkey}\"}",
      "--scp-extra-args", "'-O'",
    ]
    ansible_env_vars = [
      "ANSIBLE_HOST_KEY_CHECKING=False",
      "ANSIBLE_PIPELINING=True",
    ]
  }

  post-processor "manifest" {
    output     = "${var.output_dir}/debian13-${var.size}/manifest.json"
    strip_path = true
  }
}
