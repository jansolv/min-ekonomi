-- =============================================================================
-- Min Ekonomi — Idempotent migrering: Fas 2.1d (v2.0.0)
-- AI-Chatt Djupkoppling (context_family_asset_id) & Familjens AI-baskontext
-- Kompatibel med MySQL 8.0+ / MariaDB 10.6+ (phpMyAdmin på Miss Hosting)
-- Alla FK-typer matchar INT UNSIGNED i database/schema.sql.
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. Lägg till chat_sessions.context_family_asset_id (INT UNSIGNED NULL) om den saknas
SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'chat_sessions'
      AND COLUMN_NAME = 'context_family_asset_id'
);
SET @sql_col := IF(
    @has_col = 0,
    'ALTER TABLE `chat_sessions` ADD COLUMN `context_family_asset_id` INT UNSIGNED NULL AFTER `user_id`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_col;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Lägg till index idx_chat_sessions_family_asset (family_id, context_family_asset_id) om det saknas
SET @has_idx := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'chat_sessions'
      AND INDEX_NAME = 'idx_chat_sessions_family_asset'
);
SET @sql_idx := IF(
    @has_idx = 0,
    'ALTER TABLE `chat_sessions` ADD KEY `idx_chat_sessions_family_asset` (`family_id`, `context_family_asset_id`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_idx;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Lägg till FK fk_chat_sessions_context_asset om den saknas
SET @has_fk := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'chat_sessions'
      AND CONSTRAINT_NAME = 'fk_chat_sessions_context_asset'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_fk := IF(
    @has_fk = 0,
    'ALTER TABLE `chat_sessions` ADD CONSTRAINT `fk_chat_sessions_context_asset` FOREIGN KEY (`context_family_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql_fk;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. Säkerställ att family_newsletter_settings.ai_base_context finns (normalt skapad i 2.1c)
SET @has_tbl := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'family_newsletter_settings'
);
SET @has_ctx_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'family_newsletter_settings'
      AND COLUMN_NAME = 'ai_base_context'
);
SET @sql_ctx := IF(
    @has_tbl > 0 AND @has_ctx_col = 0,
    'ALTER TABLE `family_newsletter_settings` ADD COLUMN `ai_base_context` TEXT NULL AFTER `recipient_user_ids_json`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_ctx;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET FOREIGN_KEY_CHECKS = 1;
