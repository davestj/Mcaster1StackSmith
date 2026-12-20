module "mc1_graylog" {
  source = "./modules/vm"

  name      = "mc1-graylog"
  fqdn      = "mc1-graylog.bthlcorp.local"
  ip        = "10.3.3.241"
  role      = "graylog"
  memory    = 8192
  vcpu      = 4
  disk_gb = 500

  base_volume_id      = libvirt_volume.golden_base.id
  bridge              = var.bridge_name
  dns_server          = var.dns_server
  dns_zone            = var.dns_zone
  dns_tsig_key_name   = var.dns_tsig_key_name
  dns_tsig_key_secret = var.dns_tsig_key_secret
  ssh_user            = var.ssh_user
  ssh_private_key     = var.ssh_private_key

  ansible_playbook = "../ansible/site.yml"
  ansible_extra_vars = {
    vm_roles = ["graylog", "mongodb"]
  }
}
