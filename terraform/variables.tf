variable "golden_image_path" {
  description = "Path to the Packer-baked golden qcow2 image"
  default     = "/var/lib/libvirt/images/debian-golden.qcow2"
}

variable "ssh_user" {
  default = "dstjohn"
}

variable "ssh_private_key" {
  default = "~/.ssh/id_ed25519"
}

variable "dns_server" {
  default     = "10.3.3.179"
  description = "BIND9 primary DNS server for dynamic updates"
}

variable "dns_tsig_key_name" {
  default = "rndc-key"
}

variable "dns_tsig_key_secret" {
  sensitive   = true
  description = "TSIG key for nsupdate"
}

variable "dns_zone" {
  default = "bthlcorp.local"
}

variable "bridge_name" {
  default = "br0"
}
