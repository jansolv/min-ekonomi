-- =============================================================================
-- Min Ekonomi — Idempotent migrering: Pensionsprofil, inbetalningar & skattefria uttag (v2.21.0)
-- Skapar tabellen pension_user_profiles samt lägger till kolumner för
-- skattefria uttag och framtida inbetalningar på pension_account_plans.
-- Kompatibel med MySQL 8.0+ / MariaDB 10.6+ (phpMyAdmin på Miss Hosting).
-- Alla FK-typer matchar INT UNSIGNED i database/schema.sql.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. Skapa tabellen pension_user_profiles (1:1 per familj & användare)
CREATE TABLE IF NOT EXISTS `pension_user_profiles` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `birth_month` CHAR(7) NULL COMMENT 'Format YYYY-MM, t.ex. 1963-06',
    `monthly_gross_salary_sek` DECIMAL(16,2) NULL COMMENT 'Bruttolön/mån i dagens penningvärde',
    `work_end_month` CHAR(7) NULL COMMENT 'Planerad sista arbetsmånad YYYY-MM',
    `ibb_sek` DECIMAL(16,2) NOT NULL DEFAULT 86600.00 COMMENT 'Inkomstbasbelopp (default 86 600 kr för 2027)',
    `estimated_tax_rate_pct` DECIMAL(5,2) NULL COMMENT 'Valfri uppskattad skattesats (%) på skattepliktiga uttag',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pension_user_profiles_family_user` (`family_id`, `user_id`),
    KEY `idx_pension_user_profiles_user` (`user_id`),
    CONSTRAINT `fk_pension_user_profiles_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pension_user_profiles_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Utöka pension_account_plans med is_tax_free_payout
SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'pension_account_plans'
      AND COLUMN_NAME = 'is_tax_free_payout'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `is_tax_free_payout` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = skattefritt uttag (redan skattade medel, t.ex. ISK/KF)'' AFTER `fixed_monthly_payout_sek`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Utöka pension_account_plans med contribution_mode
SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'pension_account_plans'
      AND COLUMN_NAME = 'contribution_mode'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `contribution_mode` VARCHAR(32) NOT NULL DEFAULT ''NONE'' COMMENT ''NONE|PUBLIC_INCOME|PUBLIC_PPM|SALARY_PCT|ITP1|FIXED_MONTHLY|DEFINED_BENEFIT_TARGET'' AFTER `is_tax_free_payout`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. Utöka pension_account_plans med contribution_monthly_sek
SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'pension_account_plans'
      AND COLUMN_NAME = 'contribution_monthly_sek'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `contribution_monthly_sek` DECIMAL(16,2) NULL COMMENT ''Fast månadsinbetalning vid FIXED_MONTHLY'' AFTER `contribution_mode`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. Utöka pension_account_plans med contribution_salary_pct
SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'pension_account_plans'
      AND COLUMN_NAME = 'contribution_salary_pct'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `contribution_salary_pct` DECIMAL(6,3) NULL COMMENT ''Procentsats av bruttolön vid SALARY_PCT (t.ex. 2.000 för ITPK)'' AFTER `contribution_monthly_sek`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 6. Utöka pension_account_plans med contribution_end_month
SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'pension_account_plans'
      AND COLUMN_NAME = 'contribution_end_month'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `contribution_end_month` CHAR(7) NULL COMMENT ''Valfri egen stoppmånad YYYY-MM för framtida inbetalningar'' AFTER `contribution_salary_pct`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 7. Utöka pension_account_plans med target_monthly_pension_sek
SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'pension_account_plans'
      AND COLUMN_NAME = 'target_monthly_pension_sek'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `target_monthly_pension_sek` DECIMAL(16,2) NULL COMMENT ''Förväntad månadspension vid fullt arbete till 65 för DEFINED_BENEFIT_TARGET'' AFTER `contribution_end_month`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET FOREIGN_KEY_CHECKS = 1;
