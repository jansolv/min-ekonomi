-- ============================================================================
-- Min Ekonomi — Idempotent migrering (v2.3.1)
-- Matchar Min Listas 3-stegs Magic Link med visuell 2-siffrig kontrollkod,
-- enhetsnamn, same-browser-cookie och polling (utan manuell kodinmatning).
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

-- 2. browser_cookie_hash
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

-- 4. status
SET @sql := (
    SELECT IF(
        EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'login_tokens' AND COLUMN_NAME = 'status'
        ),
        'SELECT 1',
        'ALTER TABLE `login_tokens` ADD COLUMN `status` ENUM(''pending'', ''approved'', ''consumed'', ''expired'', ''revoked'') NOT NULL DEFAULT ''pending'' AFTER `device_name`'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5. approved_at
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

-- 6. Unikt index på poll_token_hash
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

-- 7. Index på (status, expires_at)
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

-- 8. Backfill för befintliga rader
UPDATE `login_tokens`
SET `status` = 'consumed'
WHERE `consumed_at` IS NOT NULL AND `status` = 'pending';

UPDATE `login_tokens`
SET `status` = 'expired'
WHERE `consumed_at` IS NULL AND `expires_at` <= NOW() AND `status` = 'pending';
