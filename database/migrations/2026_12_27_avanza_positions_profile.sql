-- =============================================================================
-- Min Ekonomi — Migrering: Global Avanza Positioner-profil (12 kolumner)
-- Kompatibel med MySQL 8.0+ och MariaDB 10.6+ (idempotent)
--
-- Kör denna fil i phpMyAdmin för att lägga till den verifierade globala
-- standardmallen för Avanzas 12-kolumners positions-CSV:
--   Kontonummer;Namn;Kortnamn;Volym;Marknadsvärde;GAV (SEK);GAV;Valuta;Land;ISIN;Marknad;Typ
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 1. Global verifierad 12-kolumners Avanza Positioner-profil (family_id IS NULL, is_verified = 1)
INSERT INTO `import_profiles`
    (`family_id`, `source_name`, `file_kind`, `target_domain`, `format_fingerprint`, `profile_json`, `is_verified`)
SELECT NULL, 'Avanza', 'CSV', 'INVESTMENT_POSITIONS',
       '9415f8faf8f7fd86532253b23029aa0bc29e00fba22d03ae1864024275c36f0b',
       '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Kontonummer","Namn","Kortnamn","Volym","Marknadsvärde","GAV (SEK)","GAV","Valuta","Land","ISIN","Marknad","Typ"],"column_map":{"account":"Kontonummer","instrument_name":"Namn","ticker":"Kortnamn","quantity":"Volym","market_value_sek":"Marknadsvärde","avg_cost_sek":"GAV (SEK)","currency":"Valuta","country":"Land","isin":"ISIN","market_mic":"Marknad","asset_type":"Typ"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Kontonummer"},"value_mappings":[]}',
       1
WHERE NOT EXISTS (
    SELECT 1 FROM `import_profiles`
    WHERE `family_id` IS NULL AND `format_fingerprint` = '9415f8faf8f7fd86532253b23029aa0bc29e00fba22d03ae1864024275c36f0b'
);

UPDATE `import_profiles`
SET `source_name`   = 'Avanza',
    `file_kind`     = 'CSV',
    `target_domain` = 'INVESTMENT_POSITIONS',
    `profile_json`  = '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Kontonummer","Namn","Kortnamn","Volym","Marknadsvärde","GAV (SEK)","GAV","Valuta","Land","ISIN","Marknad","Typ"],"column_map":{"account":"Kontonummer","instrument_name":"Namn","ticker":"Kortnamn","quantity":"Volym","market_value_sek":"Marknadsvärde","avg_cost_sek":"GAV (SEK)","currency":"Valuta","country":"Land","isin":"ISIN","market_mic":"Marknad","asset_type":"Typ"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Kontonummer"},"value_mappings":[]}',
    `is_verified`   = 1
WHERE `family_id` IS NULL
  AND `format_fingerprint` = '9415f8faf8f7fd86532253b23029aa0bc29e00fba22d03ae1864024275c36f0b';

-- 2. Utökade globala kolumnalias för AVANZA_POSITIONS (12-kolumners format)
INSERT INTO `column_header_aliases`
    (`family_id`, `scope_key`, `source_profile`, `source_header`, `canonical_field`, `is_active`)
VALUES
    (NULL, 'global:AVANZA_POS:kontonummer', 'AVANZA_POSITIONS', 'Kontonummer', 'account',    1),
    (NULL, 'global:AVANZA_POS:kortnamn',    'AVANZA_POSITIONS', 'Kortnamn',    'ticker',     1),
    (NULL, 'global:AVANZA_POS:land',        'AVANZA_POSITIONS', 'Land',        'country',    1),
    (NULL, 'global:AVANZA_POS:marknad',     'AVANZA_POSITIONS', 'Marknad',     'market_mic', 1),
    (NULL, 'global:AVANZA_POS:typ',         'AVANZA_POSITIONS', 'Typ',         'asset_type', 1)
ON DUPLICATE KEY UPDATE
    `canonical_field` = VALUES(`canonical_field`),
    `is_active`       = VALUES(`is_active`);
