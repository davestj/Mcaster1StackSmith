# Mcaster1StackSmith — Capistrano Deploy Config
# Celenite Stack: C++ daemon + PHP-FPM + Qt6 Desktop
#
# Uses rsync/copy SCM — no git on target required.
# Supports release dirs + rollback.

lock "~> 3.20.0"

set :application, "stacksmith"
set :deploy_to, "/opt/stacksmith"
set :keep_releases, 5

# Copy SCM config — what to include/exclude when packaging
set :scm_copy_dirs, %w[web src sql etc]
set :scm_copy_exclude, %w[
  .git .gitignore .DS_Store
  vendor node_modules
  Gemfile* Capfile
  config/deploy config/deploy.rb
  lib/capistrano
  docker/ docker-compose.yml Dockerfile
  desktop/ installer/ packer/
  test/ Makefile README.md CHANGELOG.md LICENSE.md CLAUDE.md
  .dockerignore
]

# Shared across releases — persist between deploys
append :linked_dirs, "logs", "var", "bin"
append :linked_files, "etc/stacksmith.yaml"

# SSH options
set :ssh_options, {
  forward_agent: false,
  auth_methods: %w[publickey],
  keys: %w[~/.ssh/mediacast1-desktop.pem],
}

# Deploy hooks — run in order after code is on target
namespace :deploy do

  desc "Set file permissions after deploy"
  task :permissions do
    on roles(:app) do
      within release_path do
        execute :sudo, "chown -R www-data:www-data #{release_path}/web 2>/dev/null || true"
        execute :sudo, "chmod -R 755 #{release_path}/web"
        execute :sudo, "chmod 644 #{shared_path}/etc/stacksmith.yaml 2>/dev/null || true"
      end
      info "Permissions set"
    end
  end

  desc "Run DB schema migrations"
  task :db_migrate do
    on roles(:db) do
      within release_path do
        execute "mysql -u mc1local -p'Mc1L0cal!2026' mcaster1_stacksmith < #{release_path}/sql/schema.sql 2>/dev/null || true"
        execute "mysql -u mc1local -p'Mc1L0cal!2026' mcaster1_stacksmith < #{release_path}/sql/k8s-schema.sql 2>/dev/null || true"
      end
      info "DB migrations applied"
    end
  end

  desc "Compile C++ daemon"
  task :compile do
    on roles(:app) do
      execute "cd #{release_path}/src && g++ -std=c++20 -O2 -o #{shared_path}/bin/stacksmith-daemon main.cpp -lssl -lcrypto -lyaml-cpp -lpthread 2>&1"
      execute :sudo, "chmod +x #{shared_path}/bin/stacksmith-daemon"
      info "C++ daemon compiled"
    end
  end

  desc "Restart StackSmith daemon + PHP-FPM"
  task :restart do
    on roles(:app) do
      execute :sudo, "systemctl restart stacksmith"
      execute :sudo, "systemctl restart php8.4-fpm"
      info "Services restarted"
    end
  end

  desc "Verify deployment health"
  task :verify do
    on roles(:app) do
      sleep 3
      result = capture("curl -sk -o /dev/null -w '%{http_code}' https://127.0.0.1:9580/login.php")
      if result.strip == "200"
        info "Deploy verified — HTTP 200"
      else
        error "FAILED — HTTP #{result}"
      end
    end
  end

  after :updated,    :permissions
  after :permissions, :db_migrate
  after :db_migrate,  :compile
  after :publishing,  :restart
  after :restart,     :verify
end
