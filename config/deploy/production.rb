# Mcaster1StackSmith — Production (OVH Cloud)
#
# cap production deploy
# cap production stacksmith:push

# Uncomment when ready to deploy to OVH:
# server "ovh-us-west",
#   user: "bthlops",
#   roles: %w{app db web},
#   ssh_options: {
#     keys: %w(~/.ssh/id_rsa),
#     forward_agent: false,
#     auth_methods: %w(publickey),
#   }

set :stage, :production
set :branch, "master"
