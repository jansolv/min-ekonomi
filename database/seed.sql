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
    (NULL, 'global:AVANZA_POS:namn',                        'AVANZA_POSITIONS',          'Namn',                   'instrument_name',     1),
    (NULL, 'global:AVANZA_POS:isin',                        'AVANZA_POSITIONS',          'ISIN',                   'isin',                1),
    (NULL, 'global:AVANZA_POS:antal',                       'AVANZA_POSITIONS',          'Antal',                  'quantity',            1),
    (NULL, 'global:AVANZA_POS:volym',                       'AVANZA_POSITIONS',          'Volym',                  'quantity',            1),
    (NULL, 'global:AVANZA_POS:gav',                         'AVANZA_POSITIONS',          'GAV',                    'avg_cost_sek',        1),
    (NULL, 'global:AVANZA_POS:gav_sek',                     'AVANZA_POSITIONS',          'GAV (SEK)',              'avg_cost_sek',        1),
    (NULL, 'global:AVANZA_POS:senaste_kurs',                'AVANZA_POSITIONS',          'Senaste kurs',           'market_price_native', 1),
    (NULL, 'global:AVANZA_POS:marknadsvarde',               'AVANZA_POSITIONS',          'Marknadsvärde',          'market_value_sek',    1),
    (NULL, 'global:AVANZA_POS:valuta',                      'AVANZA_POSITIONS',          'Valuta',                 'currency',            1)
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
SELECT NULL, 'Avanza', 'CSV', 'INVESTMENT_POSITIONS',
       'be3c9a2adad2f66258aa6f155947521a665e26b95b6e75aeae6748ac12662e72',
       '{"adapter":"AVANZA","header_row_index":0,"expected_headers":["Konto","Namn","Volym","GAV","Marknadsvärde","Valuta","ISIN","Typ"],"column_map":{"account":"Konto","instrument_name":"Namn","quantity":"Volym","avg_cost_sek":"GAV","market_value_sek":"Marknadsvärde","currency":"Valuta","isin":"ISIN","asset_type":"Typ"},"parsing_rules":{"date_format":"YYYY-MM-DD","decimal_separator":",","invert_amount_sign":false},"account_source":{"mode":"COLUMN","column_name":"Konto"},"value_mappings":[]}',
       1
WHERE NOT EXISTS (
    SELECT 1 FROM `import_profiles`
    WHERE `family_id` IS NULL AND `format_fingerprint` = 'be3c9a2adad2f66258aa6f155947521a665e26b95b6e75aeae6748ac12662e72'
);
