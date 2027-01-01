-- =============================================================================
-- Min Ekonomi — Idempotent migrering: Flerstegs-, del- och pausbart uttag (v2.22.0)
-- Lägger till payout_schedule_json på pension_account_plans för Allmän pension
-- (Inkomstpension & Premiepension, 0/25/50/75/100 %).
-- Kompatibel med MySQL 8.0+ / MariaDB 10.6+ (phpMyAdmin på Miss Hosting).
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'pension_account_plans'
      AND COLUMN_NAME = 'payout_schedule_json'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `payout_schedule_json` TEXT NULL COMMENT ''JSON-array av {start_month: YYYY-MM, payout_pct: 0|25|50|75|100} för PUBLIC'' AFTER `target_monthly_pension_sek`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
