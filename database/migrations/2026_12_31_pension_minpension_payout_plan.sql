-- =============================================================================
-- Min Ekonomi — Idempotent migrering: minPension PDF-import & Uttagsprognos (v2.19.0)
-- Skapar tabellen pension_account_plans (1:1 mot accounts.id) och utökar
-- import_batches.source_type med 'PENSION_SNAPSHOT'.
-- Kompatibel med MySQL 8.0+ / MariaDB 10.6+ (phpMyAdmin på Miss Hosting).
-- Alla FK-typer matchar INT UNSIGNED i database/schema.sql.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. Skapa tabellen pension_account_plans (1:1 mot accounts.id för account_category = 'PENSION')
CREATE TABLE IF NOT EXISTS `pension_account_plans` (
    `account_id` INT UNSIGNED NOT NULL,
    `family_id` INT UNSIGNED NOT NULL,
    `pension_category` ENUM('PUBLIC', 'OCCUPATIONAL', 'PRIVATE') NOT NULL DEFAULT 'OCCUPATIONAL',
    `pension_subtype` ENUM('INCOME_PENSION', 'PREMIUM_PENSION', 'DEFINED_BENEFIT', 'TRADITIONAL', 'FUND', 'DEPOT') NOT NULL DEFAULT 'FUND',
    `expected_annual_return_pct` DECIMAL(6,2) NOT NULL DEFAULT 2.10,
    `payout_start_month` CHAR(7) NULL COMMENT 'Format YYYY-MM, t.ex. 2028-06',
    `payout_duration_type` ENUM('FIXED_YEARS', 'LIFETIME') NOT NULL DEFAULT 'LIFETIME',
    `payout_duration_years` INT UNSIGNED NULL,
    `divisor_override` DECIMAL(6,2) NULL COMMENT 'Valfritt manuellt delningstal för LIFETIME',
    `fixed_monthly_payout_sek` DECIMAL(12,2) NULL COMMENT 'Månatligt belopp för förmånsbestämd pension',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`account_id`),
    KEY `idx_pension_plans_family_category` (`family_id`, `pension_category`),
    CONSTRAINT `fk_pension_plans_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pension_plans_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Utöka import_batches.source_type med 'PENSION_SNAPSHOT' om det saknas
SET @has_pension_snapshot_enum := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'import_batches'
      AND COLUMN_NAME = 'source_type'
      AND COLUMN_TYPE LIKE '%''PENSION_SNAPSHOT''%'
);
SET @sql_import_source_enum := IF(
    @has_pension_snapshot_enum = 0,
    'ALTER TABLE `import_batches` MODIFY COLUMN `source_type` ENUM(''SKANDIABANKEN_XLSX'', ''SKANDIABANKEN_CSV'', ''GENERIC_CSV'', ''AVANZA_TRANSACTIONS'', ''AVANZA_POSITIONS'', ''EXCEL_SEED'', ''VISION_OCR'', ''PDF_TEXT'', ''ACCOUNT_BALANCES'', ''UNIVERSAL_IMPORT'', ''AI_DOCUMENT'', ''PENSION_SNAPSHOT'') NOT NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql_import_source_enum;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET FOREIGN_KEY_CHECKS = 1;
