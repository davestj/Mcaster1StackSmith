# Mcaster1StackSmith — Capistrano Deployment
# Celenite Stack: C++ daemon + PHP-FPM + Qt6 Desktop
#
# Deployment uses rsync (capistrano-scm-copy), not git on target.
# cap locallab stacksmith:push      — quick rsync (web + src + sql + etc)
# cap locallab stacksmith:deploy    — full deploy (push + migrate + compile + restart)
# cap locallab stacksmith:compile   — recompile C++ daemon + restart
# cap locallab stacksmith:restart   — restart services only
# cap locallab stacksmith:status    — health check
# cap locallab stacksmith:logs      — tail logs
# cap locallab stacksmith:test      — run puppeteer smoke tests

require "capistrano/setup"
require "capistrano/deploy"

# Use copy SCM — tars local project, uploads via SSH, extracts on target
# No git required on remote server
require "capistrano/copy"

# Load custom tasks
Dir.glob("lib/capistrano/tasks/*.rake").each { |r| import r }
