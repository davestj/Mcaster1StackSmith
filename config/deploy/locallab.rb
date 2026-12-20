# Mcaster1StackSmith — Local Lab (mc1desktop)
#
# cap locallab deploy              — full release (copy + compile + migrate + restart)
# cap locallab stacksmith:push     — quick rsync (no release dir, no compile)
# cap locallab stacksmith:deploy   — push + migrate + compile + restart
# cap locallab stacksmith:compile  — recompile C++ + restart daemon
# cap locallab stacksmith:restart  — restart services only
# cap locallab stacksmith:status   — health check
# cap locallab stacksmith:logs     — tail logs
# cap locallab stacksmith:test     — run puppeteer smoke tests

server "mc1desktop",
  user: "mediacast1",
  roles: %w{app db web},
  ssh_options: {
    keys: %w(~/.ssh/mediacast1-desktop.pem),
    forward_agent: false,
    auth_methods: %w(publickey),
  }

set :stage, :locallab
set :branch, "master"
