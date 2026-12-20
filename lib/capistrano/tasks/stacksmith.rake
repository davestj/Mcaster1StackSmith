# Mcaster1StackSmith — Capistrano Custom Tasks
# Celenite Stack: C++ daemon + PHP-FPM
#
# These tasks operate directly on /opt/stacksmith (no release dirs).
# Use `cap locallab deploy` for release-based deploys with rollback.
# Use `cap locallab stacksmith:push` for quick rsync during development.

namespace :stacksmith do

  desc "Quick rsync push (web + src + sql + etc — no release dir, no compile)"
  task :push do
    run_locally do
      project = File.expand_path("../../../..", __FILE__)
      excludes = %w[.git vendor node_modules .DS_Store Gemfile* Capfile
                    config/deploy* lib/capistrano desktop/ docker/ installer/
                    test/ Makefile *.md .dockerignore].map { |e| "--exclude='#{e}'" }.join(" ")
      execute "rsync -avz --delete #{excludes} #{project}/web/ mc1desktop:/opt/stacksmith/web/"
      execute "rsync -avz #{project}/src/ mc1desktop:/opt/stacksmith/src/"
      execute "rsync -avz #{project}/sql/ mc1desktop:/opt/stacksmith/sql/"
      execute "rsync -avz #{project}/etc/ mc1desktop:/opt/stacksmith/etc/"
      info "Files synced to mc1desktop:/opt/stacksmith/"
    end
  end

  desc "Run DB schema migrations"
  task :migrate do
    on roles(:db) do
      execute "mysql -u mc1local -p'Mc1L0cal!2026' mcaster1_stacksmith < /opt/stacksmith/sql/schema.sql 2>/dev/null || true"
      execute "mysql -u mc1local -p'Mc1L0cal!2026' mcaster1_stacksmith < /opt/stacksmith/sql/k8s-schema.sql 2>/dev/null || true"
      info "DB migrations applied"
    end
  end

  desc "Compile C++ daemon on target + restart"
  task :compile do
    on roles(:app) do
      execute "cd /opt/stacksmith/src && g++ -std=c++20 -O2 -o /tmp/stacksmith-daemon main.cpp -lssl -lcrypto -lyaml-cpp -lpthread 2>&1"
      execute :sudo, "systemctl stop stacksmith || true"
      execute "sleep 2"
      execute :sudo, "cp /tmp/stacksmith-daemon /opt/stacksmith/bin/stacksmith-daemon"
      execute :sudo, "chmod +x /opt/stacksmith/bin/stacksmith-daemon"
      execute :sudo, "systemctl start stacksmith"
      info "C++ daemon compiled and restarted"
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

  desc "Tail StackSmith logs"
  task :logs do
    on roles(:app) do
      execute "sudo tail -50 /opt/stacksmith/logs/php-error.log 2>/dev/null"
      execute "echo '---'"
      execute "sudo journalctl -u stacksmith --no-pager -n 20"
    end
  end

  desc "Check deployment health"
  task :status do
    on roles(:app) do
      execute "sudo systemctl is-active stacksmith && sudo systemctl is-active php8.4-fpm"
      result = capture("curl -sk -o /dev/null -w '%{http_code}' https://127.0.0.1:9580/login.php")
      info "StackSmith HTTP: #{result}"
      api = capture("curl -sk -o /dev/null -w '%{http_code}' https://127.0.0.1:9580/api/k8s/v1/?api=clusters")
      info "K8s API HTTP: #{api}"
    end
  end

  desc "Run puppeteer smoke tests"
  task :test do
    run_locally do
      project = File.expand_path("../../../..", __FILE__)
      execute "cd #{project} && node test/smoke.js"
    end
  end

  desc "Build + deploy stacksmith-agent to all hypervisors"
  task :agent do
    run_locally do
      project = File.expand_path("../../../..", __FILE__)
      agent_dir = "#{project}/agent"

      info "Building agent binaries..."
      execute "cd #{agent_dir} && make linux && make windows"

      info "Deploying to KVM hosts..."
      %w[mc1desktop mc1-kvm-1].each do |host|
        execute "scp #{agent_dir}/build/linux/stacksmith-agent #{host}:/tmp/stacksmith-agent"
        execute "ssh #{host} 'sudo install /tmp/stacksmith-agent /opt/stacksmith/bin/stacksmith-agent && sudo systemctl restart stacksmith-agent 2>/dev/null || sudo nohup /opt/stacksmith/bin/stacksmith-agent -cert /etc/ssl/mcaster1.local/fullchain.pem -key /etc/ssl/mcaster1.local/star.mcaster1.local.key -token-file /opt/stacksmith/agent-token > /opt/stacksmith/logs/agent.log 2>&1 &'"
        info "  #{host}: deployed"
      end

      info "Deploying to Hyper-V hosts..."
      %w[spiritwalker grrcore casterclub].each do |host|
        execute "scp #{agent_dir}/build/windows/stacksmith-agent.exe #{host}:'C:\\stacksmith\\stacksmith-agent.exe'"
        execute "ssh #{host} \"Stop-Process -Name stacksmith-agent -Force -ErrorAction SilentlyContinue; Start-ScheduledTask -TaskName 'StackSmithAgent'\""
        info "  #{host}: deployed"
      end

      info "Agent deployed to all 5 hypervisors"
    end
  end

  desc "Full deploy: push + migrate + compile + restart + test"
  task :deploy do
    invoke "stacksmith:push"
    invoke "stacksmith:migrate"
    invoke "stacksmith:compile"
    invoke "stacksmith:status"
    invoke "stacksmith:test"
  end

end
