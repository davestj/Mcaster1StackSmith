-- 019_stacksmith_api_tokens.sql
-- API tokens this StackSmith issues. The peer puts the plaintext token in their
-- `ss_peers.bearer_token` and uses it to call our /api/peers/v1/* endpoints.
-- Tokens are stored ONLY as bcrypt hashes; plaintext is shown to the operator
-- exactly once at issuance.

CREATE TABLE IF NOT EXISTS ss_api_tokens (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(96)  NOT NULL,                  -- e.g. "peer:stacksmith.mcaster1.local"
    token_prefix    VARCHAR(16)  NOT NULL,                  -- first 8 hex chars — for matching incoming auth without bcrypt-checking every row
    token_hash      VARCHAR(255) NOT NULL,                  -- bcrypt of the random token
    scope           VARCHAR(16)  NOT NULL DEFAULT 'readonly', -- readonly | full
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    last_used_at    DATETIME     DEFAULT NULL,
    last_used_ip    VARCHAR(64)  DEFAULT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_prefix (token_prefix),
    UNIQUE KEY uq_token_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ss_api_token_audit (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    token_id        INT UNSIGNED NOT NULL,
    used_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    remote_ip       VARCHAR(64)  DEFAULT NULL,
    endpoint        VARCHAR(96)  DEFAULT NULL,
    http_status     SMALLINT UNSIGNED DEFAULT NULL,
    KEY idx_token (token_id, used_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
