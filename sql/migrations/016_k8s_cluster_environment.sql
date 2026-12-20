-- 016_k8s_cluster_environment.sql
-- Splits k8s_clusters into Home Lab vs Public Cloud environments and stores
-- per-environment metadata (Traefik dashboard, public service hostnames) so
-- the Public Cloud StackSmith page can render link cards without hard-coding.
--
-- Trigger context: 2026-04-29 build-out of mc1k8s-east-cloud + mc1k8s-west-cloud
-- on OVH KVM hosts, fronted by Traefik on each libvirt host.

ALTER TABLE k8s_clusters
    ADD COLUMN IF NOT EXISTS environment      VARCHAR(16)  NOT NULL DEFAULT 'homelab' AFTER name,
    ADD COLUMN IF NOT EXISTS region           VARCHAR(16)  DEFAULT NULL AFTER environment,
    ADD COLUMN IF NOT EXISTS libvirt_host     VARCHAR(96)  DEFAULT NULL AFTER region,
    ADD COLUMN IF NOT EXISTS traefik_api_url  VARCHAR(255) DEFAULT NULL AFTER libvirt_host,
    ADD COLUMN IF NOT EXISTS service_links    JSON         DEFAULT NULL AFTER traefik_api_url;

-- mc1k8s-east-cloud:
--   - On the homelab DB, the row already exists (created in the all-in-one-host era).
--     UPDATE moves it to public_cloud and refreshes endpoints to the new VM-based topology.
--   - On a fresh DB (production install), the row doesn't exist and the UPDATE matches
--     nothing — so INSERT...WHERE NOT EXISTS handles that case afterwards. Both paths
--     converge to the same desired state.
UPDATE k8s_clusters
SET environment     = 'public_cloud',
    region          = 'us-east',
    libvirt_host    = 'ovh-us-east-va-2.mediacast1.ai',
    api_server_url  = 'https://10.10.10.19:6443',
    traefik_api_url = 'https://traefik-east.mcaster1.com/api',
    service_links   = JSON_OBJECT(
        'grafana',      'https://k8s-east-grafana.mcaster1.com',
        'prometheus',   'https://k8s-east-prometheus.mcaster1.com',
        'alertmanager', 'https://k8s-east-alertmanager.mcaster1.com',
        'traefik',      'https://traefik-east.mcaster1.com/dashboard/',
        'apex',         'https://mc1k8s-east-cloud.mcaster1.com'
    )
WHERE name = 'mc1k8s-east-cloud';

INSERT INTO k8s_clusters (name, context, environment, region, libvirt_host, api_server_url,
                          auth_type, is_active, traefik_api_url, service_links)
SELECT 'mc1k8s-east-cloud', 'mc1k8s-east-cloud', 'public_cloud', 'us-east',
       'ovh-us-east-va-2.mediacast1.ai',
       'https://10.10.10.19:6443',
       'kubeconfig', 0,
       'https://traefik-east.mcaster1.com/api',
       JSON_OBJECT(
           'grafana',      'https://k8s-east-grafana.mcaster1.com',
           'prometheus',   'https://k8s-east-prometheus.mcaster1.com',
           'alertmanager', 'https://k8s-east-alertmanager.mcaster1.com',
           'traefik',      'https://traefik-east.mcaster1.com/dashboard/',
           'apex',         'https://mc1k8s-east-cloud.mcaster1.com'
       )
WHERE NOT EXISTS (SELECT 1 FROM k8s_clusters WHERE name = 'mc1k8s-east-cloud');

-- Insert the west cluster if it doesn't already exist (idempotent).
-- `context` is NOT NULL UNIQUE on this table — use the cluster name as the
-- kubeconfig context identifier (matches existing rows).
INSERT INTO k8s_clusters (name, context, environment, region, libvirt_host, api_server_url,
                          auth_type, is_active, traefik_api_url, service_links)
SELECT 'mc1k8s-west-cloud', 'mc1k8s-west-cloud', 'public_cloud', 'us-west',
       'ovh-us-west-or-2.mediacast1.ai',
       'https://10.10.10.91:6443',
       'kubeconfig', 0,
       'https://traefik-west.mcaster1.com/api',
       JSON_OBJECT(
           'grafana',      'https://k8s-west-grafana.mcaster1.com',
           'prometheus',   'https://k8s-west-prometheus.mcaster1.com',
           'alertmanager', 'https://k8s-west-alertmanager.mcaster1.com',
           'traefik',      'https://traefik-west.mcaster1.com/dashboard/',
           'apex',         'https://mc1k8s-west-cloud.mcaster1.com'
       )
WHERE NOT EXISTS (SELECT 1 FROM k8s_clusters WHERE name = 'mc1k8s-west-cloud');
