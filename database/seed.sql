-- =============================================================================
-- Min Ekonomi — Global Seed-data (Idempotent)
-- Innehåller:
--   1. 23 standardmappningar för Avanza-transaktionstyper (transaction_type_mappings)
--   2. Standardmallar för kolumnrubriker (column_header_aliases) för Skandiabanken & Avanza
--   3. Jämförelseindex OMXSPI i global_assets
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 1. 23 Avanza-transaktionstyper (Okalens 20-beteendens corporate action-modell)
-- -----------------------------------------------------------------------------

INSERT INTO `transaction_type_mappings`
    (`family_id`, `scope_key`, `institution`, `broker_type_raw`, `canonical_behavior_code`, `affects_quantity`, `affects_cost_basis`, `affects_cash`, `description`, `is_active`)
VALUES
    (NULL, 'global:AVANZA:kop',                      'AVANZA', 'Köp',                      'BUY',                     1, 1, 1, 'Köp av värdepapper (ökar antal & GAV-underlag)', 1),
    (NULL, 'global:AVANZA:salj',                     'AVANZA', 'Sälj',                     'SELL',                    1, 1, 1, 'Försäljning av värdepapper (minskar antal, realiserar resultat)', 1),
    (NULL, 'global:AVANZA:utdelning',                'AVANZA', 'Utdelning',                'DIVIDEND',                0, 0, 1, 'Kontantutdelning', 1),
    (NULL, 'global:AVANZA:utlandsk_kallskatt',       'AVANZA', 'Utländsk källskatt',       'WITHHOLDING_TAX',         0, 0, 1, 'Utländsk källskatt på utdelning', 1),
    (NULL, 'global:AVANZA:aterbetalning_utlandsk_kallskatt', 'AVANZA', 'Återbetalning utländsk källskatt', 'FOREIGN_TAX_REFUND', 0, 0, 1, 'Återbetalning av utländsk källskatt (positivt kassaflöde, minskar skatt)', 1),
    (NULL, 'global:AVANZA:preliminarskatt',          'AVANZA', 'Preliminärskatt',         'PRELIMINARY_TAX',         0, 0, 1, 'Preliminärskatt på utdelning/ränta', 1),
    (NULL, 'global:AVANZA:avkastningsskatt',         'AVANZA', 'Avkastningsskatt',         'ACCOUNT_TAX',             0, 0, 1, 'Schablon-/avkastningsskatt (KF m.fl.)', 1),
    (NULL, 'global:AVANZA:ranta',                    'AVANZA', 'Ränta',                    'INTEREST_INCOME',         0, 0, 1, 'Ränteintäkt på likvida medel', 1),
    (NULL, 'global:AVANZA:utlaningsranta',           'AVANZA', 'Utlåningsränta',           'LENDING_INTEREST',        0, 0, 1, 'Ersättning för aktieutlåning', 1),
    (NULL, 'global:AVANZA:kreditranta',              'AVANZA', 'Kreditränta',              'MARGIN_INTEREST',         0, 0, 1, 'Räntekostnad på värdepapperskredit', 1),
    (NULL, 'global:AVANZA:insattning',               'AVANZA', 'Insättning',               'CASH_DEPOSIT',            0, 0, 1, 'Insättning av likvida medel till konto', 1),
    (NULL, 'global:AVANZA:uttag',                    'AVANZA', 'Uttag',                    'CASH_WITHDRAWAL',         0, 0, 1, 'Uttag av likvida medel från konto', 1),
    (NULL, 'global:AVANZA:intern_overforing',        'AVANZA', 'Intern överföring',        'INTERNAL_TRANSFER',       0, 0, 1, 'Intern likvidöverföring mellan Avanza-konton', 1),
    (NULL, 'global:AVANZA:split',                    'AVANZA', 'Split',                    'SPLIT',                   1, 0, 0, 'Aktiesplit (justerar antal utan nytt anskaffningsvärde)', 1),
    (NULL, 'global:AVANZA:omvand_split',             'AVANZA', 'Omvänd split',             'REVERSE_SPLIT',           1, 0, 0, 'Omvänd split / sammanläggning', 1),
    (NULL, 'global:AVANZA:inlosen',                  'AVANZA', 'Inlösen',                  'REDEMPTION',              1, 1, 1, 'Inlösen av aktier/inlösenaktier', 1),
    (NULL, 'global:AVANZA:inlosenlikvid',            'AVANZA', 'Inlösenlikvid',            'REDEMPTION_CASH',         0, 0, 1, 'Kontant inlösenlikvid', 1),
    (NULL, 'global:AVANZA:nyemission',               'AVANZA', 'Nyemission',               'RIGHTS_ISSUE',            1, 1, 1, 'Tilldelning eller teckning i nyemission', 1),
    (NULL, 'global:AVANZA:teckning',                 'AVANZA', 'Teckning',                 'SUBSCRIPTION',            1, 1, 1, 'Teckning av nya aktier/BTA/BTU', 1),
    (NULL, 'global:AVANZA:avknoppning',              'AVANZA', 'Avknoppning',              'SPINOFF',                 1, 1, 0, 'Utdelning av dotterbolag / avknoppning', 1),
    (NULL, 'global:AVANZA:fusion',                   'AVANZA', 'Fusion',                   'MERGER',                  1, 1, 0, 'Fusion / uppköp mot aktier', 1),
    (NULL, 'global:AVANZA:namnbyte',                 'AVANZA', 'Namnbyte',                 'NAME_OR_ISIN_CHANGE',     1, 0, 0, 'Namnbyte eller ISIN-byte (länkas via parent_asset_id)', 1),
    (NULL, 'global:AVANZA:vardepappersoverforing',   'AVANZA', 'Värdepappersöverföring',   'SECURITY_TRANSFER',       1, 1, 0, 'Flytt av värdepapper in/ut från konto', 1),
    (NULL, 'global:AVANZA:ovrigt',                   'AVANZA', 'Övrigt',                   'OTHER_FEE_OR_ADJUSTMENT', 0, 0, 1, 'Övriga avgifter, justeringar eller återbetalningar', 1),
    (NULL, 'global:AVANZA:prelskatt_utdelning',      'AVANZA', 'Prelskatt utdelning',      'WITHHOLDING_TAX',         0, 0, 1, 'Preliminär källskatt på utdelning (Avanza-kortform)', 1),
    (NULL, 'global:AVANZA:preliminarskatt_utdelning','AVANZA', 'Preliminärskatt utdelning','WITHHOLDING_TAX',         0, 0, 1, 'Preliminärskatt på utdelning', 1),
    (NULL, 'global:AVANZA:preliminarskatt_ranta',    'AVANZA', 'Preliminärskatt kapitalränta','PRELIMINARY_TAX',      0, 0, 1, 'Preliminärskatt på kapitalränta', 1),
    (NULL, 'global:AVANZA:utbetalning_aktielan',     'AVANZA', 'Utbetalning aktielån',     'LENDING_INTEREST',        0, 0, 1, 'Utbetalning av ersättning från aktielån', 1),
    (NULL, 'global:AVANZA:flytt_pensionsbolag',      'AVANZA', 'Flytt från annat pensionsbolag','INTERNAL_TRANSFER',   0, 0, 1, 'Flytt av kapital från annat bolag', 1),
    (NULL, 'global:AVANZA:vardepappersinsattning',   'AVANZA', 'Värdepappersinsättning',   'SECURITY_TRANSFER',       1, 1, 0, 'Inkommande flytt av värdepapper', 1),
    (NULL, 'global:AVANZA:vardepappersuttag',        'AVANZA', 'Värdepappersuttag',        'SECURITY_TRANSFER',       1, 1, 0, 'Utgående flytt av värdepapper', 1),
    (NULL, 'global:AVANZA:inbokning',                'AVANZA', 'Inbokning',                'SECURITY_TRANSFER',       1, 1, 0, 'Inbokning av värdepapper på konto', 1),
    (NULL, 'global:AVANZA:teckning_likvid',          'AVANZA', 'Teckning likvid',          'SUBSCRIPTION',            1, 1, 1, 'Likvid vid teckning av värdepapper', 1),
    (NULL, 'global:AVANZA:teckning_ratter',          'AVANZA', 'Teckning rätter',          'SUBSCRIPTION',            1, 1, 1, 'Teckning med teckningsrätter', 1),
    (NULL, 'global:AVANZA:teckning_inlagg',          'AVANZA', 'Teckning inlägg',          'SUBSCRIPTION',            1, 1, 1, 'Inläggning av tecknade aktier/BTA', 1),
    (NULL, 'global:AVANZA:tilldelning_nyemission',   'AVANZA', 'Tilldelning nyemission',   'RIGHTS_ISSUE',            1, 1, 1, 'Tilldelning i nyemission', 1),
    (NULL, 'global:AVANZA:byte_vardepapper',         'AVANZA', 'Byte värdepapper',         'NAME_OR_ISIN_CHANGE',     1, 0, 0, 'Byte av värdepapper / ISIN-omvandling', 1),
    (NULL, 'global:AVANZA:swish_insattning',         'AVANZA', 'Swish insättning',         'CASH_DEPOSIT',            0, 0, 1, 'Insättning via Swish till Avanza-konto', 1),
    (NULL, 'global:AVANZA:kontoavgift',              'AVANZA', 'Kontoavgift',              'OTHER_FEE_OR_ADJUSTMENT', 0, 0, 1, 'Konto- eller plattformsavgift', 1)
ON DUPLICATE KEY UPDATE
    `canonical_behavior_code` = VALUES(`canonical_behavior_code`),
    `affects_quantity`        = VALUES(`affects_quantity`),
    `affects_cost_basis`      = VALUES(`affects_cost_basis`),
    `affects_cash`            = VALUES(`affects_cash`),
    `description`             = VALUES(`description`),
    `is_active`               = VALUES(`is_active`);

-- -----------------------------------------------------------------------------
-- 2. Standardmallar för kolumnrubriker (Skandiabanken & Avanza)
-- -----------------------------------------------------------------------------

INSERT INTO `column_header_aliases`
    (`family_id`, `scope_key`, `source_profile`, `source_header`, `canonical_field`, `is_active`)
VALUES
    -- Skandiabanken Bankkonto (.xlsx / .csv)
    (NULL, 'global:SKANDIABANKEN_BANK:bokforingsdag',       'SKANDIABANKEN_BANK',        'Bokföringsdag',          'booking_date',        1),
    (NULL, 'global:SKANDIABANKEN_BANK:bokf_dag',            'SKANDIABANKEN_BANK',        'Bokf.dag',               'booking_date',        1),
    (NULL, 'global:SKANDIABANKEN_BANK:bokf_datum',          'SKANDIABANKEN_BANK',        'Bokf. datum',            'booking_date',        1),
    (NULL, 'global:SKANDIABANKEN_BANK:bokforingsdatum',     'SKANDIABANKEN_BANK',        'Bokföringsdatum',        'booking_date',        1),
    (NULL, 'global:SKANDIABANKEN_BANK:valutadag',           'SKANDIABANKEN_BANK',        'Valutadag',              'value_date',          1),
    (NULL, 'global:SKANDIABANKEN_BANK:beskrivning',         'SKANDIABANKEN_BANK',        'Beskrivning',            'description',         1),
    (NULL, 'global:SKANDIABANKEN_BANK:text',                'SKANDIABANKEN_BANK',        'Text',                   'description',         1),
    (NULL, 'global:SKANDIABANKEN_BANK:belopp',              'SKANDIABANKEN_BANK',        'Belopp',                 'amount_sek',          1),
    (NULL, 'global:SKANDIABANKEN_BANK:saldo',               'SKANDIABANKEN_BANK',        'Saldo',                  'running_balance_sek', 1),

    -- Skandiabanken Kreditkort (.xlsx / .csv)
    (NULL, 'global:SKANDIABANKEN_CARD:datum',               'SKANDIABANKEN_CREDIT_CARD', 'Datum',                  'booking_date',        1),
    (NULL, 'global:SKANDIABANKEN_CARD:kopdatum',            'SKANDIABANKEN_CREDIT_CARD', 'Köpdatum',               'booking_date',        1),
    (NULL, 'global:SKANDIABANKEN_CARD:bokforingsdatum',     'SKANDIABANKEN_CREDIT_CARD', 'Bokföringsdatum',        'booking_date',        1),
    (NULL, 'global:SKANDIABANKEN_CARD:inkopsstalle',        'SKANDIABANKEN_CREDIT_CARD', 'Inköpsställe',           'description',         1),
    (NULL, 'global:SKANDIABANKEN_CARD:beskrivning',         'SKANDIABANKEN_CREDIT_CARD', 'Beskrivning',            'description',         1),
    (NULL, 'global:SKANDIABANKEN_CARD:belopp',              'SKANDIABANKEN_CREDIT_CARD', 'Belopp',                 'amount_sek',          1),
    (NULL, 'global:SKANDIABANKEN_CARD:valuta',              'SKANDIABANKEN_CREDIT_CARD', 'Valuta',                 'currency',            1),

    -- Avanza Transaktioner (transaktioner.csv)
    (NULL, 'global:AVANZA_TX:datum',                        'AVANZA_TRANSACTIONS',       'Datum',                  'transaction_date',    1),
    (NULL, 'global:AVANZA_TX:konto',                        'AVANZA_TRANSACTIONS',       'Konto',                  'account_number',      1),
    (NULL, 'global:AVANZA_TX:typ_av_transaktion',           'AVANZA_TRANSACTIONS',       'Typ av transaktion',     'broker_type_raw',     1),
    (NULL, 'global:AVANZA_TX:vardepapper_beskrivning',      'AVANZA_TRANSACTIONS',       'Värdepapper/beskrivning','instrument_name',     1),
    (NULL, 'global:AVANZA_TX:antal',                        'AVANZA_TRANSACTIONS',       'Antal',                  'quantity',            1),
    (NULL, 'global:AVANZA_TX:kurs',                         'AVANZA_TRANSACTIONS',       'Kurs',                   'price_native',        1),
    (NULL, 'global:AVANZA_TX:belopp',                       'AVANZA_TRANSACTIONS',       'Belopp',                 'amount_sek',          1),
    (NULL, 'global:AVANZA_TX:courtage',                     'AVANZA_TRANSACTIONS',       'Courtage',               'fee_sek',             1),
    (NULL, 'global:AVANZA_TX:valuta',                       'AVANZA_TRANSACTIONS',       'Valuta',                 'currency',            1),
    (NULL, 'global:AVANZA_TX:isin',                         'AVANZA_TRANSACTIONS',       'ISIN',                   'isin',                1),
    (NULL, 'global:AVANZA_TX:resultat',                     'AVANZA_TRANSACTIONS',       'Resultat',               'realized_result_sek', 1),

    -- Avanza Positioner (positioner.csv)
    (NULL, 'global:AVANZA_POS:konto',                       'AVANZA_POSITIONS',          'Konto',                  'account_number',      1),
    (NULL, 'global:AVANZA_POS:kontonummer',                 'AVANZA_POSITIONS',          'Kontonummer',            'account',             1),
    (NULL, 'global:AVANZA_POS:namn',                        'AVANZA_POSITIONS',          'Namn',                   'instrument_name',     1),
    (NULL, 'global:AVANZA_POS:kortnamn',                    'AVANZA_POSITIONS',          'Kortnamn',               'ticker',              1),
    (NULL, 'global:AVANZA_POS:isin',                        'AVANZA_POSITIONS',          'ISIN',                   'isin',                1),
    (NULL, 'global:AVANZA_POS:antal',                       'AVANZA_POSITIONS',          'Antal',                  'quantity',            1),
    (NULL, 'global:AVANZA_POS:volym',                       'AVANZA_POSITIONS',          'Volym',                  'quantity',            1),
    (NULL, 'global:AVANZA_POS:gav',                         'AVANZA_POSITIONS',          'GAV',                    'avg_cost_sek',        1),
    (NULL, 'global:AVANZA_POS:gav_sek',                     'AVANZA_POSITIONS',          'GAV (SEK)',              'avg_cost_sek',        1),
    (NULL, 'global:AVANZA_POS:senaste_kurs',                'AVANZA_POSITIONS',          'Senaste kurs',           'market_price_native', 1),
    (NULL, 'global:AVANZA_POS:marknadsvarde',               'AVANZA_POSITIONS',          'Marknadsvärde',          'market_value_sek',    1),
    (NULL, 'global:AVANZA_POS:valuta',                      'AVANZA_POSITIONS',          'Valuta',                 'currency',            1),
    (NULL, 'global:AVANZA_POS:land',                        'AVANZA_POSITIONS',          'Land',                   'country',             1),
    (NULL, 'global:AVANZA_POS:marknad',                     'AVANZA_POSITIONS',          'Marknad',                'market_mic',          1),
    (NULL, 'global:AVANZA_POS:typ',                         'AVANZA_POSITIONS',          'Typ',                    'asset_type',          1)
ON DUPLICATE KEY UPDATE
    `canonical_field` = VALUES(`canonical_field`),
    `is_active`       = VALUES(`is_active`);

-- -----------------------------------------------------------------------------
-- 3. Standardreferensindex (OMXSPI) i global_assets
-- -----------------------------------------------------------------------------

INSERT INTO `global_assets`
    (`isin`, `ticker`, `yahoo_symbol`, `ft_symbol`, `name`, `asset_type`, `currency`, `exchange`, `is_active`)
VALUES
    ('SE0000744195', 'OMXSPI', '^OMXSPI', NULL, 'OMX Stockholm PI', 'BENCHMARK', 'SEK', 'NASDAQ_OMX', 1)
ON DUPLICATE KEY UPDATE
    `name`         = VALUES(`name`),
    `yahoo_symbol` = VALUES(`yahoo_symbol`),
    `is_active`    = VALUES(`is_active`);

-- -----------------------------------------------------------------------------
-- 4. Globala verifierade importprofiler (Fas 1.4.5: Skandiabanken & Avanza)
-- -----------------------------------------------------------------------------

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
SELECT NULL, 'Avanza', 'CSV', 'INVESTMENT_TRANSACTIONS',
       '585a65b2c5c17391c47b58cb1ba080695b6dcdefeec15c96a177a04968baa6ae',
       '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Datum","Konto","Typ av transaktion","Värdepapper/beskrivning","Antal","Kurs","Belopp","Transaktionsvaluta","Courtage","Valutakurs","Instrumentvaluta","ISIN","Resultat"],"column_map":{"transaction_date":"Datum","account":"Konto","broker_type_raw":"Typ av transaktion","instrument_name":"Värdepapper/beskrivning","quantity":"Antal","price_native":"Kurs","amount_sek":"Belopp","transaction_currency":"Transaktionsvaluta","fee_sek":"Courtage","fx_rate":"Valutakurs","instrument_currency":"Instrumentvaluta","isin":"ISIN","realized_result_sek":"Resultat"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}',
       1
WHERE NOT EXISTS (
    SELECT 1 FROM `import_profiles`
    WHERE `family_id` IS NULL AND `format_fingerprint` = '585a65b2c5c17391c47b58cb1ba080695b6dcdefeec15c96a177a04968baa6ae'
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

-- -----------------------------------------------------------------------------
-- 5. Globala sektorer & KPI-definitioner (Fas 2.1a — idempotent NULL-skyddad seed)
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

-- 5A. Universella rådata-KPI:er (sector_id IS NULL, family_id IS NULL)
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

-- 5B. Sektorspecifika KPI-definitioner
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

-- -----------------------------------------------------------------------------
-- 6. Globala primitiv-typmappningar (44 standardtermer, idempotent)
--    31 historiska Avanza-typer + 13 Nordnet/svenska/engelska standardtermer
-- -----------------------------------------------------------------------------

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
    (NULL, NULL, 'global:any:övrigt',                           'övrigt',                           'Övrigt',                           'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning (polymorf): värdepappershändelse eller kassaflöde beroende på radens belopp/antal'),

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
