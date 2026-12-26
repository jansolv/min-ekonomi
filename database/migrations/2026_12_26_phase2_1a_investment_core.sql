-- =============================================================================
-- Min Ekonomi — Idempotent SQL-migrering för Fas 2.1a:
-- Databasgrund, Investeringskärna (5-stegs status, certifikatlänkar, sektorer/KPI),
-- Kurssynk-indikatorer (RSI_14, 1V, 1M) & utökad ai_usage_logs.workflow_type.
-- Körs i phpMyAdmin på Miss Hosting (MySQL 8.0+ / MariaDB 10.6+).
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS = 0;

-- -----------------------------------------------------------------------------
-- 1. Nya tabeller: sectors & kpi_definitions (37 -> 39 tabeller)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `sectors` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NULL COMMENT 'NULL = global standardsektor, annars familjespecifik',
    `name` VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sectors_family_name` (`family_id`, `name`),
    KEY `idx_sectors_family_active` (`family_id`, `is_active`, `sort_order`),
    CONSTRAINT `fk_sectors_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `kpi_definitions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NULL COMMENT 'NULL = global standardmall, annars familjespecifik',
    `sector_id` INT UNSIGNED NULL COMMENT 'NULL = universellt rådata-KPI för alla bolag',
    `name` VARCHAR(120) NOT NULL,
    `unit` VARCHAR(32) NOT NULL DEFAULT '',
    `extraction_hint` VARCHAR(255) NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_kpi_defs_family_sector` (`family_id`, `sector_id`, `sort_order`),
    CONSTRAINT `fk_kpi_defs_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_kpi_defs_sector` FOREIGN KEY (`sector_id`) REFERENCES `sectors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 2. Utöka family_assets (5-stegs status, underlying_asset_id, sektor, symbol)
-- -----------------------------------------------------------------------------

ALTER TABLE `family_assets`
    MODIFY COLUMN `asset_type` ENUM('STOCK', 'FUND', 'ETF', 'BOND', 'CERTIFICATE', 'CORPORATE_ACTION_SUB', 'OTHER') NOT NULL DEFAULT 'STOCK';

SET @col_fa_status := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND COLUMN_NAME = 'status'
);
SET @sql_fa_status := IF(
    @col_fa_status = 0,
    "ALTER TABLE `family_assets` ADD COLUMN `status` ENUM('ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST', 'EXITED', 'DELISTED_FROZEN') NOT NULL DEFAULT 'ACTIVE' AFTER `is_active`",
    'SELECT 1'
);
PREPARE stmt_fa_status FROM @sql_fa_status;
EXECUTE stmt_fa_status;
DEALLOCATE PREPARE stmt_fa_status;

-- Backfill status från befintlig is_active
UPDATE `family_assets`
SET `status` = CASE WHEN `is_active` = 1 THEN 'ACTIVE' ELSE 'EXITED' END
WHERE `status` = 'ACTIVE' AND `is_active` = 0;

SET @col_fa_under := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND COLUMN_NAME = 'underlying_asset_id'
);
SET @sql_fa_under := IF(
    @col_fa_under = 0,
    'ALTER TABLE `family_assets` ADD COLUMN `underlying_asset_id` INT UNSIGNED NULL AFTER `parent_asset_id`',
    'SELECT 1'
);
PREPARE stmt_fa_under FROM @sql_fa_under;
EXECUTE stmt_fa_under;
DEALLOCATE PREPARE stmt_fa_under;

SET @col_fa_dir := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND COLUMN_NAME = 'exposure_direction'
);
SET @sql_fa_dir := IF(
    @col_fa_dir = 0,
    "ALTER TABLE `family_assets` ADD COLUMN `exposure_direction` ENUM('LONG', 'INVERSE') NULL AFTER `underlying_asset_id`",
    'SELECT 1'
);
PREPARE stmt_fa_dir FROM @sql_fa_dir;
EXECUTE stmt_fa_dir;
DEALLOCATE PREPARE stmt_fa_dir;

SET @col_fa_sec := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND COLUMN_NAME = 'sector_id'
);
SET @sql_fa_sec := IF(
    @col_fa_sec = 0,
    'ALTER TABLE `family_assets` ADD COLUMN `sector_id` INT UNSIGNED NULL AFTER `asset_type`',
    'SELECT 1'
);
PREPARE stmt_fa_sec FROM @sql_fa_sec;
EXECUTE stmt_fa_sec;
DEALLOCATE PREPARE stmt_fa_sec;

SET @col_fa_sp := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND COLUMN_NAME = 'search_profile_json'
);
SET @sql_fa_sp := IF(
    @col_fa_sp = 0,
    'ALTER TABLE `family_assets` ADD COLUMN `search_profile_json` LONGTEXT NULL AFTER `status`',
    'SELECT 1'
);
PREPARE stmt_fa_sp FROM @sql_fa_sp;
EXECUTE stmt_fa_sp;
DEALLOCATE PREPARE stmt_fa_sp;

SET @col_fa_spu := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND COLUMN_NAME = 'search_profile_updated_at'
);
SET @sql_fa_spu := IF(
    @col_fa_spu = 0,
    'ALTER TABLE `family_assets` ADD COLUMN `search_profile_updated_at` DATETIME NULL AFTER `search_profile_json`',
    'SELECT 1'
);
PREPARE stmt_fa_spu FROM @sql_fa_spu;
EXECUTE stmt_fa_spu;
DEALLOCATE PREPARE stmt_fa_spu;

SET @col_fa_mic := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND COLUMN_NAME = 'market_mic'
);
SET @sql_fa_mic := IF(
    @col_fa_mic = 0,
    'ALTER TABLE `family_assets` ADD COLUMN `market_mic` VARCHAR(16) NULL AFTER `currency`',
    'SELECT 1'
);
PREPARE stmt_fa_mic FROM @sql_fa_mic;
EXECUTE stmt_fa_mic;
DEALLOCATE PREPARE stmt_fa_mic;

SET @col_fa_cty := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND COLUMN_NAME = 'country'
);
SET @sql_fa_cty := IF(
    @col_fa_cty = 0,
    'ALTER TABLE `family_assets` ADD COLUMN `country` VARCHAR(64) NULL AFTER `market_mic`',
    'SELECT 1'
);
PREPARE stmt_fa_cty FROM @sql_fa_cty;
EXECUTE stmt_fa_cty;
DEALLOCATE PREPARE stmt_fa_cty;

SET @col_fa_psym := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND COLUMN_NAME = 'price_symbol'
);
SET @sql_fa_psym := IF(
    @col_fa_psym = 0,
    'ALTER TABLE `family_assets` ADD COLUMN `price_symbol` VARCHAR(64) NULL AFTER `country`',
    'SELECT 1'
);
PREPARE stmt_fa_psym FROM @sql_fa_psym;
EXECUTE stmt_fa_psym;
DEALLOCATE PREPARE stmt_fa_psym;

-- Index på family_assets
SET @idx_fa_status := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND INDEX_NAME = 'idx_family_assets_family_status'
);
SET @sql_idx_fa_status := IF(
    @idx_fa_status = 0,
    'ALTER TABLE `family_assets` ADD KEY `idx_family_assets_family_status` (`family_id`, `status`)',
    'SELECT 1'
);
PREPARE stmt_idx_fa_status FROM @sql_idx_fa_status;
EXECUTE stmt_idx_fa_status;
DEALLOCATE PREPARE stmt_idx_fa_status;

SET @idx_fa_under := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND INDEX_NAME = 'idx_family_assets_family_underlying'
);
SET @sql_idx_fa_under := IF(
    @idx_fa_under = 0,
    'ALTER TABLE `family_assets` ADD KEY `idx_family_assets_family_underlying` (`family_id`, `underlying_asset_id`)',
    'SELECT 1'
);
PREPARE stmt_idx_fa_under FROM @sql_idx_fa_under;
EXECUTE stmt_idx_fa_under;
DEALLOCATE PREPARE stmt_idx_fa_under;

SET @idx_fa_sec := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND INDEX_NAME = 'idx_family_assets_sector'
);
SET @sql_idx_fa_sec := IF(
    @idx_fa_sec = 0,
    'ALTER TABLE `family_assets` ADD KEY `idx_family_assets_sector` (`sector_id`)',
    'SELECT 1'
);
PREPARE stmt_idx_fa_sec FROM @sql_idx_fa_sec;
EXECUTE stmt_idx_fa_sec;
DEALLOCATE PREPARE stmt_idx_fa_sec;

-- Foreign Keys på family_assets
SET @fk_fa_under := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND CONSTRAINT_NAME = 'fk_family_assets_underlying'
);
SET @sql_fk_fa_under := IF(
    @fk_fa_under = 0,
    'ALTER TABLE `family_assets` ADD CONSTRAINT `fk_family_assets_underlying` FOREIGN KEY (`underlying_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE stmt_fk_fa_under FROM @sql_fk_fa_under;
EXECUTE stmt_fk_fa_under;
DEALLOCATE PREPARE stmt_fk_fa_under;

SET @fk_fa_sec := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'family_assets' AND CONSTRAINT_NAME = 'fk_family_assets_sector'
);
SET @sql_fk_fa_sec := IF(
    @fk_fa_sec = 0,
    'ALTER TABLE `family_assets` ADD CONSTRAINT `fk_family_assets_sector` FOREIGN KEY (`sector_id`) REFERENCES `sectors` (`id`) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE stmt_fk_fa_sec FROM @sql_fk_fa_sec;
EXECUTE stmt_fk_fa_sec;
DEALLOCATE PREPARE stmt_fk_fa_sec;

-- -----------------------------------------------------------------------------
-- 3. Utöka daily_prices (RSI_14, Change_1V_Pct, Change_1M_Pct)
-- -----------------------------------------------------------------------------

SET @col_dp_rsi := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_prices' AND COLUMN_NAME = 'rsi_14'
);
SET @sql_dp_rsi := IF(
    @col_dp_rsi = 0,
    'ALTER TABLE `daily_prices` ADD COLUMN `rsi_14` DECIMAL(6,2) NULL AFTER `source`',
    'SELECT 1'
);
PREPARE stmt_dp_rsi FROM @sql_dp_rsi;
EXECUTE stmt_dp_rsi;
DEALLOCATE PREPARE stmt_dp_rsi;

SET @col_dp_1v := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_prices' AND COLUMN_NAME = 'change_1v_pct'
);
SET @sql_dp_1v := IF(
    @col_dp_1v = 0,
    'ALTER TABLE `daily_prices` ADD COLUMN `change_1v_pct` DECIMAL(8,2) NULL AFTER `rsi_14`',
    'SELECT 1'
);
PREPARE stmt_dp_1v FROM @sql_dp_1v;
EXECUTE stmt_dp_1v;
DEALLOCATE PREPARE stmt_dp_1v;

SET @col_dp_1m := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_prices' AND COLUMN_NAME = 'change_1m_pct'
);
SET @sql_dp_1m := IF(
    @col_dp_1m = 0,
    'ALTER TABLE `daily_prices` ADD COLUMN `change_1m_pct` DECIMAL(8,2) NULL AFTER `change_1v_pct`',
    'SELECT 1'
);
PREPARE stmt_dp_1m FROM @sql_dp_1m;
EXECUTE stmt_dp_1m;
DEALLOCATE PREPARE stmt_dp_1m;

-- -----------------------------------------------------------------------------
-- 4. Utöka ai_usage_logs (Fas 2.1 workflow_type & nullable user_id för SYSTEM_CRON)
-- -----------------------------------------------------------------------------

ALTER TABLE `ai_usage_logs`
    MODIFY COLUMN `user_id` INT UNSIGNED NULL,
    MODIFY COLUMN `workflow_type` ENUM(
        'CATEGORIZE_BATCH', 'ANALYZE_IMPORT_FORMAT', 'EXTRACT_DOCUMENT_ROWS',
        'FINANCE_CHAT', 'VISION_OCR', 'CHAT_SIMPLE', 'CHAT_DEEP',
        'REPORT_ANALYSIS', 'NEWS_SWEEP',
        'QUARTERLY_REPORT', 'REPORT_REWRITE', 'ENTITY_DISCOVERY',
        'DAILY_NEWS_SWEEP', 'WEEKLY_NEWSLETTER', 'SINGLE_ASSET_ANALYSIS'
    ) NOT NULL;

-- -----------------------------------------------------------------------------
-- 5. Idempotent Seed: 10 Globala Sektorer & ~30 KPI-definitioner (family_id IS NULL)
-- -----------------------------------------------------------------------------

INSERT INTO `sectors` (`family_id`, `name`, `description`, `is_active`, `sort_order`)
SELECT NULL, 'Industri & Verkstad', 'Tillverkande industri, verkstad, automation och komponentbolag', 1, 10
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Industri & Verkstad');

INSERT INTO `sectors` (`family_id`, `name`, `description`, `is_active`, `sort_order`)
SELECT NULL, 'Teknik & Mjukvara', 'Mjukvara, SaaS, halvledare, IT-konsulter och molntjänster', 1, 20
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Teknik & Mjukvara');

INSERT INTO `sectors` (`family_id`, `name`, `description`, `is_active`, `sort_order`)
SELECT NULL, 'Hälsovård & Läkemedel', 'Läkemedelsbolag, bioteknik och medicinteknik', 1, 30
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Hälsovård & Läkemedel');

INSERT INTO `sectors` (`family_id`, `name`, `description`, `is_active`, `sort_order`)
SELECT NULL, 'Finans & Investmentbolag', 'Banker, försäkring, nischbanker och substansdrivna investmentbolag', 1, 40
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Finans & Investmentbolag');

INSERT INTO `sectors` (`family_id`, `name`, `description`, `is_active`, `sort_order`)
SELECT NULL, 'Fastighet', 'Kommersiella fastighetsbolag, logistik och bostadsfastigheter', 1, 50
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Fastighet');

INSERT INTO `sectors` (`family_id`, `name`, `description`, `is_active`, `sort_order`)
SELECT NULL, 'Energi & Råvaror', 'Gruvdrift, smältverk, skog, energi och basmetaller', 1, 60
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Energi & Råvaror');

INSERT INTO `sectors` (`family_id`, `name`, `description`, `is_active`, `sort_order`)
SELECT NULL, 'Konsument & Handel', 'Dagligvaror, sällanköpsvaror, varumärken och e-handel', 1, 70
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Konsument & Handel');

INSERT INTO `sectors` (`family_id`, `name`, `description`, `is_active`, `sort_order`)
SELECT NULL, 'Telekom & Media', 'Teleoperatörer, fibernät, streaming och mediebolag', 1, 80
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Telekom & Media');

INSERT INTO `sectors` (`family_id`, `name`, `description`, `is_active`, `sort_order`)
SELECT NULL, 'Försvar & Säkerhet', 'Försvarsindustri, cyber-/fysisk säkerhet och övervakningsteknik', 1, 90
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Försvar & Säkerhet');

INSERT INTO `sectors` (`family_id`, `name`, `description`, `is_active`, `sort_order`)
SELECT NULL, 'Övrigt', 'Övriga noterade bolag, konglomerat och specialsituationsinnehav', 1, 100
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Övrigt');

-- 5A. Universella rådata-KPI:er (sector_id IS NULL, family_id IS NULL — gäller alla bolag)
INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, NULL, 'Omsättning', 'Mkr / MUSD / MEUR', 'Nettoomsättning (Net Sales / Revenue) för kvartalet', 10, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `kpi_definitions` WHERE `family_id` IS NULL AND `sector_id` IS NULL AND `name` = 'Omsättning');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, NULL, 'Rörelseresultat (EBIT)', 'Mkr / MUSD / MEUR', 'Rörelseresultat (Operating Profit / EBIT, ange om justerat)', 20, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `kpi_definitions` WHERE `family_id` IS NULL AND `sector_id` IS NULL AND `name` = 'Rörelseresultat (EBIT)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, NULL, 'EBITDA', 'Mkr / MUSD / MEUR', 'Rörelseresultat före av- och nedskrivningar', 30, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `kpi_definitions` WHERE `family_id` IS NULL AND `sector_id` IS NULL AND `name` = 'EBITDA');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, NULL, 'Årets / Periodens resultat', 'Mkr / MUSD / MEUR', 'Nettoresultat hänförligt till moderbolagets aktieägare', 40, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `kpi_definitions` WHERE `family_id` IS NULL AND `sector_id` IS NULL AND `name` = 'Årets / Periodens resultat');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, NULL, 'Fritt kassaflöde', 'Mkr / MUSD / MEUR', 'Kassaflöde från löpande verksamhet minus Capex (FCF)', 50, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `kpi_definitions` WHERE `family_id` IS NULL AND `sector_id` IS NULL AND `name` = 'Fritt kassaflöde');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, NULL, 'Capex', 'Mkr / MUSD / MEUR', 'Investeringar i materiella och immateriella anläggningstillgångar', 60, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `kpi_definitions` WHERE `family_id` IS NULL AND `sector_id` IS NULL AND `name` = 'Capex');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, NULL, 'Nettoskuld', 'Mkr / MUSD / MEUR', 'Räntebärande skulder inkl. leasing minus likvida medel', 70, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `kpi_definitions` WHERE `family_id` IS NULL AND `sector_id` IS NULL AND `name` = 'Nettoskuld');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, NULL, 'Utestående aktier', 'Miljoner st', 'Genomsnittligt eller utgående antal aktier efter utspädning', 80, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `kpi_definitions` WHERE `family_id` IS NULL AND `sector_id` IS NULL AND `name` = 'Utestående aktier');

-- 5B. Sektorspecifika KPI-definitioner (från Okalen + kompletterade branscher)
INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Orderingång & Book-to-Bill', 'Mkr / kvot', 'Kvartalets orderingång, organisk ordertillväxt och book-to-bill-kvot', 110, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Industri & Verkstad'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Orderingång & Book-to-Bill');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Organisk tillväxt & EBITA-marginal', '%', 'Organisk omsättningstillväxt samt justerad EBITA-marginal', 120, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Industri & Verkstad'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Organisk tillväxt & EBITA-marginal');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Återkommande intäkter (ARR / Recurring)', '% / MEUR', 'Andel återkommande moln- och prenumerationsintäkter samt organisk tillväxt', 110, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Teknik & Mjukvara'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Återkommande intäkter (ARR / Recurring)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Justerad rörelsemarginal', '%', 'Adjusted operating profit margin (%) i konstant valuta', 120, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Teknik & Mjukvara'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Justerad rörelsemarginal');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Net Revenue Retention (NRR)', '%', 'Kundretention inkl. merförsäljning för befintliga SaaS-kunder', 130, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Teknik & Mjukvara'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Net Revenue Retention (NRR)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Tillväxt i konstant valuta (CER)', '%', 'Omsättningstillväxt i fasta växelkurser (Constant Exchange Rates)', 110, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Hälsovård & Läkemedel'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Tillväxt i konstant valuta (CER)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'FoU-andel av omsättning (R&D %)', '%', 'Forsknings- och utvecklingskostnader i procent av omsättning samt pipeline-uppdateringar', 120, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Hälsovård & Läkemedel'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'FoU-andel av omsättning (R&D %)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Bruttomarginal (Hälsovård)', '%', 'Bruttomarginal efter produktmix, patentutgångar och pristryck', 130, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Hälsovård & Läkemedel'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Bruttomarginal (Hälsovård)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Substansvärde per aktie (NAV) & Rabatt', 'kr / %', 'Justerat substansvärde per aktie samt substansrabatt/premie mot börskurs', 110, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Finans & Investmentbolag'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Substansvärde per aktie (NAV) & Rabatt');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Räntenetto (NII) & K/I-tal', 'Mkr / %', 'Bankens räntenetto, provisionsnetto samt kostnad/intäkt-tal (C/I)', 120, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Finans & Investmentbolag'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Räntenetto (NII) & K/I-tal');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Kärnprimärkapitalrelation (CET1)', '%', 'Regulatorisk kapitaltäckning samt avkastning på eget kapital (ROE)', 130, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Finans & Investmentbolag'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Kärnprimärkapitalrelation (CET1)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Förvaltningsresultat & Belåningsgrad (LTV)', 'Mkr / %', 'Förvaltningsresultat per aktie, räntetäckningsgrad (ICR) och belåningsgrad (LTV)', 110, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Fastighet'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Förvaltningsresultat & Belåningsgrad (LTV)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Långsiktigt substansvärde (EPRA NRV)', 'kr/aktie', 'EPRA NRV per aktie samt genomsnittlig räntebindning och uthyrningsgrad', 120, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Fastighet'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Långsiktigt substansvärde (EPRA NRV)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Rörelseresultat exkl. PIR', 'Mkr', 'Rörelseresultat exklusive omvärdering av processlager (PIR)', 110, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Energi & Råvaror'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Rörelseresultat exkl. PIR');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Anrikad volym & metallhalter', 'kton / %', 'Anrikad malmvolym och genomsnittlig koppar-/zinkhalt per nyckelgruva', 120, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Energi & Råvaror'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Anrikad volym & metallhalter');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Organisk tillväxt (Volym / Pris / Mix)', '%', 'Uppdelning av organisk tillväxt mellan volym och pris/mix', 110, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Konsument & Handel'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Organisk tillväxt (Volym / Pris / Mix)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Bruttomarginal & Lageromsättning', '% / dagar', 'Bruttomarginal och lager i relation till försäljning', 120, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Konsument & Handel'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Bruttomarginal & Lageromsättning');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'ARPU & Kundbortfall (Churn)', 'kr/mån / %', 'Genomsnittlig intäkt per användare och kvartalsvis kundbortfall', 110, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Telekom & Media'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'ARPU & Kundbortfall (Churn)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'EBITDAaL & CapEx/Omsättning', 'Mkr / %', 'EBITDA efter leasingavskrivningar samt nätinvesteringar i procent av omsättning', 120, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Telekom & Media'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'EBITDAaL & CapEx/Omsättning');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Orderstock (Backlog)', 'Mdr / Mkr', 'Total orderstock och förväntad leveranshorisont kommande 12–36 månader', 110, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Försvar & Säkerhet'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Orderstock (Backlog)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Book-to-Bill (Försvar)', 'kvot', 'Orderingång dividerat med nettoomsättning för perioden', 120, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Försvar & Säkerhet'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Book-to-Bill (Försvar)');

INSERT INTO `kpi_definitions` (`family_id`, `sector_id`, `name`, `unit`, `extraction_hint`, `sort_order`, `is_active`)
SELECT NULL, s.`id`, 'Utdelning per aktie & Payout', 'kr / %', 'Föreslagen eller guidad utdelning per aktie samt utdelningsandel av vinst/FCF', 110, 1
FROM `sectors` s WHERE s.`family_id` IS NULL AND s.`name` = 'Övrigt'
  AND NOT EXISTS (SELECT 1 FROM `kpi_definitions` k WHERE k.`family_id` IS NULL AND k.`sector_id` = s.`id` AND k.`name` = 'Utdelning per aktie & Payout');

SET FOREIGN_KEY_CHECKS = 1;
