packer {
  required_plugins {
    ansible = {
      source  = "github.com/hashicorp/ansible"
      version = "~> 1"
    }
  }
}

variable "ssh_host" {
  type    = string
  default = "10.3.3.230"
}

variable "ssh_username" {
  type    = string
  default = "dstjohn"
}

variable "ssh_password" {
  type      = string
  sensitive = true
  default   = ""
}

variable "ssh_private_key_file" {
  type    = string
  default = "~/.ssh/id_ed25519"
}

variable "vm_hostname" {
  type        = string
  description = "Short hostname for the new VM"
}

variable "vm_fqdn" {
  type        = string
  description = "FQDN e.g. mc1-logs.bthlcorp.local"
}

variable "vm_ip" {
  type        = string
  description = "Static IP for the VM"
}

variable "vm_role" {
  type        = string
  description = "Role: opensearch, graylog, radius, etc."
}

variable "agent_token" {
  type      = string
  sensitive = true
  default   = ""
}

variable "hyperv_host" {
  type        = string
  default     = "10.3.3.229"
  description = "SPIRITWALKER Hyper-V host"
}

variable "hyperv_user" {
  type    = string
  default = "Administrator"
}

variable "hyperv_vm_name" {
  type        = string
  default     = "debian13-golden"
  description = "VM name on Hyper-V"
}

source "null" "debian" {
  ssh_host     = var.ssh_host
  ssh_username = var.ssh_username
  ssh_password = var.ssh_password
  communicator = "ssh"
}

build {
  sources = ["source.null.debian"]

  # Run Ansible golden image provisioner
  provisioner "ansible" {
    playbook_file = "../ansible/golden-image.yml"
    extra_arguments = [
      "-e", "vm_hostname=${var.vm_hostname}",
      "-e", "vm_fqdn=${var.vm_fqdn}",
      "-e", "vm_ip=${var.vm_ip}",
      "-e", "vm_role=${var.vm_role}",
      "-e", "agent_token=${var.agent_token}",
    ]
  }

  # Snapshot the VM on Hyper-V after provisioning
  post-processor "shell-local" {
    inline = [
      "echo 'Creating Hyper-V checkpoint: ${var.vm_hostname}-golden'",
      "ssh ${var.hyperv_user}@${var.hyperv_host} \"powershell -Command \\\"Checkpoint-VM -Name '${var.hyperv_vm_name}' -SnapshotName '${var.vm_hostname}-golden-$(date +%Y%m%d)'\\\"\"",
      "echo 'Golden image snapshot created on SPIRITWALKER'"
    ]
  }
}
