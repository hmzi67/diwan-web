-- =============================================================================
-- 019_download_attempt_keys.sql
--
-- download_attempts.key_hash — the licence key each issue-download.php attempt
-- presented, as the same keyed hash licenses.license_key_hash uses (never the
-- key itself). Lets DownloadService throttle per key as well as per IP.
--
-- Applied to production on: <fill in when run>
-- Idempotent: guarded via information_schema, same pattern as 002 and 004.
-- Additive only: existing rows keep key_hash NULL and simply age out.
-- =============================================================================

SET NAMES utf8mb4;

DELIMITER $$

CREATE PROCEDURE _migration_019()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'download_attempts' AND COLUMN_NAME = 'key_hash'
  ) THEN
    ALTER TABLE download_attempts
      ADD COLUMN key_hash CHAR(64) NULL
        COMMENT 'hash_hmac(sha256, normalised key, APP_KEY), as licenses.license_key_hash'
        AFTER ip,
      ADD KEY idx_attempts_key_time (key_hash, attempted_at);
  END IF;
END$$

DELIMITER ;

CALL _migration_019();
DROP PROCEDURE _migration_019;
