terraform {
  required_providers {
    libvirt = {
      source = "dmacvicar/libvirt"
    }
    null = {
      source = "hashicorp/null"
    }
  }
}

variable "name" {}
variable "fqdn" {}
variable "ip" {}
variable "role" {}
variable "memory" { default = 4096 }
variable "vcpu" { default = 2 }
variable "disk_gb" { default = 50 }
variable "base_volume_id" {}
variable "bridge" { default = "br0" }
variable "dns_server" {}
variable "dns_zone" {}
variable "dns_tsig_key_name" {}
variable "dns_tsig_key_secret" {}
variable "ssh_user" { default = "dstjohn" }
variable "ssh_private_key" { default = "~/.ssh/id_rsa" }
variable "ansible_playbook" { default = "" }
variable "ansible_extra_vars" { default = {} }

# Clone disk from golden image
resource "libvirt_volume" "disk" {
  name          = "${var.name}.qcow2"
  pool          = "default"
  capacity      = var.disk_gb
  capacity_unit = "GiB"

  backing_store = {
    path = var.base_volume_id
  }

  target = {
    format = {
      type = "qcow2"
    }
  }
}

# Cloud-init disk
resource "libvirt_cloudinit_disk" "init" {
  name = "${var.name}-cloudinit.iso"

  user_data = templatefile("${path.module}/cloud-init.yml.tpl", {
    hostname = var.name
    fqdn     = var.fqdn
    ip       = var.ip
    user     = var.ssh_user
  })

  meta_data = jsonencode({
    "instance-id"    = var.name
    "local-hostname" = var.name
  })

  network_config = templatefile("${path.module}/network-config.yml.tpl", {
    ip      = var.ip
    gateway = cidrhost(cidrsubnet("${var.ip}/23", 0, 0), 1)
    dns     = var.dns_server
  })
}

# VM domain
resource "libvirt_domain" "vm" {
  name   = var.name
  memory = var.memory
  vcpu   = var.vcpu
  type   = "kvm"

  devices = {
    disks = [
      {
        driver = {
          name = "qemu"
          type = "qcow2"
        }
        source = {
          volume = {
            pool   = "default"
            volume = libvirt_volume.disk.name
          }
        }
        target = {
          dev = "vda"
          bus = "virtio"
        }
      },
      {
        device   = "cdrom"
        readonly = true
        driver = {
          name = "qemu"
          type = "raw"
        }
        source = {
          file = {
            path = libvirt_cloudinit_disk.init.path
          }
        }
        target = {
          dev = "hda"
          bus = "ide"
        }
      }
    ]

    interfaces = [
      {
        type = "bridge"
        source = {
          bridge = {
            bridge = var.bridge
          }
        }
        model = {
          type = "virtio"
        }
      }
    ]

    serials = [
      {
        type = "pty"
      }
    ]

    consoles = [
      {
        type = "pty"
        target = {
          type = "serial"
          port = 0
        }
      }
    ]
  }
}

# Register DNS A record
resource "null_resource" "dns_register" {
  depends_on = [libvirt_domain.vm]

  provisioner "local-exec" {
    command = <<-EOT
      printf 'server ${var.dns_server}\nzone ${var.dns_zone}\nupdate delete ${var.fqdn}. A\nupdate add ${var.fqdn}. 300 A ${var.ip}\nsend\n' | nsupdate -y 'hmac-sha256:${var.dns_tsig_key_name}:${var.dns_tsig_key_secret}'
      echo "DNS registered: ${var.fqdn} -> ${var.ip}"
    EOT
  }

  provisioner "local-exec" {
    when    = destroy
    command = <<-EOT
      printf 'server ${self.triggers.dns_server}\nzone ${self.triggers.dns_zone}\nupdate delete ${self.triggers.fqdn}. A\nsend\n' | nsupdate -y 'hmac-sha256:${self.triggers.tsig_name}:${self.triggers.tsig_secret}' 2>/dev/null || true
      echo "DNS removed: ${self.triggers.fqdn}"
    EOT
  }

  triggers = {
    dns_server  = var.dns_server
    dns_zone    = var.dns_zone
    fqdn        = var.fqdn
    ip          = var.ip
    tsig_name   = var.dns_tsig_key_name
    tsig_secret = var.dns_tsig_key_secret
  }
}

# Ansible provisioner
resource "null_resource" "ansible_provision" {
  depends_on = [null_resource.dns_register]
  count      = var.ansible_playbook != "" ? 1 : 0

  provisioner "remote-exec" {
    inline = ["echo 'VM ${var.name} ready'"]
    connection {
      host        = var.ip
      user        = var.ssh_user
      private_key = file(var.ssh_private_key)
      timeout     = "3m"
    }
  }

  provisioner "local-exec" {
    command = "ansible-playbook -i '${var.ip},' -u ${var.ssh_user} --private-key ${var.ssh_private_key} ${var.ansible_playbook} -e '${jsonencode(merge(var.ansible_extra_vars, { vm_hostname = var.name, vm_fqdn = var.fqdn, vm_ip = var.ip, vm_role = var.role }))}'"
  }
}

output "ip" { value = var.ip }
output "fqdn" { value = var.fqdn }
output "name" { value = var.name }
