output "mc1_logs" {
  value = {
    name = module.mc1_logs.name
    ip   = module.mc1_logs.ip
    fqdn = module.mc1_logs.fqdn
  }
}

output "mc1_graylog" {
  value = {
    name = module.mc1_graylog.name
    ip   = module.mc1_graylog.ip
    fqdn = module.mc1_graylog.fqdn
  }
}
