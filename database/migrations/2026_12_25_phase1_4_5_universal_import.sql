-- =============================================================================
-- Min Ekonomi — Idempotent SQL-migrering för Fas 1.4.5:
-- Generell & Självlärande Importmotor (34 -> 37 tabeller)
-- Körs i phpMyAdmin på Miss Hosting (MySQL 8.0+ / MariaDB 10.6+).
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 1. Ny tabell: account_import_aliases (Domän 2)
CREATE TABLE IF NOT EXISTS `account_import_aliases` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `account_id` INT UNSIGNED NOT NULL,
    `source_name` VARCHAR(80) NOT NULL,
    `alias_bidx` CHAR(64) NOT NULL,
    `alias_label_masked` VARCHAR(80) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_acct_imp_alias_family_src_bidx` (`family_id`, `source_name`, `alias_bidx`),
    KEY `idx_acct_imp_alias_family_acct` (`family_id`, `account_id`),
    CONSTRAINT `fk_acct_imp_alias_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_acct_imp_alias_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Ny tabell: import_profiles (Domän 5)
CREATE TABLE IF NOT EXISTS `import_profiles` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NULL COMMENT 'NULL = global systemmall, INT = familjespecifik profil',
    `source_name` VARCHAR(80) NOT NULL,
    `file_kind` ENUM('CSV', 'XLSX', 'PDF_TEXT', 'OCR_VISION') NOT NULL DEFAULT 'CSV',
    `target_domain` ENUM('BANK_TRANSACTIONS', 'INVESTMENT_TRANSACTIONS', 'INVESTMENT_POSITIONS', 'ACCOUNT_BALANCES') NOT NULL,
    `format_fingerprint` CHAR(64) NOT NULL,
    `profile_json` JSON NOT NULL,
    `default_account_id` INT UNSIGNED NULL,
    `is_verified` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by_user_id` INT UNSIGNED NULL,
    `last_used_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_import_profiles_family_fp` (`family_id`, `format_fingerprint`),
    KEY `idx_import_profiles_domain` (`family_id`, `target_domain`, `is_verified`),
    CONSTRAINT `fk_import_profiles_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_import_profiles_default_acct` FOREIGN KEY (`default_account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_import_profiles_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Ny tabell: import_staging_sessions (Domän 5)
CREATE TABLE IF NOT EXISTS `import_staging_sessions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `token_hash` CHAR(64) NOT NULL,
    `family_id` INT UNSIGNED NOT NULL,
    `created_by_user_id` INT UNSIGNED NOT NULL,
    `original_filename_clean` VARCHAR(255) NOT NULL,
    `file_kind` ENUM('CSV', 'XLSX', 'PDF_TEXT', 'OCR_VISION') NOT NULL DEFAULT 'CSV',
    `proposed_profile_json` JSON NOT NULL,
    `payload_enc` MEDIUMTEXT NOT NULL,
    `gate_reasons_json` JSON NOT NULL,
    `status` ENUM('AWAITING_CONFIRMATION', 'COMMITTED', 'CANCELLED', 'EXPIRED') NOT NULL DEFAULT 'AWAITING_CONFIRMATION',
    `expires_at` DATETIME NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_import_staging_sessions_token` (`token_hash`),
    KEY `idx_import_staging_sessions_family_status` (`family_id`, `status`, `expires_at`),
    KEY `idx_import_staging_sessions_status_exp` (`status`, `expires_at`),
    CONSTRAINT `fk_import_staging_sessions_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_import_staging_sessions_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Utöka import_batches.source_type med ACCOUNT_BALANCES och UNIVERSAL_IMPORT
ALTER TABLE `import_batches`
    MODIFY COLUMN `source_type` ENUM(
        'SKANDIABANKEN_XLSX', 'SKANDIABANKEN_CSV', 'GENERIC_CSV',
        'AVANZA_TRANSACTIONS', 'AVANZA_POSITIONS', 'EXCEL_SEED',
        'VISION_OCR', 'PDF_TEXT', 'ACCOUNT_BALANCES', 'UNIVERSAL_IMPORT'
    ) NOT NULL;

-- 5. Lägg till import_profile_id + index + FK på import_batches (idempotent)
SET @col_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'import_batches'
      AND COLUMN_NAME = 'import_profile_id'
);
SET @sql_add_col := IF(
    @col_exists = 0,
    'ALTER TABLE `import_batches` ADD COLUMN `import_profile_id` INT UNSIGNED NULL AFTER `account_id`, ADD KEY `idx_import_batches_family_profile` (`family_id`, `import_profile_id`)',
    'SELECT 1'
);
PREPARE stmt_add_col FROM @sql_add_col;
EXECUTE stmt_add_col;
DEALLOCATE PREPARE stmt_add_col;

SET @fk_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'import_batches'
      AND CONSTRAINT_NAME = 'fk_import_batches_profile'
);
SET @sql_add_fk := IF(
    @fk_exists = 0,
    'ALTER TABLE `import_batches` ADD CONSTRAINT `fk_import_batches_profile` FOREIGN KEY (`import_profile_id`) REFERENCES `import_profiles` (`id`) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE stmt_add_fk FROM @sql_add_fk;
EXECUTE stmt_add_fk;
DEALLOCATE PREPARE stmt_add_fk;

-- 6. Utöka ai_usage_logs.workflow_type med ANALYZE_IMPORT_FORMAT
ALTER TABLE `ai_usage_logs`
    MODIFY COLUMN `workflow_type` ENUM(
        'CATEGORIZE_BATCH', 'ANALYZE_IMPORT_FORMAT', 'VISION_OCR',
        'CHAT_SIMPLE', 'CHAT_DEEP', 'REPORT_ANALYSIS', 'NEWS_SWEEP'
    ) NOT NULL;

-- 7. Idempotent seed av globala verifierade formatprofiler (Skandiabanken & Avanza)
INSERT INTO `import_profiles`
    (`family_id`, `source_name`, `file_kind`, `target_domain`, `format_fingerprint`, `profile_json`, `is_verified`)
SELECT NULL, 'Skandiabanken', 'CSV', 'BANK_TRANSACTIONS',
       'fc47e81ec0197f78b7d6bbd9dfe3afe4b5ce1853ef10f02392842e6e6ef369a7',
       '{"adapter":"SKANDIABANKEN","header_row_index":1,"expected_headers":["Bokföringsdag","Valutadag","Beskrivning","Belopp","Saldo"],"column_map":{"booking_date":"Bokföringsdag","value_date":"Valutadag","description":"Beskrivning","amount":"Belopp","running_balance_sek":"Saldo"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"METADATA_CELL","metadata_row_index":0},"value_mappings":[]}',
       1
WHERE NOT EXISTS (
    SELECT 1 FROM `import_profiles`
    WHERE `family_id` IS NULL AND `format_fingerprint` = 'fc47e81ec0197f78b7d6bbd9dfe3afe4b5ce1853ef10f02392842e6e6ef369a7'
);

INSERT INTO `import_profiles`
    (`family_id`, `source_name`, `file_kind`, `target_domain`, `format_fingerprint`, `profile_json`, `is_verified`)
SELECT NULL, 'Skandiabanken', 'XLSX', 'BANK_TRANSACTIONS',
       '652ec10f98a8d212b56a1c72811963feeade09ddca3b4aba59c7314e622b2a02',
       '{"adapter":"SKANDIABANKEN","header_row_index":3,"expected_headers":["Bokf. datum","Beskrivning","Belopp","Saldo"],"column_map":{"booking_date":"Bokf. datum","description":"Beskrivning","amount":"Belopp","running_balance_sek":"Saldo"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"METADATA_CELL","metadata_row_index":0},"value_mappings":[]}',
       1
WHERE NOT EXISTS (
    SELECT 1 FROM `import_profiles`
    WHERE `family_id` IS NULL AND `format_fingerprint` = '652ec10f98a8d212b56a1c72811963feeade09ddca3b4aba59c7314e622b2a02'
);

INSERT INTO `import_profiles`
    (`family_id`, `source_name`, `file_kind`, `target_domain`, `format_fingerprint`, `profile_json`, `is_verified`)
SELECT NULL, 'Skandiabanken Kreditkort', 'XLSX', 'BANK_TRANSACTIONS',
       '8703bc656e2f6cc8bf311ea7ecc0452f63a0f7efe736541f6c6c7f5e84761690',
       '{"adapter":"SKANDIABANKEN","header_row_index":0,"expected_headers":["Köpdatum","Inköpsställe","Belopp"],"column_map":{"booking_date":"Köpdatum","description":"Inköpsställe","amount":"Belopp"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"NONE"},"value_mappings":[]}',
       1
WHERE NOT EXISTS (
    SELECT 1 FROM `import_profiles`
    WHERE `family_id` IS NULL AND `format_fingerprint` = '8703bc656e2f6cc8bf311ea7ecc0452f63a0f7efe736541f6c6c7f5e84761690'
);

INSERT INTO `import_profiles`
    (`family_id`, `source_name`, `file_kind`, `target_domain`, `format_fingerprint`, `profile_json`, `is_verified`)
SELECT NULL, 'Avanza', 'CSV', 'INVESTMENT_TRANSACTIONS',
       '2d7ec1f9594d285a0351c099570f67e2315cf6fa566f122ebe79f26b198242a1',
       '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Courtage","Valuta","ISIN"],"column_map":{"transaction_date":"Datum","account":"Konto","broker_type_raw":"Typ av transaktion","instrument_name":"Värdepapper/beskrivning","quantity":"Antal","price_native":"Kurs","amount_sek":"Belopp","fee_sek":"Courtage","currency":"Valuta","isin":"ISIN"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}',
       1
WHERE NOT EXISTS (
    SELECT 1 FROM `import_profiles`
    WHERE `family_id` IS NULL AND `format_fingerprint` = '2d7ec1f9594d285a0351c099570f67e2315cf6fa566f122ebe79f26b198242a1'
);

INSERT INTO `import_profiles`
    (`family_id`, `source_name`, `file_kind`, `target_domain`, `format_fingerprint`, `profile_json`, `is_verified`)
SELECT NULL, 'Avanza', 'CSV', 'INVESTMENT_POSITIONS',
       'be3c9a2adad2f66258aa6f155947521a665e26b95b6e75aeae6748ac12662e72',
       '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Konto","Namn","Volym","GAV","Marknadsvärde","Valuta","ISIN","Typ"],"column_map":{"account":"Konto","instrument_name":"Namn","quantity":"Volym","avg_cost_sek":"GAV","market_value_sek":"Marknadsvärde","currency":"Valuta","isin":"ISIN","asset_type":"Typ"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}',
       1
WHERE NOT EXISTS (
    SELECT 1 FROM `import_profiles`
    WHERE `family_id` IS NULL AND `format_fingerprint` = 'be3c9a2adad2f66258aa6f155947521a665e26b95b6e75aeae6748ac12662e72'
);
