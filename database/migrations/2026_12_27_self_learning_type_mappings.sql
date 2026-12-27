-- =============================================================================
-- Min Ekonomi v2.4.0 — Primitiv-baserad självlärande importmotor
-- Kompatibel med MySQL 8.0+ och MariaDB 10.6+ (idempotent, körbar i phpMyAdmin)
--
-- Ändringar:
--   1. Skapar tabellen `import_type_mappings` (4-nivås typmappning mot 10 primitiver)
--   2. Lägger till kolumnen `deduplicate_paired_issue_qty` på `import_profiles`
--   3. Förseedar 44 globala standardmappningar (31 historiska Avanza-typer +
--      13 Nordnet/svenska/engelska standardtermer) utan att skriva över USER_MANUAL
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 1. Tabell: import_type_mappings
CREATE TABLE IF NOT EXISTS `import_type_mappings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NULL COMMENT 'NULL = global standardmappning, satt = familjespecifik',
    `profile_id` INT UNSIGNED NULL COMMENT 'NULL = generell för familj/globalt, satt = bunden till specifik formatprofil',
    `scope_key` VARCHAR(191) NOT NULL COMMENT 'Deterministisk nyckel som förhindrar MySQL NULL-dubbletter',
    `raw_type_normalized` VARCHAR(120) NOT NULL,
    `raw_type_sample` VARCHAR(120) NOT NULL,
    `primitive_code` VARCHAR(40) NOT NULL,
    `source` ENUM('GLOBAL_SEED', 'AI_CONFIRMED', 'USER_MANUAL', 'PROMOTED_GLOBAL') NOT NULL DEFAULT 'GLOBAL_SEED',
    `confidence` TINYINT UNSIGNED NOT NULL DEFAULT 100,
    `ai_reason` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_import_type_mappings_scope_key` (`scope_key`),
    KEY `idx_import_type_mappings_lookup` (`family_id`, `profile_id`, `raw_type_normalized`),
    KEY `idx_import_type_mappings_norm` (`raw_type_normalized`),
    CONSTRAINT `fk_import_type_mappings_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_import_type_mappings_profile` FOREIGN KEY (`profile_id`) REFERENCES `import_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Kolumn på import_profiles: deduplicate_paired_issue_qty (idempotent)
SET @col_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'import_profiles'
      AND COLUMN_NAME = 'deduplicate_paired_issue_qty'
);
SET @sql_add_col := IF(
    @col_exists = 0,
    'ALTER TABLE `import_profiles` ADD COLUMN `deduplicate_paired_issue_qty` TINYINT(1) NOT NULL DEFAULT 1 AFTER `is_verified`',
    'SELECT ''deduplicate_paired_issue_qty finns redan'''
);
PREPARE stmt_add_col FROM @sql_add_col;
EXECUTE stmt_add_col;
DEALLOCATE PREPARE stmt_add_col;

-- 3. Global seed: 31 historiska Avanza-typer + 13 Nordnet/svenska/engelska standardtermer
INSERT INTO `import_type_mappings`
    (`family_id`, `profile_id`, `scope_key`, `raw_type_normalized`, `raw_type_sample`, `primitive_code`, `source`, `confidence`, `ai_reason`)
VALUES
    -- 31 historiska Avanza-typer
    (NULL, NULL, 'global:any:köp',                              'köp',                              'Köp',                              'TRADE_BUY',           'GLOBAL_SEED', 100, 'Standardmappning (Avanza/svenska): köp av värdepapper'),
    (NULL, NULL, 'global:any:sälj',                             'sälj',                             'Sälj',                             'TRADE_SELL',          'GLOBAL_SEED', 100, 'Standardmappning (Avanza/svenska): sälj av värdepapper'),
    (NULL, NULL, 'global:any:insättning',                       'insättning',                       'Insättning',                       'CASH_DEPOSIT',        'GLOBAL_SEED', 100, 'Standardmappning: likvidinsättning till konto'),
    (NULL, NULL, 'global:any:uttag',                            'uttag',                            'Uttag',                            'CASH_WITHDRAWAL',     'GLOBAL_SEED', 100, 'Standardmappning: likviduttag från konto'),
    (NULL, NULL, 'global:any:utdelning',                        'utdelning',                        'Utdelning',                        'INCOME_CASH',         'GLOBAL_SEED', 100, 'Standardmappning: kontantutdelning (ändrar ej antal)'),
    (NULL, NULL, 'global:any:utbetalning aktielån',             'utbetalning aktielån',             'Utbetalning aktielån',             'INCOME_CASH',         'GLOBAL_SEED', 100, 'Standardmappning: ersättning för aktieutlåning'),
    (NULL, NULL, 'global:any:inlåningsränta',                   'inlåningsränta',                   'Inlåningsränta',                   'INCOME_CASH',         'GLOBAL_SEED', 100, 'Standardmappning: ränteintäkt på likvida medel'),
    (NULL, NULL, 'global:any:utlåningsränta',                   'utlåningsränta',                   'Utlåningsränta',                   'EXPENSE_OR_TAX',      'GLOBAL_SEED', 100, 'Standardmappning: skuldränta / avgift'),
    (NULL, NULL, 'global:any:ränta',                            'ränta',                            'Ränta',                            'INCOME_CASH',         'GLOBAL_SEED', 100, 'Standardmappning: ränteintäkt'),
    (NULL, NULL, 'global:any:avkastningsskatt',                 'avkastningsskatt',                 'Avkastningsskatt',                 'EXPENSE_OR_TAX',      'GLOBAL_SEED', 100, 'Standardmappning: schablon-/avkastningsskatt'),
    (NULL, NULL, 'global:any:utländsk källskatt',               'utländsk källskatt',               'Utländsk källskatt',               'EXPENSE_OR_TAX',      'GLOBAL_SEED', 100, 'Standardmappning: utländsk källskatt på utdelning'),
    (NULL, NULL, 'global:any:preliminärskatt',                 'preliminärskatt',                 'Preliminärskatt',                 'EXPENSE_OR_TAX',      'GLOBAL_SEED', 100, 'Standardmappning: preliminärskatt'),
    (NULL, NULL, 'global:any:preliminärskatt kapitalränta',    'preliminärskatt kapitalränta',    'Preliminärskatt kapitalränta',    'EXPENSE_OR_TAX',      'GLOBAL_SEED', 100, 'Standardmappning: preliminärskatt på kapitalränta'),
    (NULL, NULL, 'global:any:preliminärskatt utdelning',       'preliminärskatt utdelning',       'Preliminärskatt utdelning',       'EXPENSE_OR_TAX',      'GLOBAL_SEED', 100, 'Standardmappning: preliminärskatt på utdelning (ändrar ej antal)'),
    (NULL, NULL, 'global:any:prelskatt utdelning',              'prelskatt utdelning',              'Prelskatt utdelning',              'EXPENSE_OR_TAX',      'GLOBAL_SEED', 100, 'Standardmappning: preliminärskatt på utdelning (kortform)'),
    (NULL, NULL, 'global:any:återbetalning utländsk källskatt', 'återbetalning utländsk källskatt', 'Återbetalning utländsk källskatt', 'INCOME_CASH',         'GLOBAL_SEED', 100, 'Standardmappning: återbetald källskatt'),
    (NULL, NULL, 'global:any:flytt från annat pensionsbolag',   'flytt från annat pensionsbolag',   'Flytt från annat pensionsbolag',   'CASH_DEPOSIT',        'GLOBAL_SEED', 100, 'Standardmappning: kapitalflytt in'),
    (NULL, NULL, 'global:any:överföring',                       'överföring',                       'Överföring',                       'INTERNAL_TRANSFER',   'GLOBAL_SEED', 100, 'Standardmappning: intern överföring'),
    (NULL, NULL, 'global:any:byte',                             'byte',                             'Byte',                             'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: värdepappersbyte / ISIN-byte'),
    (NULL, NULL, 'global:any:byte värdepapper',                 'byte värdepapper',                 'Byte värdepapper',                 'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: byte av värdepapper / ISIN'),
    (NULL, NULL, 'global:any:inlösen',                          'inlösen',                          'Inlösen',                          'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: inlösen eller förfall'),
    (NULL, NULL, 'global:any:nyemission',                       'nyemission',                       'Nyemission',                       'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: tilldelning/inlägg i nyemission'),
    (NULL, NULL, 'global:any:teckning likvid',                  'teckning likvid',                  'Teckning likvid',                  'COST_ADJUST_ONLY',    'GLOBAL_SEED', 100, 'Standardmappning: betalningsben vid teckning (ej dubbelräknat antal)'),
    (NULL, NULL, 'global:any:teckning inlägg',                  'teckning inlägg',                  'Teckning inlägg',                  'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: inläggning av tecknade andelar'),
    (NULL, NULL, 'global:any:teckning rätter',                  'teckning rätter',                  'Teckning rätter',                  'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: teckning med teckningsrätter'),
    (NULL, NULL, 'global:any:tilldelning nyemission',           'tilldelning nyemission',           'Tilldelning nyemission',           'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: tilldelning i nyemission'),
    (NULL, NULL, 'global:any:utdelning värdepapper',            'utdelning värdepapper',            'Utdelning värdepapper',            'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: sakutdelning av värdepapper'),
    (NULL, NULL, 'global:any:värdepappersinsättning',           'värdepappersinsättning',           'Värdepappersinsättning',           'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: inkommande värdepappersflytt'),
    (NULL, NULL, 'global:any:värdepappersuttag',                'värdepappersuttag',                'Värdepappersuttag',                'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: utgående värdepappersflytt'),
    (NULL, NULL, 'global:any:inbokning',                        'inbokning',                        'Inbokning',                        'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning: inbokning av värdepapper'),
    (NULL, NULL, 'global:any:övrigt',                           'övrigt',                           'Övrigt',                           'EXPENSE_OR_TAX',      'GLOBAL_SEED', 100, 'Standardmappning: övriga avgifter eller justeringar'),

    -- 13 Nordnet / svenska / engelska standardtermer
    (NULL, NULL, 'global:any:köpt',                             'köpt',                             'KÖPT',                             'TRADE_BUY',           'GLOBAL_SEED', 100, 'Standardmappning (Nordnet): köp av värdepapper'),
    (NULL, NULL, 'global:any:sålt',                             'sålt',                             'SÅLT',                             'TRADE_SELL',          'GLOBAL_SEED', 100, 'Standardmappning (Nordnet): sälj av värdepapper'),
    (NULL, NULL, 'global:any:omvandling inlägg',                'omvandling inlägg',                'OMVANDLING INLÄGG',                'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning (Nordnet): inlägg vid bolagshändelse'),
    (NULL, NULL, 'global:any:omvandling uttag',                 'omvandling uttag',                 'OMVANDLING UTTAG',                 'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning (Nordnet): uttag vid bolagshändelse'),
    (NULL, NULL, 'global:any:buy',                              'buy',                              'BUY',                              'TRADE_BUY',           'GLOBAL_SEED', 100, 'Standardmappning (EN): köp av värdepapper'),
    (NULL, NULL, 'global:any:sell',                             'sell',                             'SELL',                             'TRADE_SELL',          'GLOBAL_SEED', 100, 'Standardmappning (EN): sälj av värdepapper'),
    (NULL, NULL, 'global:any:dividend',                         'dividend',                         'DIVIDEND',                         'INCOME_CASH',         'GLOBAL_SEED', 100, 'Standardmappning (EN): kontantutdelning'),
    (NULL, NULL, 'global:any:withholding tax',                  'withholding tax',                  'WITHHOLDING TAX',                  'EXPENSE_OR_TAX',      'GLOBAL_SEED', 100, 'Standardmappning (EN): källskatt'),
    (NULL, NULL, 'global:any:deposit',                          'deposit',                          'DEPOSIT',                          'CASH_DEPOSIT',        'GLOBAL_SEED', 100, 'Standardmappning (EN): insättning'),
    (NULL, NULL, 'global:any:withdrawal',                       'withdrawal',                       'WITHDRAWAL',                       'CASH_WITHDRAWAL',     'GLOBAL_SEED', 100, 'Standardmappning (EN): uttag'),
    (NULL, NULL, 'global:any:interest',                         'interest',                         'INTEREST',                         'INCOME_CASH',         'GLOBAL_SEED', 100, 'Standardmappning (EN): ränteintäkt'),
    (NULL, NULL, 'global:any:split',                            'split',                            'SPLIT',                            'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning (EN): aktiesplit'),
    (NULL, NULL, 'global:any:transfer',                         'transfer',                         'TRANSFER',                         'INTERNAL_TRANSFER',   'GLOBAL_SEED', 100, 'Standardmappning (EN): intern överföring')
ON DUPLICATE KEY UPDATE
    `raw_type_sample` = IF(`source` = 'USER_MANUAL', `raw_type_sample`, VALUES(`raw_type_sample`)),
    `primitive_code`  = IF(`source` = 'USER_MANUAL', `primitive_code`,  VALUES(`primitive_code`)),
    `confidence`      = IF(`source` = 'USER_MANUAL', `confidence`,      VALUES(`confidence`)),
    `ai_reason`       = IF(`source` = 'USER_MANUAL', `ai_reason`,       VALUES(`ai_reason`));

-- 4. Lägg till IMPORT_TYPE_CLASSIFY i ai_usage_logs.workflow_type
ALTER TABLE `ai_usage_logs`
    MODIFY COLUMN `workflow_type` ENUM('CATEGORIZE_BATCH', 'ANALYZE_IMPORT_FORMAT', 'IMPORT_TYPE_CLASSIFY', 'EXTRACT_DOCUMENT_ROWS', 'FINANCE_CHAT', 'VISION_OCR', 'CHAT_SIMPLE', 'CHAT_DEEP', 'REPORT_ANALYSIS', 'NEWS_SWEEP', 'QUARTERLY_REPORT', 'REPORT_REWRITE', 'ENTITY_DISCOVERY', 'DAILY_NEWS_SWEEP', 'WEEKLY_NEWSLETTER', 'SINGLE_ASSET_ANALYSIS') NOT NULL;
