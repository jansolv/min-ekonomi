-- =============================================================================
-- Min Ekonomi — Idempotent migrering: Fas 2.2 (v2.2.0)
-- Privata pensionskonton (PENSION + owner_user_id), fullmakter (account_access_grants)
-- samt global 11-kolumns Avanza CSV-formatprofil (inkl. Resultat).
-- Kompatibel med MySQL 8.0+ / MariaDB 10.6+ (phpMyAdmin på Miss Hosting).
-- Alla FK-typer matchar INT UNSIGNED i database/schema.sql.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. Utöka accounts.account_category med värdet 'PENSION' om det saknas
SET @has_pension_enum := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'accounts'
      AND COLUMN_NAME = 'account_category'
      AND COLUMN_TYPE LIKE '%''PENSION''%'
);
SET @sql_enum := IF(
    @has_pension_enum = 0,
    'ALTER TABLE `accounts` MODIFY COLUMN `account_category` ENUM(''LIQUID_BANK'', ''CREDIT_CARD'', ''INVESTMENT'', ''PENSION'', ''RECEIVABLE'', ''LIABILITY'', ''MANUAL_ASSET'') NOT NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql_enum;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Lägg till accounts.owner_user_id (INT UNSIGNED NULL) om den saknas
SET @has_owner_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'accounts'
      AND COLUMN_NAME = 'owner_user_id'
);
SET @sql_owner_col := IF(
    @has_owner_col = 0,
    'ALTER TABLE `accounts` ADD COLUMN `owner_user_id` INT UNSIGNED NULL AFTER `account_category`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_owner_col;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Lägg till index idx_accounts_family_owner (family_id, owner_user_id) om det saknas
SET @has_owner_idx := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'accounts'
      AND INDEX_NAME = 'idx_accounts_family_owner'
);
SET @sql_owner_idx := IF(
    @has_owner_idx = 0,
    'ALTER TABLE `accounts` ADD KEY `idx_accounts_family_owner` (`family_id`, `owner_user_id`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_owner_idx;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. Lägg till FK fk_accounts_owner_user (ON DELETE RESTRICT) om den saknas
SET @has_owner_fk := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'accounts'
      AND CONSTRAINT_NAME = 'fk_accounts_owner_user'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_owner_fk := IF(
    @has_owner_fk = 0,
    'ALTER TABLE `accounts` ADD CONSTRAINT `fk_accounts_owner_user` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT',
    'SELECT 1'
);
PREPARE stmt FROM @sql_owner_fk;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. Skapa tabellen account_access_grants (läsfullmakt för privata pensionskonton)
CREATE TABLE IF NOT EXISTS `account_access_grants` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `account_id` INT UNSIGNED NOT NULL,
    `granted_to_user_id` INT UNSIGNED NOT NULL,
    `granted_by_user_id` INT UNSIGNED NOT NULL,
    `access_level` ENUM('READ_ONLY') NOT NULL DEFAULT 'READ_ONLY',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_account_access_grants_acct_user` (`family_id`, `account_id`, `granted_to_user_id`),
    KEY `idx_account_access_grants_grantee` (`family_id`, `granted_to_user_id`, `account_id`),
    CONSTRAINT `fk_acct_access_grants_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_acct_access_grants_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_acct_access_grants_grantee` FOREIGN KEY (`granted_to_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_acct_access_grants_grantor` FOREIGN KEY (`granted_by_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Idempotent seed av globala verifierade Avanza CSV-formatprofiler (0 AI-tokens)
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
SELECT NULL, 'Avanza', 'CSV', 'INVESTMENT_TRANSACTIONS',
       '5178afa9583e6e671b8014932ce50922587ce8a8f6bd22c7c2878cafe6b9778f',
       '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Courtage","Valuta","ISIN","Resultat"],"column_map":{"transaction_date":"Datum","account":"Konto","broker_type_raw":"Typ av transaktion","instrument_name":"Värdepapper/beskrivning","quantity":"Antal","price_native":"Kurs","amount_sek":"Belopp","fee_sek":"Courtage","currency":"Valuta","isin":"ISIN","realized_result_sek":"Resultat"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}',
       1
WHERE NOT EXISTS (
    SELECT 1 FROM `import_profiles`
    WHERE `family_id` IS NULL AND `format_fingerprint` = '5178afa9583e6e671b8014932ce50922587ce8a8f6bd22c7c2878cafe6b9778f'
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

SET FOREIGN_KEY_CHECKS = 1;
