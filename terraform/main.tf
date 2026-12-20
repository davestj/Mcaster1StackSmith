terraform {
  required_providers {
    libvirt = {
      source  = "dmacvicar/libvirt"
      version = "~> 0.9"
    }
  }

  # State lives in the on-prem MinIO (S3-compatible) on mc1desktop.
  # Non-secret wiring only — access_key/secret_key come from a gitignored
  # backend.hcl via:  terraform init -backend-config=backend.hcl
  # Terraform runs ON mc1desktop, so the endpoint is local loopback.
  backend "s3" {
    bucket = "stacksmith-tfstate"
    key    = "stacksmith/fleet.tfstate"
    region = "bthlcorp-lab-1" # MinIO's configured site region — SigV4 signature must match it

    endpoints = { s3 = "http://127.0.0.1:9000" }

    use_path_style              = true
    use_lockfile                = true # native S3 state locking (Terraform >= 1.10) — no DynamoDB
    skip_credentials_validation = true
    skip_region_validation      = true
    skip_metadata_api_check     = true
    skip_requesting_account_id  = true
  }
}

# Terraform now runs locally on the KVM host (mc1desktop), so libvirt is a
# local connection — no qemu+ssh hop. (Was qemu+ssh://dstjohn@10.3.3.179/system,
# which never authenticated from the Mac; state was empty as a result.)
provider "libvirt" {
  uri = "qemu:///system"
}

# Golden base image — imported into the libvirt "default" pool FROM the
# Packer-built qcow2 at var.golden_image_path. (Previously this declared a
# blank 20GiB volume with no source, so it never actually contained the golden
# image — guests cloned from it would have booted an empty disk.) With `source`
# set, the volume size is taken from the image, so no capacity is specified.
resource "libvirt_volume" "golden_base" {
  name = "debian-golden.qcow2"
  pool = "default"

  # v0.9.x of dmacvicar/libvirt replaced the old top-level `source` with a
  # create.content.url block ("upload content from a URL or local file").
  create = {
    content = {
      url = "file://${var.golden_image_path}"
    }
  }
}
