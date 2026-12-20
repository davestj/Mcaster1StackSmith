version: 2
ethernets:
  ens3:
    dhcp4: false
    addresses:
      - ${ip}/23
    routes:
      - to: default
        via: ${gateway}
    nameservers:
      addresses:
        - ${dns}
      search:
        - bthlcorp.local
        - mcaster1.local
        - casterclub.local
