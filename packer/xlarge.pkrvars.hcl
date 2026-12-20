# x-large tier — largest we provision. 60 GB disk, 4 vCPU, 6 GB RAM.
# (Deliberately capped — nothing >= 8 GB; that's oversized for this infra.)
size         = "xlarge"
disk_size    = "60G"
build_memory = 6144
build_cpus   = 4
