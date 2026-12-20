-- 012_security_groups.sql — extend pre-existing security_groups infra with
-- slug + scope + default-active flags, plus trusted_subnets table and
-- security_group_renders log. Idempotent against an already-populated DB.
-- No FK constraints (project rule).

-- ── Extend security_groups (existing) ──
ALTER TABLE security_groups
    ADD COLUMN IF NOT EXISTS slug       VARCHAR(100) NULL UNIQUE AFTER name,
    ADD COLUMN IF NOT EXISTS scope      ENUM('homelab','public','any') NOT NULL DEFAULT 'any' AFTER description,
    ADD COLUMN IF NOT EXISTS is_default TINYINT(1) NOT NULL DEFAULT 0 AFTER scope,
    ADD COLUMN IF NOT EXISTS is_active  TINYINT(1) NOT NULL DEFAULT 1 AFTER is_default;

-- ── Trusted SUBNETS list (canonical /root/.env source). NEW table. ──
CREATE TABLE IF NOT EXISTS trusted_subnets (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cidr            VARCHAR(64) NOT NULL UNIQUE,
    label           VARCHAR(255),
    added_by        VARCHAR(64),
    is_active       TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Render log (audit + rollback). NEW or already present. ──
CREATE TABLE IF NOT EXISTS security_group_renders (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    hostname        VARCHAR(255) NOT NULL,
    backend         ENUM('ufw','iptables') NOT NULL,
    rendered_script MEDIUMTEXT NOT NULL,
    sha256          CHAR(64) NOT NULL,
    rendered_at     DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_host (hostname),
    INDEX idx_sha (sha256),
    INDEX idx_when (rendered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Seed canonical security groups (UPSERT by name, then sync slug/scope) ──
INSERT INTO security_groups (name, description) VALUES
    ('admin-trusted',  'SSH + admin/mgmt ports allowed only from trusted SUBNETS'),
    ('public-web',     'HTTP/80 + HTTPS/443 open to the world'),
    ('public-dns',     'DNS 53 udp+tcp for BIND9 authoritatives'),
    ('mail-public',    'SMTP/Submission/IMAPS/POP3S/Sieve for mail servers'),
    ('streaming',      'Streaming audio/video port ranges 8200-8600 + 9300-9999'),
    ('saint-synergy',  'Saint Synergy Sync prod (open) + staging/dev (home only)'),
    ('rfc1918-trust',  'Allow all from 10/8, 172.16/12, 192.168/16')
ON DUPLICATE KEY UPDATE description = VALUES(description);

UPDATE security_groups SET slug='admin-trusted', scope='any',     is_default=1, is_active=1 WHERE name='admin-trusted';
UPDATE security_groups SET slug='public-web',    scope='any',     is_default=1, is_active=1 WHERE name='public-web';
UPDATE security_groups SET slug='public-dns',    scope='public',  is_default=0, is_active=1 WHERE name='public-dns';
UPDATE security_groups SET slug='mail-public',   scope='public',  is_default=0, is_active=1 WHERE name='mail-public';
UPDATE security_groups SET slug='streaming',     scope='any',     is_default=0, is_active=1 WHERE name='streaming';
UPDATE security_groups SET slug='saint-synergy', scope='any',     is_default=0, is_active=1 WHERE name='saint-synergy';
UPDATE security_groups SET slug='rfc1918-trust', scope='homelab', is_default=1, is_active=1 WHERE name='rfc1918-trust';

-- ── Seed canonical trusted subnets from /root/.env ──
INSERT IGNORE INTO trusted_subnets (cidr, label, added_by) VALUES
    ('50.190.31.254/27',  'Dave home /27 + work',     'seed'),
    ('50.190.31.248/29',  'Dave home /29',            'seed'),
    ('15.204.91.208/29',  'OVH us-west /29',          'seed'),
    ('135.148.27.174/29', 'OVH us-east /29',          'seed'),
    ('15.204.8.181/29',   'OVH /29 (legacy)',         'seed'),
    ('15.204.157.72/32',  'OVH addl IP -> K8s worker','seed'),
    ('15.204.157.73/32',  'OVH addl IP -> K8s worker','seed'),
    ('15.204.55.173/32',  'OVH addl IP',              'seed'),
    ('15.204.242.120/32', 'ovh-us-east-va-2',         'seed'),
    ('15.204.118.226/32', 'ovh-us-west-or-2',         'seed');

-- ── Seed rules using EXISTING column names (security_group_id, protocol, cidr, description) ──
-- public-web
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 80,  80,  '0.0.0.0/0', 'HTTP'  FROM security_groups WHERE slug='public-web';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 443, 443, '0.0.0.0/0', 'HTTPS' FROM security_groups WHERE slug='public-web';

-- public-dns
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'udp', 53, 53, '0.0.0.0/0', 'DNS query'        FROM security_groups WHERE slug='public-dns';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 53, 53, '0.0.0.0/0', 'DNS EDNS0 + AXFR' FROM security_groups WHERE slug='public-dns';

-- mail-public
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT sg.id, 'tcp', p.port, p.port, '0.0.0.0/0', p.label
FROM security_groups sg
JOIN (
    SELECT 25 AS port,  'SMTP'        AS label UNION ALL
    SELECT 110, 'POP3' UNION ALL SELECT 143, 'IMAP' UNION ALL
    SELECT 465, 'SMTPS' UNION ALL SELECT 587, 'Submission' UNION ALL
    SELECT 993, 'IMAPS' UNION ALL SELECT 995, 'POP3S' UNION ALL
    SELECT 4190, 'Sieve'
) p ON 1=1
WHERE sg.slug='mail-public';

-- streaming
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 8200, 8600, '0.0.0.0/0', 'streaming TCP' FROM security_groups WHERE slug='streaming';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 9300, 9999, '0.0.0.0/0', 'streaming TCP' FROM security_groups WHERE slug='streaming';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'udp', 9300, 9999, '0.0.0.0/0', 'streaming UDP' FROM security_groups WHERE slug='streaming';

-- saint-synergy
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 8603, 8603, '0.0.0.0/0',        'SSS prod HTTPS'      FROM security_groups WHERE slug='saint-synergy';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 8606, 8606, '0.0.0.0/0',        'SSS prod redirect'   FROM security_groups WHERE slug='saint-synergy';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 8703, 8703, '50.190.31.249/32', 'SSS staging HTTPS'   FROM security_groups WHERE slug='saint-synergy';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 8706, 8706, '50.190.31.249/32', 'SSS staging redirect' FROM security_groups WHERE slug='saint-synergy';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 8803, 8803, '50.190.31.249/32', 'SSS dev HTTPS'       FROM security_groups WHERE slug='saint-synergy';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', 8806, 8806, '50.190.31.249/32', 'SSS dev redirect'    FROM security_groups WHERE slug='saint-synergy';

-- rfc1918-trust — broad allow from internal blocks
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', NULL, NULL, '10.0.0.0/8',     'allow all from 10/8'      FROM security_groups WHERE slug='rfc1918-trust';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', NULL, NULL, '172.16.0.0/12',  'allow all from 172.16/12' FROM security_groups WHERE slug='rfc1918-trust';
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT id, 'tcp', NULL, NULL, '192.168.0.0/16', 'allow all from 192.168/16' FROM security_groups WHERE slug='rfc1918-trust';

-- admin-trusted — admin/mgmt ports. cidr stays as marker '__SUBNETS_ENV__';
-- the renderer expands it to per-subnet rules at apply time using trusted_subnets.
INSERT INTO security_group_rules (security_group_id, protocol, port_from, port_to, cidr, description)
SELECT sg.id, 'tcp', p.port_from, p.port_to, '__SUBNETS_ENV__', p.label
FROM security_groups sg
JOIN (
    SELECT 22 port_from,    22 port_to,    'SSH'              label UNION ALL
    SELECT 22048,           22048,         'SSH alt port'           UNION ALL
    SELECT 8000,            8000,          'admin/api'              UNION ALL
    SELECT 8020,            8020,          'admin/api'              UNION ALL
    SELECT 9090,            9090,          'mgmt UI'                UNION ALL
    SELECT 3306,            3306,          'MariaDB'                UNION ALL
    SELECT 5432,            5432,          'Postgres'               UNION ALL
    SELECT 2375,            2376,          'Docker API'             UNION ALL
    SELECT 7585,            7586,          'Mcaster1DBOpsMan'       UNION ALL
    SELECT 10000,           10000,         'Webmin'
) p ON 1=1
WHERE sg.slug='admin-trusted';
