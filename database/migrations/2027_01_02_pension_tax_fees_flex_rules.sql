-- =============================================================================
-- Min Ekonomi — Idempotent migrering: Svensk skattemodul, makroparametrar,
-- avgifter, återbetalningsskydd, trad-prognosränta och 2025 års flexregler
-- Datum: 2027-01-02 (v2.23.0)
-- Säker att köra flera gånger i phpMyAdmin på Miss Hosting (MySQL 8.0 / MariaDB 10.6).
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 1. Utöka pension_user_profiles med makro- & skatteparametrar
-- -----------------------------------------------------------------------------

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_user_profiles' AND COLUMN_NAME = 'display_mode'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_user_profiles` ADD COLUMN `display_mode` VARCHAR(16) NOT NULL DEFAULT ''REAL'' COMMENT ''REAL eller NOMINAL'' AFTER `estimated_tax_rate_pct`',
    'SELECT ''pension_user_profiles.display_mode finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_user_profiles' AND COLUMN_NAME = 'inflation_rate_pct'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_user_profiles` ADD COLUMN `inflation_rate_pct` DECIMAL(5,2) NOT NULL DEFAULT 2.00 COMMENT ''Förväntad årlig inflation (%)'' AFTER `display_mode`',
    'SELECT ''pension_user_profiles.inflation_rate_pct finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_user_profiles' AND COLUMN_NAME = 'slr_rate_pct'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_user_profiles` ADD COLUMN `slr_rate_pct` DECIMAL(5,2) NOT NULL DEFAULT 2.50 COMMENT ''Statslåneränta (%) för årlig avkastningsskatt'' AFTER `inflation_rate_pct`',
    'SELECT ''pension_user_profiles.slr_rate_pct finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_user_profiles' AND COLUMN_NAME = 'target_retirement_age'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_user_profiles` ADD COLUMN `target_retirement_age` TINYINT UNSIGNED NULL COMMENT ''Riktålder (NULL = auto från födelseår)'' AFTER `slr_rate_pct`',
    'SELECT ''pension_user_profiles.target_retirement_age finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_user_profiles' AND COLUMN_NAME = 'municipal_tax_rate_pct'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_user_profiles` ADD COLUMN `municipal_tax_rate_pct` DECIMAL(5,2) NOT NULL DEFAULT 32.40 COMMENT ''Kommunalskattesats (%)'' AFTER `target_retirement_age`',
    'SELECT ''pension_user_profiles.municipal_tax_rate_pct finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_user_profiles' AND COLUMN_NAME = 'state_tax_threshold_sek'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_user_profiles` ADD COLUMN `state_tax_threshold_sek` DECIMAL(16,2) NOT NULL DEFAULT 643100.00 COMMENT ''Skiktgräns statlig inkomstskatt (kr/år, beskattningsbar inkomst)'' AFTER `municipal_tax_rate_pct`',
    'SELECT ''pension_user_profiles.state_tax_threshold_sek finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_user_profiles' AND COLUMN_NAME = 'pbb_sek'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_user_profiles` ADD COLUMN `pbb_sek` DECIMAL(16,2) NOT NULL DEFAULT 59600.00 COMMENT ''Prisbasbelopp (PBB) för skalning av grundavdrag'' AFTER `state_tax_threshold_sek`',
    'SELECT ''pension_user_profiles.pbb_sek finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- -----------------------------------------------------------------------------
-- 2. Utöka pension_account_plans med avgifter, återbetalningsskydd,
--    trad-prognosränta, garantigolv och 2025 års flexibla uttagshändelser
-- -----------------------------------------------------------------------------

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_account_plans' AND COLUMN_NAME = 'capital_fee_pct'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `capital_fee_pct` DECIMAL(5,3) NOT NULL DEFAULT 0.000 COMMENT ''Årlig kapitalavgift (%)'' AFTER `payout_schedule_json`',
    'SELECT ''pension_account_plans.capital_fee_pct finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_account_plans' AND COLUMN_NAME = 'fixed_annual_fee_sek'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `fixed_annual_fee_sek` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT ''Fast årlig avgift (kr)'' AFTER `capital_fee_pct`',
    'SELECT ''pension_account_plans.fixed_annual_fee_sek finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_account_plans' AND COLUMN_NAME = 'has_repayment_protection'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `has_repayment_protection` TINYINT(1) NOT NULL DEFAULT 1 COMMENT ''1 = återbetalningsskydd, 0 = arvsvinst'' AFTER `fixed_annual_fee_sek`',
    'SELECT ''pension_account_plans.has_repayment_protection finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_account_plans' AND COLUMN_NAME = 'forecast_rate_pct'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `forecast_rate_pct` DECIMAL(5,2) NULL COMMENT ''Prognosränta (%) för traditionell försäkring'' AFTER `has_repayment_protection`',
    'SELECT ''pension_account_plans.forecast_rate_pct finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_account_plans' AND COLUMN_NAME = 'guaranteed_monthly_sek'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `guaranteed_monthly_sek` DECIMAL(16,2) NULL COMMENT ''Garanterat lägsta månadsbelopp (kr) för trad. försäkring'' AFTER `forecast_rate_pct`',
    'SELECT ''pension_account_plans.guaranteed_monthly_sek finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pension_account_plans' AND COLUMN_NAME = 'payout_events_json'
);
SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE `pension_account_plans` ADD COLUMN `payout_events_json` TEXT NULL COMMENT ''JSON-array av PAUSE/EXTEND-händelser (2025 års regler) för OCCUPATIONAL/PRIVATE'' AFTER `guaranteed_monthly_sek`',
    'SELECT ''pension_account_plans.payout_events_json finns redan'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
