-- ============================================================================
-- Min Ekonomi — Idempotent migrering (v2.3.5)
-- Säkerställer kolumner för cross-device Magic Link-godkännande,
-- initiator-bindning och Desktop PWA-flagga (`requested_from_pwa`).
-- ============================================================================

SET @db := DATABASE();

-- 1. poll_token_hash
SET @sql := (
    SELECT IF(
        EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'login_tokens' AND COLUMN_NAME = 'poll_token_hash'
        ),
        'SELECT 1',
        'ALTER TABLE `login_tokens` ADD COLUMN `poll_token_hash` CHAR(64) NULL AFTER `token_hash`'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. browser_cookie_hash (SHA-256-hash av initiator-cookien)
SET @sql := (
    SELECT IF(
        EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'login_tokens' AND COLUMN_NAME = 'browser_cookie_hash'
        ),
        'SELECT 1',
        'ALTER TABLE `login_tokens` ADD COLUMN `browser_cookie_hash` CHAR(64) NULL AFTER `poll_token_hash`'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. device_name
SET @sql := (
    SELECT IF(
        EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'login_tokens' AND COLUMN_NAME = 'device_name'
        ),
        'SELECT 1',
        'ALTER TABLE `login_tokens` ADD COLUMN `device_name` VARCHAR(120) NOT NULL DEFAULT '''' AFTER `challenge_id`'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. requested_from_pwa
SET @sql := (
    SELECT IF(
        EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'login_tokens' AND COLUMN_NAME = 'requested_from_pwa'
        ),
        'SELECT 1',
        'ALTER TABLE `login_tokens` ADD COLUMN `requested_from_pwa` TINYINT(1) NOT NULL DEFAULT 0 AFTER `device_name`'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5. status
SET @sql := (
    SELECT IF(
        EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'login_tokens' AND COLUMN_NAME = 'status'
        ),
        'SELECT 1',
        'ALTER TABLE `login_tokens` ADD COLUMN `status` ENUM(''pending'', ''approved'', ''consumed'', ''expired'', ''revoked'') NOT NULL DEFAULT ''pending'' AFTER `requested_from_pwa`'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 6. approved_at
SET @sql := (
    SELECT IF(
        EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'login_tokens' AND COLUMN_NAME = 'approved_at'
        ),
        'SELECT 1',
        'ALTER TABLE `login_tokens` ADD COLUMN `approved_at` DATETIME NULL AFTER `expires_at`'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 7. Unikt index på poll_token_hash
SET @sql := (
    SELECT IF(
        EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'login_tokens' AND INDEX_NAME = 'uq_login_tokens_poll_token_hash'
        ),
        'SELECT 1',
        'ALTER TABLE `login_tokens` ADD UNIQUE KEY `uq_login_tokens_poll_token_hash` (`poll_token_hash`)'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 8. Index på (status, expires_at)
SET @sql := (
    SELECT IF(
        EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'login_tokens' AND INDEX_NAME = 'idx_login_tokens_status_expires'
        ),
        'SELECT 1',
        'ALTER TABLE `login_tokens` ADD KEY `idx_login_tokens_status_expires` (`status`, `expires_at`)'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
