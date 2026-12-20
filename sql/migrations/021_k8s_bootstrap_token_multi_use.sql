-- 021_k8s_bootstrap_token_multi_use.sql
-- DaemonSet-friendly bootstrap tokens. Each pod in the DS registers with the
-- same token; we count uses up to max_uses then mark consumed.
-- Default max_uses=1 keeps backward compatibility with anything that issued
-- via the original single-use API.

ALTER TABLE k8s_bootstrap_tokens
    ADD COLUMN IF NOT EXISTS max_uses  INT UNSIGNED NOT NULL DEFAULT 1 AFTER expires_at,
    ADD COLUMN IF NOT EXISTS use_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER max_uses;
