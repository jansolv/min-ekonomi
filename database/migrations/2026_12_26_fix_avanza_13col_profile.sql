-- =============================================================================
-- Min Ekonomi — Migrering v2.2.1: Global Avanza 13-kolumners CSV-profil
--                                  & idempotent korrigering av globala Avanza-mallar
-- =============================================================================
-- Säker att köra flera gånger (idempotent). Påverkar enbart globala mallar
-- (family_id IS NULL) i `import_profiles`.
-- =============================================================================

-- 1. Lägg in global verifierad 13-kolumners Avanza-transaktionsprofil (2026-format)
INSERT INTO `import_profiles`
    (`family_id`, `source_name`, `file_kind`, `target_domain`, `format_fingerprint`, `profile_json`, `is_verified`)
SELECT NULL, 'Avanza', 'CSV', 'INVESTMENT_TRANSACTIONS',
       '585a65b2c5c17391c47b58cb1ba080695b6dcdefeec15c96a177a04968baa6ae',
       '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Transaktionsvaluta","Courtage","Valutakurs","Instrumentvaluta","ISIN","Resultat"],"column_map":{"transaction_date":"Datum","account":"Konto","broker_type_raw":"Typ av transaktion","instrument_name":"Värdepapper/beskrivning","quantity":"Antal","price_native":"Kurs","amount_sek":"Belopp","transaction_currency":"Transaktionsvaluta","fee_sek":"Courtage","fx_rate":"Valutakurs","instrument_currency":"Instrumentvaluta","isin":"ISIN","realized_result_sek":"Resultat"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}',
       1
WHERE NOT EXISTS (
    SELECT 1 FROM `import_profiles`
    WHERE `family_id` IS NULL AND `format_fingerprint` = '585a65b2c5c17391c47b58cb1ba080695b6dcdefeec15c96a177a04968baa6ae'
);

-- 2. Säkerställ att samtliga 4 globala Avanza-profiler har exakt korrekt profile_json
UPDATE `import_profiles`
SET `source_name`   = 'Avanza',
    `file_kind`     = 'CSV',
    `target_domain` = 'INVESTMENT_TRANSACTIONS',
    `profile_json`  = '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Courtage","Valuta","ISIN"],"column_map":{"transaction_date":"Datum","account":"Konto","broker_type_raw":"Typ av transaktion","instrument_name":"Värdepapper/beskrivning","quantity":"Antal","price_native":"Kurs","amount_sek":"Belopp","fee_sek":"Courtage","currency":"Valuta","isin":"ISIN"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}',
    `is_verified`   = 1
WHERE `family_id` IS NULL
  AND `format_fingerprint` = '2d7ec1f9594d285a0351c099570f67e2315cf6fa566f122ebe79f26b198242a1';

UPDATE `import_profiles`
SET `source_name`   = 'Avanza',
    `file_kind`     = 'CSV',
    `target_domain` = 'INVESTMENT_TRANSACTIONS',
    `profile_json`  = '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Courtage","Valuta","ISIN","Resultat"],"column_map":{"transaction_date":"Datum","account":"Konto","broker_type_raw":"Typ av transaktion","instrument_name":"Värdepapper/beskrivning","quantity":"Antal","price_native":"Kurs","amount_sek":"Belopp","fee_sek":"Courtage","currency":"Valuta","isin":"ISIN","realized_result_sek":"Resultat"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}',
    `is_verified`   = 1
WHERE `family_id` IS NULL
  AND `format_fingerprint` = '5178afa9583e6e671b8014932ce50922587ce8a8f6bd22c7c2878cafe6b9778f';

UPDATE `import_profiles`
SET `source_name`   = 'Avanza',
    `file_kind`     = 'CSV',
    `target_domain` = 'INVESTMENT_TRANSACTIONS',
    `profile_json`  = '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Transaktionsvaluta","Courtage","Valutakurs","Instrumentvaluta","ISIN","Resultat"],"column_map":{"transaction_date":"Datum","account":"Konto","broker_type_raw":"Typ av transaktion","instrument_name":"Värdepapper/beskrivning","quantity":"Antal","price_native":"Kurs","amount_sek":"Belopp","transaction_currency":"Transaktionsvaluta","fee_sek":"Courtage","fx_rate":"Valutakurs","instrument_currency":"Instrumentvaluta","isin":"ISIN","realized_result_sek":"Resultat"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}',
    `is_verified`   = 1
WHERE `family_id` IS NULL
  AND `format_fingerprint` = '585a65b2c5c17391c47b58cb1ba080695b6dcdefeec15c96a177a04968baa6ae';

UPDATE `import_profiles`
SET `source_name`   = 'Avanza',
    `file_kind`     = 'CSV',
    `target_domain` = 'INVESTMENT_POSITIONS',
    `profile_json`  = '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Konto","Namn","Volym","GAV","Marknadsvärde","Valuta","ISIN","Typ"],"column_map":{"account":"Konto","instrument_name":"Namn","quantity":"Volym","avg_cost_sek":"GAV","market_value_sek":"Marknadsvärde","currency":"Valuta","isin":"ISIN","asset_type":"Typ"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}',
    `is_verified`   = 1
WHERE `family_id` IS NULL
  AND `format_fingerprint` = 'be3c9a2adad2f66258aa6f155947521a665e26b95b6e75aeae6748ac12662e72';
