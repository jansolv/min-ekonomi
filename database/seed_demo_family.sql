-- =============================================================================
-- Min Ekonomi — Komplett, 100 % idempotent Demofamilj (Familjen Demo, år 2026)
-- Kompatibel med MySQL 8.0+ och MariaDB 10.6+ (phpMyAdmin-redo)
--
-- INSTRUKTIONER FÖR PHPMYADMIN:
--   1. Säkerställ att database/schema.sql + database/seed.sql (och ev. migreringar)
--      redan är körda på databasen.
--   2. Ändra @demo_admin_email och @demo_member_email nedan till egna adresser
--      (t.ex. dittnamn+demo@doman.se) om du vill kunna logga in via Magic Link.
--   3. Importera eller klistra in hela filen under fliken SQL i phpMyAdmin.
--   4. För att ta bort demofamiljen helt: kör database/cleanup_demo_family.sql.
--
-- SÄKERHETSGARANTIER:
--   * Rör ALDRIG andra familjer, riktiga användare eller global produktionsdata.
--   * Globala tabeller (global_assets, daily_prices, fx_rates) använder enbart
--     INSERT IGNORE + uppslag på befintliga ISIN/valutapar.
--   * chat_sessions & chat_messages lämnas medvetet tomma (0 krypteringsrisk).
--   * accounts.account_number_enc & account_number_bidx sätts till NULL.
--   * Använder INGA TRUNCATE-kommandon.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- KONFIGURERBARA DEMO-VARIABLER (Ändra vid behov före körning i phpMyAdmin)
-- -----------------------------------------------------------------------------
SET @demo_family_name  = 'Familjen Demo';
SET @demo_family_slug  = 'familjen-demo';
SET @demo_admin_email  = 'demo.admin@example.com';   -- Byt till t.ex. din+demo@doman.se
SET @demo_member_email = 'demo.member@example.com';  -- Byt till t.ex. din+demo2@doman.se

-- -----------------------------------------------------------------------------
-- 0. Idempotent förrensning av ev. tidigare Familjen Demo
--    (rör ALDRIG andra familjer eller globala tabeller)
-- -----------------------------------------------------------------------------
SET @old_demo_family_id = (
    SELECT `id` FROM `families`
    WHERE `slug` = @demo_family_slug OR `name` = @demo_family_name
    ORDER BY `id` ASC LIMIT 1
);

DELETE FROM `chat_messages` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `chat_sessions` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `ai_usage_logs` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `asset_analyses` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `weekly_newsletters` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `asset_news_links` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `asset_news` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `news_search_sources` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `family_newsletter_settings` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `report_files` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `reports` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `investment_performance_snapshots` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `position_snapshots` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `investment_transactions` WHERE `family_id` = @old_demo_family_id;
UPDATE `family_assets` SET `parent_asset_id` = NULL, `underlying_asset_id` = NULL WHERE `family_id` = @old_demo_family_id;
DELETE FROM `family_assets` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `kpi_definitions` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `sectors` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `transaction_type_mappings` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `column_header_aliases` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `transfer_links` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `ai_categorization_suggestions` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `transaction_splits` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `bank_transactions` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `categorization_rules` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `budget_lines` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `budget_versions` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `categories` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `category_groups` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `import_staging_rows` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `import_staging_sessions` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `account_balance_snapshots` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `reconciliation_checkpoints` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `account_import_aliases` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `account_access_grants` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `ignored_external_accounts` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `import_batches` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `import_profiles` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `accounts` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `invitations` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `audit_logs` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `user_sessions` WHERE `active_family_id` = @old_demo_family_id;
DELETE FROM `family_memberships` WHERE `family_id` = @old_demo_family_id;
DELETE FROM `families` WHERE `id` = @old_demo_family_id;

-- -----------------------------------------------------------------------------
-- A. Familj & Medlemmar (Multi-tenant & 3-nivåers RBAC)
-- -----------------------------------------------------------------------------
INSERT INTO `families` (`name`, `slug`, `currency`, `is_active`, `created_by_user_id`)
VALUES (@demo_family_name, @demo_family_slug, 'SEK', 1, NULL);
SET @demo_family_id = LAST_INSERT_ID();

INSERT INTO `users` (`email`, `display_name`, `is_system_admin`, `is_active`, `session_idle_timeout_minutes`)
VALUES (@demo_admin_email, 'Anna Demo', 0, 1, 120)
ON DUPLICATE KEY UPDATE `display_name` = VALUES(`display_name`), `is_active` = 1;
SET @anna_id = (SELECT `id` FROM `users` WHERE `email` = @demo_admin_email LIMIT 1);

INSERT INTO `users` (`email`, `display_name`, `is_system_admin`, `is_active`, `session_idle_timeout_minutes`)
VALUES (@demo_member_email, 'Erik Demo', 0, 1, 120)
ON DUPLICATE KEY UPDATE `display_name` = VALUES(`display_name`), `is_active` = 1;
SET @erik_id = (SELECT `id` FROM `users` WHERE `email` = @demo_member_email LIMIT 1);

INSERT INTO `family_memberships` (`family_id`, `user_id`, `role`, `is_active`, `joined_at`)
VALUES
    (@demo_family_id, @anna_id, 'FAMILY_ADMIN',  1, '2026-01-01 09:00:00'),
    (@demo_family_id, @erik_id, 'FAMILY_MEMBER', 1, '2026-01-01 09:05:00');

-- -----------------------------------------------------------------------------
-- B. Alla 7 kontoklasser (12 konton), 12-mån snapshots, avstämningar & fullmakt
-- -----------------------------------------------------------------------------
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'LIQUID_BANK', NULL, 'Nordea', 'Lönekonto Gemensamt', NULL, NULL, '****-1042', 'SEK', 42000.00, '2026-01-01', NULL, NULL, 1, 1);
SET @acc_lone = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'LIQUID_BANK', NULL, 'SBAB', 'Buffertkonto', NULL, NULL, '****-2208', 'SEK', 135000.00, '2026-01-01', NULL, 2.850, 1, 1);
SET @acc_buffert = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'CREDIT_CARD', NULL, 'SEB Kort', 'Mastercard Vardag', NULL, NULL, '****-8831', 'SEK', -11500.00, '2026-01-01', 50000.00, NULL, 1, 1);
SET @acc_mc = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'INVESTMENT', NULL, 'Avanza', 'Familjens ISK', NULL, NULL, '****-5510', 'SEK', 0.00, '2026-01-01', NULL, NULL, 1, 1);
SET @acc_isk = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'INVESTMENT', NULL, 'Avanza', 'Barnsparande KF', NULL, NULL, '****-5519', 'SEK', 0.00, '2026-01-01', NULL, NULL, 1, 1);
SET @acc_barn_kf = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'RECEIVABLE', NULL, 'Arbetsgivare', 'Utlägg Tjänsteresa', NULL, NULL, '****-0001', 'SEK', 4800.00, '2026-01-01', NULL, NULL, 1, 1);
SET @acc_utlagg = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'LIABILITY', NULL, 'SBAB', 'Bolån Villa', NULL, NULL, '****-9012', 'SEK', -2910000.00, '2026-01-01', NULL, 3.450, 1, 1);
SET @acc_bolan = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'MANUAL_ASSET', NULL, 'Fastighet', 'Villa Solbacken', NULL, NULL, '****-0000', 'SEK', 4500000.00, '2026-01-01', NULL, NULL, 1, 1);
SET @acc_villa = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'PENSION', @anna_id, 'Avanza', 'Tjänstepension Avanza', NULL, NULL, '****-7701', 'SEK', 0.00, '2026-01-01', NULL, NULL, 1, 1);
SET @acc_p_anna_avz = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'PENSION', @anna_id, 'Alecta', 'ITP1 Traditionell', NULL, NULL, '****-7702', 'SEK', 585000.00, '2026-01-01', NULL, NULL, 1, 1);
SET @acc_p_anna_itp = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'PENSION', @erik_id, 'AMF', 'Eriks Tjänstepension', NULL, NULL, '****-7703', 'SEK', 468000.00, '2026-01-01', NULL, NULL, 1, 1);
SET @acc_p_erik_amf = LAST_INSERT_ID();
INSERT INTO `accounts` (`family_id`, `account_category`, `owner_user_id`, `institution`, `display_name`, `account_number_enc`, `account_number_bidx`, `account_number_masked`, `currency`, `opening_balance_sek`, `opening_balance_date`, `credit_limit_sek`, `interest_rate_pct`, `include_in_net_worth`, `is_active`)
VALUES (@demo_family_id, 'PENSION', @erik_id, 'Avanza', 'Eriks Privata IPS', NULL, NULL, '****-7704', 'SEK', 165000.00, '2026-01-01', NULL, NULL, 1, 1);
SET @acc_p_erik_ips = LAST_INSERT_ID();

-- Aktiv READ_ONLY-fullmakt: Erik ger Anna läsåtkomst till Eriks Tjänstepension (AMF),
-- men INTE till Eriks Privata IPS (visar integritetsskyddet i /pension och Dashboard).
INSERT INTO `account_access_grants` (`family_id`, `account_id`, `granted_to_user_id`, `granted_by_user_id`, `access_level`)
VALUES (@demo_family_id, @acc_p_erik_amf, @anna_id, @erik_id, 'READ_ONLY');

-- 12 månatliga saldosnapshots (2026-01 till 2026-12) för realistiska kurvor
INSERT INTO `account_balance_snapshots` (`family_id`, `account_id`, `snapshot_date`, `balance_sek`, `source`, `import_batch_id`, `note`) VALUES
    (@demo_family_id, @acc_lone, '2026-01-31', 42500.00, 'MANUAL', NULL, 'Månadssaldo 2026-01'),
    (@demo_family_id, @acc_buffert, '2026-01-31', 138000.00, 'MANUAL', NULL, 'Månadssaldo 2026-01'),
    (@demo_family_id, @acc_mc, '2026-01-31', -11800.00, 'MANUAL', NULL, 'Månadssaldo 2026-01'),
    (@demo_family_id, @acc_utlagg, '2026-01-31', 4200.00, 'MANUAL', NULL, 'Månadssaldo 2026-01'),
    (@demo_family_id, @acc_bolan, '2026-01-31', -2905000.00, 'MANUAL', NULL, 'Månadssaldo 2026-01'),
    (@demo_family_id, @acc_villa, '2026-01-31', 4500000.00, 'MANUAL', NULL, 'Månadssaldo 2026-01'),
    (@demo_family_id, @acc_p_anna_itp, '2026-01-31', 590000.00, 'MANUAL', NULL, 'Månadssaldo 2026-01'),
    (@demo_family_id, @acc_p_erik_amf, '2026-01-31', 472000.00, 'MANUAL', NULL, 'Månadssaldo 2026-01'),
    (@demo_family_id, @acc_p_erik_ips, '2026-01-31', 167000.00, 'MANUAL', NULL, 'Månadssaldo 2026-01'),
    (@demo_family_id, @acc_lone, '2026-02-28', 44200.00, 'MANUAL', NULL, 'Månadssaldo 2026-02'),
    (@demo_family_id, @acc_buffert, '2026-02-28', 141000.00, 'MANUAL', NULL, 'Månadssaldo 2026-02'),
    (@demo_family_id, @acc_mc, '2026-02-28', -12400.00, 'MANUAL', NULL, 'Månadssaldo 2026-02'),
    (@demo_family_id, @acc_utlagg, '2026-02-28', 3100.00, 'MANUAL', NULL, 'Månadssaldo 2026-02'),
    (@demo_family_id, @acc_bolan, '2026-02-28', -2900000.00, 'MANUAL', NULL, 'Månadssaldo 2026-02'),
    (@demo_family_id, @acc_villa, '2026-02-28', 4515000.00, 'MANUAL', NULL, 'Månadssaldo 2026-02'),
    (@demo_family_id, @acc_p_anna_itp, '2026-02-28', 595000.00, 'MANUAL', NULL, 'Månadssaldo 2026-02'),
    (@demo_family_id, @acc_p_erik_amf, '2026-02-28', 476000.00, 'MANUAL', NULL, 'Månadssaldo 2026-02'),
    (@demo_family_id, @acc_p_erik_ips, '2026-02-28', 169000.00, 'MANUAL', NULL, 'Månadssaldo 2026-02'),
    (@demo_family_id, @acc_lone, '2026-03-31', 43800.00, 'MANUAL', NULL, 'Månadssaldo 2026-03'),
    (@demo_family_id, @acc_buffert, '2026-03-31', 144000.00, 'MANUAL', NULL, 'Månadssaldo 2026-03'),
    (@demo_family_id, @acc_mc, '2026-03-31', -10900.00, 'MANUAL', NULL, 'Månadssaldo 2026-03'),
    (@demo_family_id, @acc_utlagg, '2026-03-31', 5600.00, 'MANUAL', NULL, 'Månadssaldo 2026-03'),
    (@demo_family_id, @acc_bolan, '2026-03-31', -2895000.00, 'MANUAL', NULL, 'Månadssaldo 2026-03'),
    (@demo_family_id, @acc_villa, '2026-03-31', 4530000.00, 'MANUAL', NULL, 'Månadssaldo 2026-03'),
    (@demo_family_id, @acc_p_anna_itp, '2026-03-31', 600000.00, 'MANUAL', NULL, 'Månadssaldo 2026-03'),
    (@demo_family_id, @acc_p_erik_amf, '2026-03-31', 480000.00, 'MANUAL', NULL, 'Månadssaldo 2026-03'),
    (@demo_family_id, @acc_p_erik_ips, '2026-03-31', 171000.00, 'MANUAL', NULL, 'Månadssaldo 2026-03'),
    (@demo_family_id, @acc_lone, '2026-04-30', 45100.00, 'MANUAL', NULL, 'Månadssaldo 2026-04'),
    (@demo_family_id, @acc_buffert, '2026-04-30', 147000.00, 'MANUAL', NULL, 'Månadssaldo 2026-04'),
    (@demo_family_id, @acc_mc, '2026-04-30', -13200.00, 'MANUAL', NULL, 'Månadssaldo 2026-04'),
    (@demo_family_id, @acc_utlagg, '2026-04-30', 2900.00, 'MANUAL', NULL, 'Månadssaldo 2026-04'),
    (@demo_family_id, @acc_bolan, '2026-04-30', -2890000.00, 'MANUAL', NULL, 'Månadssaldo 2026-04'),
    (@demo_family_id, @acc_villa, '2026-04-30', 4545000.00, 'MANUAL', NULL, 'Månadssaldo 2026-04'),
    (@demo_family_id, @acc_p_anna_itp, '2026-04-30', 604000.00, 'MANUAL', NULL, 'Månadssaldo 2026-04'),
    (@demo_family_id, @acc_p_erik_amf, '2026-04-30', 483000.00, 'MANUAL', NULL, 'Månadssaldo 2026-04'),
    (@demo_family_id, @acc_p_erik_ips, '2026-04-30', 173000.00, 'MANUAL', NULL, 'Månadssaldo 2026-04'),
    (@demo_family_id, @acc_lone, '2026-05-31', 44600.00, 'MANUAL', NULL, 'Månadssaldo 2026-05'),
    (@demo_family_id, @acc_buffert, '2026-05-31', 150000.00, 'MANUAL', NULL, 'Månadssaldo 2026-05'),
    (@demo_family_id, @acc_mc, '2026-05-31', -12100.00, 'MANUAL', NULL, 'Månadssaldo 2026-05'),
    (@demo_family_id, @acc_utlagg, '2026-05-31', 4500.00, 'MANUAL', NULL, 'Månadssaldo 2026-05'),
    (@demo_family_id, @acc_bolan, '2026-05-31', -2885000.00, 'MANUAL', NULL, 'Månadssaldo 2026-05'),
    (@demo_family_id, @acc_villa, '2026-05-31', 4560000.00, 'MANUAL', NULL, 'Månadssaldo 2026-05'),
    (@demo_family_id, @acc_p_anna_itp, '2026-05-31', 609000.00, 'MANUAL', NULL, 'Månadssaldo 2026-05'),
    (@demo_family_id, @acc_p_erik_amf, '2026-05-31', 487000.00, 'MANUAL', NULL, 'Månadssaldo 2026-05'),
    (@demo_family_id, @acc_p_erik_ips, '2026-05-31', 175000.00, 'MANUAL', NULL, 'Månadssaldo 2026-05'),
    (@demo_family_id, @acc_lone, '2026-06-30', 46200.00, 'MANUAL', NULL, 'Månadssaldo 2026-06'),
    (@demo_family_id, @acc_buffert, '2026-06-30', 152500.00, 'MANUAL', NULL, 'Månadssaldo 2026-06'),
    (@demo_family_id, @acc_mc, '2026-06-30', -15400.00, 'MANUAL', NULL, 'Månadssaldo 2026-06'),
    (@demo_family_id, @acc_utlagg, '2026-06-30', 6100.00, 'MANUAL', NULL, 'Månadssaldo 2026-06'),
    (@demo_family_id, @acc_bolan, '2026-06-30', -2880000.00, 'MANUAL', NULL, 'Månadssaldo 2026-06'),
    (@demo_family_id, @acc_villa, '2026-06-30', 4575000.00, 'MANUAL', NULL, 'Månadssaldo 2026-06'),
    (@demo_family_id, @acc_p_anna_itp, '2026-06-30', 614000.00, 'MANUAL', NULL, 'Månadssaldo 2026-06'),
    (@demo_family_id, @acc_p_erik_amf, '2026-06-30', 490000.00, 'MANUAL', NULL, 'Månadssaldo 2026-06'),
    (@demo_family_id, @acc_p_erik_ips, '2026-06-30', 177000.00, 'MANUAL', NULL, 'Månadssaldo 2026-06'),
    (@demo_family_id, @acc_lone, '2026-07-31', 47100.00, 'MANUAL', NULL, 'Månadssaldo 2026-07'),
    (@demo_family_id, @acc_buffert, '2026-07-31', 155000.00, 'MANUAL', NULL, 'Månadssaldo 2026-07'),
    (@demo_family_id, @acc_mc, '2026-07-31', -16800.00, 'MANUAL', NULL, 'Månadssaldo 2026-07'),
    (@demo_family_id, @acc_utlagg, '2026-07-31', 1200.00, 'MANUAL', NULL, 'Månadssaldo 2026-07'),
    (@demo_family_id, @acc_bolan, '2026-07-31', -2875000.00, 'MANUAL', NULL, 'Månadssaldo 2026-07'),
    (@demo_family_id, @acc_villa, '2026-07-31', 4590000.00, 'MANUAL', NULL, 'Månadssaldo 2026-07'),
    (@demo_family_id, @acc_p_anna_itp, '2026-07-31', 619000.00, 'MANUAL', NULL, 'Månadssaldo 2026-07'),
    (@demo_family_id, @acc_p_erik_amf, '2026-07-31', 494000.00, 'MANUAL', NULL, 'Månadssaldo 2026-07'),
    (@demo_family_id, @acc_p_erik_ips, '2026-07-31', 178500.00, 'MANUAL', NULL, 'Månadssaldo 2026-07'),
    (@demo_family_id, @acc_lone, '2026-08-31', 45800.00, 'MANUAL', NULL, 'Månadssaldo 2026-08'),
    (@demo_family_id, @acc_buffert, '2026-08-31', 157000.00, 'MANUAL', NULL, 'Månadssaldo 2026-08'),
    (@demo_family_id, @acc_mc, '2026-08-31', -14900.00, 'MANUAL', NULL, 'Månadssaldo 2026-08'),
    (@demo_family_id, @acc_utlagg, '2026-08-31', 3400.00, 'MANUAL', NULL, 'Månadssaldo 2026-08'),
    (@demo_family_id, @acc_bolan, '2026-08-31', -2870000.00, 'MANUAL', NULL, 'Månadssaldo 2026-08'),
    (@demo_family_id, @acc_villa, '2026-08-31', 4600000.00, 'MANUAL', NULL, 'Månadssaldo 2026-08'),
    (@demo_family_id, @acc_p_anna_itp, '2026-08-31', 623000.00, 'MANUAL', NULL, 'Månadssaldo 2026-08'),
    (@demo_family_id, @acc_p_erik_amf, '2026-08-31', 497000.00, 'MANUAL', NULL, 'Månadssaldo 2026-08'),
    (@demo_family_id, @acc_p_erik_ips, '2026-08-31', 180000.00, 'MANUAL', NULL, 'Månadssaldo 2026-08'),
    (@demo_family_id, @acc_lone, '2026-09-30', 46900.00, 'MANUAL', NULL, 'Månadssaldo 2026-09'),
    (@demo_family_id, @acc_buffert, '2026-09-30', 159000.00, 'MANUAL', NULL, 'Månadssaldo 2026-09'),
    (@demo_family_id, @acc_mc, '2026-09-30', -12800.00, 'MANUAL', NULL, 'Månadssaldo 2026-09'),
    (@demo_family_id, @acc_utlagg, '2026-09-30', 5200.00, 'MANUAL', NULL, 'Månadssaldo 2026-09'),
    (@demo_family_id, @acc_bolan, '2026-09-30', -2865000.00, 'MANUAL', NULL, 'Månadssaldo 2026-09'),
    (@demo_family_id, @acc_villa, '2026-09-30', 4615000.00, 'MANUAL', NULL, 'Månadssaldo 2026-09'),
    (@demo_family_id, @acc_p_anna_itp, '2026-09-30', 628000.00, 'MANUAL', NULL, 'Månadssaldo 2026-09'),
    (@demo_family_id, @acc_p_erik_amf, '2026-09-30', 501000.00, 'MANUAL', NULL, 'Månadssaldo 2026-09'),
    (@demo_family_id, @acc_p_erik_ips, '2026-09-30', 181500.00, 'MANUAL', NULL, 'Månadssaldo 2026-09'),
    (@demo_family_id, @acc_lone, '2026-10-31', 47400.00, 'MANUAL', NULL, 'Månadssaldo 2026-10'),
    (@demo_family_id, @acc_buffert, '2026-10-31', 161000.00, 'MANUAL', NULL, 'Månadssaldo 2026-10'),
    (@demo_family_id, @acc_mc, '2026-10-31', -13500.00, 'MANUAL', NULL, 'Månadssaldo 2026-10'),
    (@demo_family_id, @acc_utlagg, '2026-10-31', 4900.00, 'MANUAL', NULL, 'Månadssaldo 2026-10'),
    (@demo_family_id, @acc_bolan, '2026-10-31', -2860000.00, 'MANUAL', NULL, 'Månadssaldo 2026-10'),
    (@demo_family_id, @acc_villa, '2026-10-31', 4625000.00, 'MANUAL', NULL, 'Månadssaldo 2026-10'),
    (@demo_family_id, @acc_p_anna_itp, '2026-10-31', 632000.00, 'MANUAL', NULL, 'Månadssaldo 2026-10'),
    (@demo_family_id, @acc_p_erik_amf, '2026-10-31', 504000.00, 'MANUAL', NULL, 'Månadssaldo 2026-10'),
    (@demo_family_id, @acc_p_erik_ips, '2026-10-31', 182500.00, 'MANUAL', NULL, 'Månadssaldo 2026-10'),
    (@demo_family_id, @acc_lone, '2026-11-30', 47800.00, 'MANUAL', NULL, 'Månadssaldo 2026-11'),
    (@demo_family_id, @acc_buffert, '2026-11-30', 163000.00, 'MANUAL', NULL, 'Månadssaldo 2026-11'),
    (@demo_family_id, @acc_mc, '2026-11-30', -13900.00, 'MANUAL', NULL, 'Månadssaldo 2026-11'),
    (@demo_family_id, @acc_utlagg, '2026-11-30', 5800.00, 'MANUAL', NULL, 'Månadssaldo 2026-11'),
    (@demo_family_id, @acc_bolan, '2026-11-30', -2855000.00, 'MANUAL', NULL, 'Månadssaldo 2026-11'),
    (@demo_family_id, @acc_villa, '2026-11-30', 4638000.00, 'MANUAL', NULL, 'Månadssaldo 2026-11'),
    (@demo_family_id, @acc_p_anna_itp, '2026-11-30', 636000.00, 'MANUAL', NULL, 'Månadssaldo 2026-11'),
    (@demo_family_id, @acc_p_erik_amf, '2026-11-30', 507000.00, 'MANUAL', NULL, 'Månadssaldo 2026-11'),
    (@demo_family_id, @acc_p_erik_ips, '2026-11-30', 184000.00, 'MANUAL', NULL, 'Månadssaldo 2026-11'),
    (@demo_family_id, @acc_lone, '2026-12-26', 48500.00, 'MANUAL', NULL, 'Månadssaldo 2026-12'),
    (@demo_family_id, @acc_buffert, '2026-12-26', 165000.00, 'MANUAL', NULL, 'Månadssaldo 2026-12'),
    (@demo_family_id, @acc_mc, '2026-12-26', -14200.00, 'MANUAL', NULL, 'Månadssaldo 2026-12'),
    (@demo_family_id, @acc_utlagg, '2026-12-26', 6400.00, 'MANUAL', NULL, 'Månadssaldo 2026-12'),
    (@demo_family_id, @acc_bolan, '2026-12-26', -2850000.00, 'MANUAL', NULL, 'Månadssaldo 2026-12'),
    (@demo_family_id, @acc_villa, '2026-12-26', 4650000.00, 'MANUAL', NULL, 'Månadssaldo 2026-12'),
    (@demo_family_id, @acc_p_anna_itp, '2026-12-26', 640000.00, 'MANUAL', NULL, 'Månadssaldo 2026-12'),
    (@demo_family_id, @acc_p_erik_amf, '2026-12-26', 510000.00, 'MANUAL', NULL, 'Månadssaldo 2026-12'),
    (@demo_family_id, @acc_p_erik_ips, '2026-12-26', 185000.00, 'MANUAL', NULL, 'Månadssaldo 2026-12');

-- Färska avstämningspunkter (gröna/gula prickar i Balans- & Kontostatus)
INSERT INTO `reconciliation_checkpoints` (`family_id`, `account_id`, `checkpoint_date`, `expected_balance_sek`, `actual_balance_sek`, `difference_sek`, `status`, `note`, `created_by_user_id`) VALUES
    (@demo_family_id, @acc_lone,       '2026-12-20',   48500.00,   48500.00, 0.00, 'MATCHED', 'Avstämt mot Nordea', @anna_id),
    (@demo_family_id, @acc_buffert,    '2026-12-20',  165000.00,  165000.00, 0.00, 'MATCHED', 'Avstämt mot SBAB', @anna_id),
    (@demo_family_id, @acc_mc,         '2026-12-20',  -14200.00,  -14200.00, 0.00, 'MATCHED', 'Avstämt mot SEB Kort', @anna_id),
    (@demo_family_id, @acc_bolan,      '2026-12-20',-2850000.00,-2850000.00, 0.00, 'MATCHED', 'Avstämt mot SBAB låneavi', @anna_id),
    (@demo_family_id, @acc_p_anna_itp, '2026-12-20',  640000.00,  640000.00, 0.00, 'MATCHED', 'Alecta årsbesked', @anna_id),
    (@demo_family_id, @acc_p_erik_amf, '2026-12-20',  510000.00,  510000.00, 0.00, 'MATCHED', 'AMF värdebesked', @erik_id);

-- -----------------------------------------------------------------------------
-- C. Kategoriträd (9 huvudkategorier, 25 underkategorier), regler & budget v1/v2
-- -----------------------------------------------------------------------------
INSERT INTO `category_groups` (`family_id`, `name`, `flow_type`, `color_hex`, `sort_order`, `is_active`) VALUES (@demo_family_id, 'Inkomster', 'INCOME', '#059669', 10, 1);
SET @cg_inkomst = LAST_INSERT_ID();
INSERT INTO `category_groups` (`family_id`, `name`, `flow_type`, `color_hex`, `sort_order`, `is_active`) VALUES (@demo_family_id, 'Boende & El', 'EXPENSE', '#0F766E', 20, 1);
SET @cg_boende = LAST_INSERT_ID();
INSERT INTO `category_groups` (`family_id`, `name`, `flow_type`, `color_hex`, `sort_order`, `is_active`) VALUES (@demo_family_id, 'Mat & Dagligvaror', 'EXPENSE', '#2563EB', 30, 1);
SET @cg_mat = LAST_INSERT_ID();
INSERT INTO `category_groups` (`family_id`, `name`, `flow_type`, `color_hex`, `sort_order`, `is_active`) VALUES (@demo_family_id, 'Bil & Transport', 'EXPENSE', '#D97706', 40, 1);
SET @cg_transport = LAST_INSERT_ID();
INSERT INTO `category_groups` (`family_id`, `name`, `flow_type`, `color_hex`, `sort_order`, `is_active`) VALUES (@demo_family_id, 'Nöje & Restaurang', 'EXPENSE', '#7C3AED', 50, 1);
SET @cg_noje = LAST_INSERT_ID();
INSERT INTO `category_groups` (`family_id`, `name`, `flow_type`, `color_hex`, `sort_order`, `is_active`) VALUES (@demo_family_id, 'Hem, Kläder & Hälsa', 'EXPENSE', '#E11D48', 60, 1);
SET @cg_hem = LAST_INSERT_ID();
INSERT INTO `category_groups` (`family_id`, `name`, `flow_type`, `color_hex`, `sort_order`, `is_active`) VALUES (@demo_family_id, 'Månadssparande', 'SAVING', '#0F766E', 70, 1);
SET @cg_sparande = LAST_INSERT_ID();
INSERT INTO `category_groups` (`family_id`, `name`, `flow_type`, `color_hex`, `sort_order`, `is_active`) VALUES (@demo_family_id, 'Amortering', 'DEBT_AMORTIZATION', '#475569', 80, 1);
SET @cg_amort = LAST_INSERT_ID();
INSERT INTO `category_groups` (`family_id`, `name`, `flow_type`, `color_hex`, `sort_order`, `is_active`) VALUES (@demo_family_id, 'Utlägg & Ersättningar', 'REIMBURSABLE', '#64748B', 90, 1);
SET @cg_utlagg = LAST_INSERT_ID();
INSERT INTO `category_groups` (`family_id`, `name`, `flow_type`, `color_hex`, `sort_order`, `is_active`) VALUES (@demo_family_id, 'Interna överföringar', 'INTERNAL_TRANSFER', '#94A3B8', 100, 1);
SET @cg_intern = LAST_INSERT_ID();

INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_inkomst, 'Lön netto', 10, 1);
SET @cat_lon = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_inkomst, 'Barnbidrag', 20, 1);
SET @cat_barnbidrag = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_inkomst, 'Bonus & Övrig inkomst', 30, 1);
SET @cat_bonus = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_boende, 'Bolåneränta', 10, 1);
SET @cat_ranta_bolan = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_boende, 'El & Nätavgift', 20, 1);
SET @cat_el = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_boende, 'Bredband & Mobil', 30, 1);
SET @cat_bredband = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_boende, 'Villa- & Hemförsäkring', 40, 1);
SET @cat_forsakring = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_boende, 'Vatten, Sopor & Drift', 50, 1);
SET @cat_drift = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_mat, 'Matbutik', 10, 1);
SET @cat_matbutik = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_mat, 'Lunch & Café', 20, 1);
SET @cat_kaffe = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_transport, 'Bränsle & Laddning', 10, 1);
SET @cat_bransle = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_transport, 'Kollektivtrafik', 20, 1);
SET @cat_kollektiv = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_transport, 'Bilförsäkring & Service', 30, 1);
SET @cat_bilforsakring = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_noje, 'Restaurang & Bar', 10, 1);
SET @cat_restaurang = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_noje, 'Streaming & Media', 20, 1);
SET @cat_streaming = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_noje, 'Semester & Resor', 30, 1);
SET @cat_resa = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_noje, 'Fritid & Trädgård', 40, 1);
SET @cat_tradgard = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_hem, 'Hem & Hushåll', 10, 1);
SET @cat_hem_hushall = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_hem, 'Kläder & Skor', 20, 1);
SET @cat_klader = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_hem, 'Apotek & Hälsa', 30, 1);
SET @cat_apotek = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_sparande, 'Sparande Familjens ISK', 10, 1);
SET @cat_spar_isk = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_sparande, 'Barnsparande KF', 20, 1);
SET @cat_spar_barn = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_sparande, 'Buffertsparande', 30, 1);
SET @cat_spar_buffert = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_amort, 'Amortering Bolån', 10, 1);
SET @cat_amort_villa = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_utlagg, 'Tjänsteutlägg', 10, 1);
SET @cat_tjansteresa = LAST_INSERT_ID();
INSERT INTO `categories` (`family_id`, `category_group_id`, `name`, `sort_order`, `is_active`) VALUES (@demo_family_id, @cg_intern, 'Intern överföring', 10, 1);
SET @cat_intern_ovf = LAST_INSERT_ID();

-- 17 kategoriseringsregler inkl. 2 tvetydiga (always_review = 1: Ellevio, Fortum)
INSERT INTO `categorization_rules` (`family_id`, `priority`, `match_type`, `pattern`, `account_id`, `min_amount`, `max_amount`, `month_mask`, `target_category_id`, `always_review`, `is_active`, `hit_count`) VALUES
    (@demo_family_id, 10, 'CONTAINS', 'LÖN', @acc_lone, NULL, NULL, NULL, @cat_lon, 0, 1, 24),
    (@demo_family_id, 15, 'CONTAINS', 'BARNBIDRAG', @acc_lone, NULL, NULL, NULL, @cat_barnbidrag, 0, 1, 12),
    (@demo_family_id, 20, 'CONTAINS', 'ICA', NULL, NULL, NULL, NULL, @cat_matbutik, 0, 1, 38),
    (@demo_family_id, 25, 'CONTAINS', 'WILLYS', NULL, NULL, NULL, NULL, @cat_matbutik, 0, 1, 22),
    (@demo_family_id, 30, 'CONTAINS', 'COOP', NULL, NULL, NULL, NULL, @cat_matbutik, 0, 1, 14),
    (@demo_family_id, 35, 'CONTAINS', 'SPOTIFY', NULL, NULL, NULL, NULL, @cat_streaming, 0, 1, 12),
    (@demo_family_id, 36, 'CONTAINS', 'NETFLIX', NULL, NULL, NULL, NULL, @cat_streaming, 0, 1, 12),
    (@demo_family_id, 40, 'CONTAINS', 'SBAB RÄNTA', @acc_lone, NULL, NULL, NULL, @cat_ranta_bolan, 0, 1, 12),
    (@demo_family_id, 41, 'CONTAINS', 'SBAB AMORT', @acc_lone, NULL, NULL, NULL, @cat_amort_villa, 0, 1, 12),
    (@demo_family_id, 45, 'CONTAINS', 'SL ', NULL, NULL, NULL, NULL, @cat_kollektiv, 0, 1, 12),
    (@demo_family_id, 50, 'CONTAINS', 'APOTEK', NULL, NULL, NULL, NULL, @cat_apotek, 0, 1, 9),
    (@demo_family_id, 55, 'CONTAINS', 'CIRCLE K', NULL, NULL, NULL, NULL, @cat_bransle, 0, 1, 11),
    (@demo_family_id, 60, 'CONTAINS', 'TELIA', NULL, NULL, NULL, NULL, @cat_bredband, 0, 1, 12),
    (@demo_family_id, 65, 'CONTAINS', 'IF SKADEFÖRS', NULL, NULL, NULL, NULL, @cat_forsakring, 0, 1, 12),
    (@demo_family_id, 70, 'CONTAINS', 'SYSTEMBOLAGET', NULL, NULL, NULL, NULL, @cat_restaurang, 0, 1, 6),
    (@demo_family_id, 80, 'CONTAINS', 'ELLEVIO', NULL, -5000.00, -200.00, NULL, @cat_el, 1, 1, 7),
    (@demo_family_id, 81, 'CONTAINS', 'FORTUM', NULL, -5000.00, -200.00, NULL, @cat_el, 1, 1, 5);

-- Två budgetversioner för 2026: v1 (Ursprunglig) och v2 (Halvårsrevidering fr.o.m. juli)
INSERT INTO `budget_versions` (`family_id`, `budget_year`, `version_no`, `effective_from_month`, `label`, `note`, `created_by_user_id`)
VALUES (@demo_family_id, 2026, 1, 1, 'Ursprunglig budget 2026', 'Grundbudget fastställd i december 2025', @anna_id);
SET @bv_v1 = LAST_INSERT_ID();
INSERT INTO `budget_versions` (`family_id`, `budget_year`, `version_no`, `effective_from_month`, `label`, `note`, `created_by_user_id`)
VALUES (@demo_family_id, 2026, 2, 7, 'Halvårsrevidering Jul 2026', 'Justerat för elpris, matkostnad och höjt ISK-sparande', @anna_id);
SET @bv_v2 = LAST_INSERT_ID();

INSERT INTO `budget_lines` (`family_id`, `budget_version_id`, `category_id`, `month_no`, `amount_sek`) VALUES
    (@demo_family_id, @bv_v1, @cat_lon, 1, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 1, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 1, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 1, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 1, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 1, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 1, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 1, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 1, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 1, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 1, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 1, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 1, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 1, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 1, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 1, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 1, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 1, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 1, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 1, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 1, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 1, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 1, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 2, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 2, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 2, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 2, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 2, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 2, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 2, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 2, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 2, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 2, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 2, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 2, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 2, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 2, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 2, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 2, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 2, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 2, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 2, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 2, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 2, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 2, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 2, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 3, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 3, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 3, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 3, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 3, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 3, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 3, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 3, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 3, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 3, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 3, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 3, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 3, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 3, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 3, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 3, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 3, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 3, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 3, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 3, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 3, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 3, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 3, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 4, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 4, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 4, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 4, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 4, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 4, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 4, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 4, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 4, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 4, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 4, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 4, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 4, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 4, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 4, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 4, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 4, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 4, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 4, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 4, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 4, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 4, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 4, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 5, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 5, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 5, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 5, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 5, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 5, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 5, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 5, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 5, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 5, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 5, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 5, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 5, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 5, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 5, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 5, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 5, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 5, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 5, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 5, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 5, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 5, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 5, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 6, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 6, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 6, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 6, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 6, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 6, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 6, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 6, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 6, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 6, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 6, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 6, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 6, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 6, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 6, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 6, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 6, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 6, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 6, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 6, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 6, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 6, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 6, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 7, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 7, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 7, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 7, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 7, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 7, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 7, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 7, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 7, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 7, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 7, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 7, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 7, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 7, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 7, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 7, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 7, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 7, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 7, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 7, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 7, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 7, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 7, 5000.00),
    (@demo_family_id, @bv_v2, @cat_lon, 7, 68000.00),
    (@demo_family_id, @bv_v2, @cat_barnbidrag, 7, 2500.00),
    (@demo_family_id, @bv_v2, @cat_ranta_bolan, 7, 8100.00),
    (@demo_family_id, @bv_v2, @cat_el, 7, 1850.00),
    (@demo_family_id, @bv_v2, @cat_bredband, 7, 850.00),
    (@demo_family_id, @bv_v2, @cat_forsakring, 7, 1250.00),
    (@demo_family_id, @bv_v2, @cat_drift, 7, 900.00),
    (@demo_family_id, @bv_v2, @cat_matbutik, 7, 8900.00),
    (@demo_family_id, @bv_v2, @cat_kaffe, 7, 1200.00),
    (@demo_family_id, @bv_v2, @cat_bransle, 7, 1800.00),
    (@demo_family_id, @bv_v2, @cat_kollektiv, 7, 1020.00),
    (@demo_family_id, @bv_v2, @cat_bilforsakring, 7, 950.00),
    (@demo_family_id, @bv_v2, @cat_restaurang, 7, 2600.00),
    (@demo_family_id, @bv_v2, @cat_streaming, 7, 420.00),
    (@demo_family_id, @bv_v2, @cat_resa, 7, 2000.00),
    (@demo_family_id, @bv_v2, @cat_tradgard, 7, 800.00),
    (@demo_family_id, @bv_v2, @cat_hem_hushall, 7, 1400.00),
    (@demo_family_id, @bv_v2, @cat_klader, 7, 1600.00),
    (@demo_family_id, @bv_v2, @cat_apotek, 7, 500.00),
    (@demo_family_id, @bv_v2, @cat_spar_isk, 7, 9000.00),
    (@demo_family_id, @bv_v2, @cat_spar_barn, 7, 2500.00),
    (@demo_family_id, @bv_v2, @cat_spar_buffert, 7, 3000.00),
    (@demo_family_id, @bv_v2, @cat_amort_villa, 7, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 8, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 8, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 8, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 8, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 8, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 8, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 8, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 8, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 8, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 8, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 8, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 8, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 8, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 8, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 8, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 8, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 8, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 8, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 8, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 8, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 8, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 8, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 8, 5000.00),
    (@demo_family_id, @bv_v2, @cat_lon, 8, 68000.00),
    (@demo_family_id, @bv_v2, @cat_barnbidrag, 8, 2500.00),
    (@demo_family_id, @bv_v2, @cat_ranta_bolan, 8, 8100.00),
    (@demo_family_id, @bv_v2, @cat_el, 8, 1850.00),
    (@demo_family_id, @bv_v2, @cat_bredband, 8, 850.00),
    (@demo_family_id, @bv_v2, @cat_forsakring, 8, 1250.00),
    (@demo_family_id, @bv_v2, @cat_drift, 8, 900.00),
    (@demo_family_id, @bv_v2, @cat_matbutik, 8, 8900.00),
    (@demo_family_id, @bv_v2, @cat_kaffe, 8, 1200.00),
    (@demo_family_id, @bv_v2, @cat_bransle, 8, 1800.00),
    (@demo_family_id, @bv_v2, @cat_kollektiv, 8, 1020.00),
    (@demo_family_id, @bv_v2, @cat_bilforsakring, 8, 950.00),
    (@demo_family_id, @bv_v2, @cat_restaurang, 8, 2600.00),
    (@demo_family_id, @bv_v2, @cat_streaming, 8, 420.00),
    (@demo_family_id, @bv_v2, @cat_resa, 8, 2000.00),
    (@demo_family_id, @bv_v2, @cat_tradgard, 8, 800.00),
    (@demo_family_id, @bv_v2, @cat_hem_hushall, 8, 1400.00),
    (@demo_family_id, @bv_v2, @cat_klader, 8, 1600.00),
    (@demo_family_id, @bv_v2, @cat_apotek, 8, 500.00),
    (@demo_family_id, @bv_v2, @cat_spar_isk, 8, 9000.00),
    (@demo_family_id, @bv_v2, @cat_spar_barn, 8, 2500.00),
    (@demo_family_id, @bv_v2, @cat_spar_buffert, 8, 3000.00),
    (@demo_family_id, @bv_v2, @cat_amort_villa, 8, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 9, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 9, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 9, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 9, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 9, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 9, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 9, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 9, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 9, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 9, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 9, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 9, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 9, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 9, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 9, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 9, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 9, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 9, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 9, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 9, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 9, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 9, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 9, 5000.00),
    (@demo_family_id, @bv_v2, @cat_lon, 9, 68000.00),
    (@demo_family_id, @bv_v2, @cat_barnbidrag, 9, 2500.00),
    (@demo_family_id, @bv_v2, @cat_ranta_bolan, 9, 8100.00),
    (@demo_family_id, @bv_v2, @cat_el, 9, 1850.00),
    (@demo_family_id, @bv_v2, @cat_bredband, 9, 850.00),
    (@demo_family_id, @bv_v2, @cat_forsakring, 9, 1250.00),
    (@demo_family_id, @bv_v2, @cat_drift, 9, 900.00),
    (@demo_family_id, @bv_v2, @cat_matbutik, 9, 8900.00),
    (@demo_family_id, @bv_v2, @cat_kaffe, 9, 1200.00),
    (@demo_family_id, @bv_v2, @cat_bransle, 9, 1800.00),
    (@demo_family_id, @bv_v2, @cat_kollektiv, 9, 1020.00),
    (@demo_family_id, @bv_v2, @cat_bilforsakring, 9, 950.00),
    (@demo_family_id, @bv_v2, @cat_restaurang, 9, 2600.00),
    (@demo_family_id, @bv_v2, @cat_streaming, 9, 420.00),
    (@demo_family_id, @bv_v2, @cat_resa, 9, 2000.00),
    (@demo_family_id, @bv_v2, @cat_tradgard, 9, 800.00),
    (@demo_family_id, @bv_v2, @cat_hem_hushall, 9, 1400.00),
    (@demo_family_id, @bv_v2, @cat_klader, 9, 1600.00),
    (@demo_family_id, @bv_v2, @cat_apotek, 9, 500.00),
    (@demo_family_id, @bv_v2, @cat_spar_isk, 9, 9000.00),
    (@demo_family_id, @bv_v2, @cat_spar_barn, 9, 2500.00),
    (@demo_family_id, @bv_v2, @cat_spar_buffert, 9, 3000.00),
    (@demo_family_id, @bv_v2, @cat_amort_villa, 9, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 10, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 10, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 10, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 10, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 10, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 10, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 10, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 10, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 10, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 10, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 10, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 10, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 10, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 10, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 10, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 10, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 10, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 10, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 10, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 10, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 10, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 10, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 10, 5000.00),
    (@demo_family_id, @bv_v2, @cat_lon, 10, 68000.00),
    (@demo_family_id, @bv_v2, @cat_barnbidrag, 10, 2500.00),
    (@demo_family_id, @bv_v2, @cat_ranta_bolan, 10, 8100.00),
    (@demo_family_id, @bv_v2, @cat_el, 10, 1850.00),
    (@demo_family_id, @bv_v2, @cat_bredband, 10, 850.00),
    (@demo_family_id, @bv_v2, @cat_forsakring, 10, 1250.00),
    (@demo_family_id, @bv_v2, @cat_drift, 10, 900.00),
    (@demo_family_id, @bv_v2, @cat_matbutik, 10, 8900.00),
    (@demo_family_id, @bv_v2, @cat_kaffe, 10, 1200.00),
    (@demo_family_id, @bv_v2, @cat_bransle, 10, 1800.00),
    (@demo_family_id, @bv_v2, @cat_kollektiv, 10, 1020.00),
    (@demo_family_id, @bv_v2, @cat_bilforsakring, 10, 950.00),
    (@demo_family_id, @bv_v2, @cat_restaurang, 10, 2600.00),
    (@demo_family_id, @bv_v2, @cat_streaming, 10, 420.00),
    (@demo_family_id, @bv_v2, @cat_resa, 10, 2000.00),
    (@demo_family_id, @bv_v2, @cat_tradgard, 10, 800.00),
    (@demo_family_id, @bv_v2, @cat_hem_hushall, 10, 1400.00),
    (@demo_family_id, @bv_v2, @cat_klader, 10, 1600.00),
    (@demo_family_id, @bv_v2, @cat_apotek, 10, 500.00),
    (@demo_family_id, @bv_v2, @cat_spar_isk, 10, 9000.00),
    (@demo_family_id, @bv_v2, @cat_spar_barn, 10, 2500.00),
    (@demo_family_id, @bv_v2, @cat_spar_buffert, 10, 3000.00),
    (@demo_family_id, @bv_v2, @cat_amort_villa, 10, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 11, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 11, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 11, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 11, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 11, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 11, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 11, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 11, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 11, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 11, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 11, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 11, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 11, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 11, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 11, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 11, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 11, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 11, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 11, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 11, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 11, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 11, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 11, 5000.00),
    (@demo_family_id, @bv_v2, @cat_lon, 11, 68000.00),
    (@demo_family_id, @bv_v2, @cat_barnbidrag, 11, 2500.00),
    (@demo_family_id, @bv_v2, @cat_ranta_bolan, 11, 8100.00),
    (@demo_family_id, @bv_v2, @cat_el, 11, 1850.00),
    (@demo_family_id, @bv_v2, @cat_bredband, 11, 850.00),
    (@demo_family_id, @bv_v2, @cat_forsakring, 11, 1250.00),
    (@demo_family_id, @bv_v2, @cat_drift, 11, 900.00),
    (@demo_family_id, @bv_v2, @cat_matbutik, 11, 8900.00),
    (@demo_family_id, @bv_v2, @cat_kaffe, 11, 1200.00),
    (@demo_family_id, @bv_v2, @cat_bransle, 11, 1800.00),
    (@demo_family_id, @bv_v2, @cat_kollektiv, 11, 1020.00),
    (@demo_family_id, @bv_v2, @cat_bilforsakring, 11, 950.00),
    (@demo_family_id, @bv_v2, @cat_restaurang, 11, 2600.00),
    (@demo_family_id, @bv_v2, @cat_streaming, 11, 420.00),
    (@demo_family_id, @bv_v2, @cat_resa, 11, 2000.00),
    (@demo_family_id, @bv_v2, @cat_tradgard, 11, 800.00),
    (@demo_family_id, @bv_v2, @cat_hem_hushall, 11, 1400.00),
    (@demo_family_id, @bv_v2, @cat_klader, 11, 1600.00),
    (@demo_family_id, @bv_v2, @cat_apotek, 11, 500.00),
    (@demo_family_id, @bv_v2, @cat_spar_isk, 11, 9000.00),
    (@demo_family_id, @bv_v2, @cat_spar_barn, 11, 2500.00),
    (@demo_family_id, @bv_v2, @cat_spar_buffert, 11, 3000.00),
    (@demo_family_id, @bv_v2, @cat_amort_villa, 11, 5000.00),
    (@demo_family_id, @bv_v1, @cat_lon, 12, 68000.00),
    (@demo_family_id, @bv_v1, @cat_barnbidrag, 12, 2500.00),
    (@demo_family_id, @bv_v1, @cat_ranta_bolan, 12, 8350.00),
    (@demo_family_id, @bv_v1, @cat_el, 12, 2200.00),
    (@demo_family_id, @bv_v1, @cat_bredband, 12, 850.00),
    (@demo_family_id, @bv_v1, @cat_forsakring, 12, 1250.00),
    (@demo_family_id, @bv_v1, @cat_drift, 12, 900.00),
    (@demo_family_id, @bv_v1, @cat_matbutik, 12, 8200.00),
    (@demo_family_id, @bv_v1, @cat_kaffe, 12, 1200.00),
    (@demo_family_id, @bv_v1, @cat_bransle, 12, 1800.00),
    (@demo_family_id, @bv_v1, @cat_kollektiv, 12, 1020.00),
    (@demo_family_id, @bv_v1, @cat_bilforsakring, 12, 950.00),
    (@demo_family_id, @bv_v1, @cat_restaurang, 12, 2600.00),
    (@demo_family_id, @bv_v1, @cat_streaming, 12, 420.00),
    (@demo_family_id, @bv_v1, @cat_resa, 12, 2000.00),
    (@demo_family_id, @bv_v1, @cat_tradgard, 12, 800.00),
    (@demo_family_id, @bv_v1, @cat_hem_hushall, 12, 1400.00),
    (@demo_family_id, @bv_v1, @cat_klader, 12, 1600.00),
    (@demo_family_id, @bv_v1, @cat_apotek, 12, 500.00),
    (@demo_family_id, @bv_v1, @cat_spar_isk, 12, 8000.00),
    (@demo_family_id, @bv_v1, @cat_spar_barn, 12, 2500.00),
    (@demo_family_id, @bv_v1, @cat_spar_buffert, 12, 3000.00),
    (@demo_family_id, @bv_v1, @cat_amort_villa, 12, 5000.00),
    (@demo_family_id, @bv_v2, @cat_lon, 12, 68000.00),
    (@demo_family_id, @bv_v2, @cat_barnbidrag, 12, 2500.00),
    (@demo_family_id, @bv_v2, @cat_ranta_bolan, 12, 8100.00),
    (@demo_family_id, @bv_v2, @cat_el, 12, 1850.00),
    (@demo_family_id, @bv_v2, @cat_bredband, 12, 850.00),
    (@demo_family_id, @bv_v2, @cat_forsakring, 12, 1250.00),
    (@demo_family_id, @bv_v2, @cat_drift, 12, 900.00),
    (@demo_family_id, @bv_v2, @cat_matbutik, 12, 8900.00),
    (@demo_family_id, @bv_v2, @cat_kaffe, 12, 1200.00),
    (@demo_family_id, @bv_v2, @cat_bransle, 12, 1800.00),
    (@demo_family_id, @bv_v2, @cat_kollektiv, 12, 1020.00),
    (@demo_family_id, @bv_v2, @cat_bilforsakring, 12, 950.00),
    (@demo_family_id, @bv_v2, @cat_restaurang, 12, 2600.00),
    (@demo_family_id, @bv_v2, @cat_streaming, 12, 420.00),
    (@demo_family_id, @bv_v2, @cat_resa, 12, 2000.00),
    (@demo_family_id, @bv_v2, @cat_tradgard, 12, 800.00),
    (@demo_family_id, @bv_v2, @cat_hem_hushall, 12, 1400.00),
    (@demo_family_id, @bv_v2, @cat_klader, 12, 1600.00),
    (@demo_family_id, @bv_v2, @cat_apotek, 12, 500.00),
    (@demo_family_id, @bv_v2, @cat_spar_isk, 12, 9000.00),
    (@demo_family_id, @bv_v2, @cat_spar_barn, 12, 2500.00),
    (@demo_family_id, @bv_v2, @cat_spar_buffert, 12, 3000.00),
    (@demo_family_id, @bv_v2, @cat_amort_villa, 12, 5000.00);

-- -----------------------------------------------------------------------------
-- D. Banktransaktioner (~100 rader, 2026-01–2026-12), Granskningskö (8 AI_PENDING),
--    Splittar (2), Extraordinära poster (3) & Parade interna överföringar (4)
-- -----------------------------------------------------------------------------
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_lone, NULL, '2026-01-25', '2026-01-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, 'b4d068bcc02a4c8842f89a8918d7daf1f1cc4517d18ed5c6087c4cfdf6d373ba', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-01-20', '2026-01-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, '2842937979ba2cf8f8edce568f264d68a55cb6979e8be47e86745c00fa718021', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-01-27', '2026-01-27', 'SBAB RÄNTA BOLÅN', -8350.00, NULL, 1, 'd695c28bdff320494f22b2114d8e8c763aeb385afa6e6fb249b099ff4db72350', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-01-27', '2026-01-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, '0f87b57322bd4182c3d6791b4fb61d97d270e1d5428e7c3008e7806f581437a3', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-01-15', '2026-01-15', 'ELLEVIO AB ELNÄT', -2680.00, NULL, 1, 'df8b3c2e5147ce1e0396c89e69912fa9224d7d0b512773ba2b3a5efcc0152a12', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-01-02', '2026-01-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, '6f2a147e2b65fd73e97103232efae7f6b0459e6d058c59342f323074303e880d', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-01-06', '2026-01-06', 'ICA MAXI STORMARKNAD', -4060.00, NULL, 1, 'c2384da30471964dce3b4034e378ec622323dda750f2314739562e44fd8d2ad6', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-01-18', '2026-01-18', 'WILLYS HEMMA', -3805.00, NULL, 1, '929e62042f839f126360964e9c1e2ed2d9435d6a44dd8d030fa8d51f6514bf0e', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-01-10', '2026-01-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, 'a68abd16be87419b871a7e5959a99336142a742a3a2c056449e6677c9c7e41c4', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-01-12', '2026-01-12', 'CIRCLE K DRIVMEDEL', -1700.00, NULL, 1, '6af8915044da9a1ef12044c92c90eabfaa4ee9ed3bde4fa5c5f6f3b4c99d6705', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-01-14', '2026-01-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, '99c3c5f063b445c2558b62aaa4d91514703b3bd7d0c0bb64a7f15eba5060b362', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-02-25', '2026-02-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, '4c4c25b244e29aaa99a51365aefc56723b56d76b32cf0c1f4fb3659582ea6e71', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-02-20', '2026-02-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, 'b95a0801f80018daa0005e9db9d97cae11fa801f1ac692ab6d9dbc6f52addabd', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-02-27', '2026-02-27', 'SBAB RÄNTA BOLÅN', -8350.00, NULL, 1, 'd76e813a6b697be46476f936d2dc779688d177843b6ab70d93397ac2600a1306', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-02-27', '2026-02-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, 'ad9a835f8d9024a310775ef47a9e7f461434a4472d4307796a3aff9c34fc4bd3', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-02-15', '2026-02-15', 'ELLEVIO AB ELNÄT', -2680.00, NULL, 1, '4ea31b8fa67ca1bec0a5157fef8aba31f7371ca34603d0c469509caec147e38e', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-02-02', '2026-02-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, '975f3dd1d349fade409defeb5ce5c79ddcb41e31b4d73fe492bd021440b811ea', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-02-06', '2026-02-06', 'ICA MAXI STORMARKNAD', -4270.00, NULL, 1, 'ba4e6739b1da4bbf8261a7d4d2ab8b6b1cb63596423a6d70cca6e37c34054cce', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-02-18', '2026-02-18', 'WILLYS HEMMA', -3990.00, NULL, 1, '0752f0b77f67d048d91689b995f19fa787523629a7ffbdfce7fe8a7330984972', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-02-10', '2026-02-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, '22f89f48ce84795791592932abdda23c8f8b900c69bd4916781352ff23045672', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-02-12', '2026-02-12', 'CIRCLE K DRIVMEDEL', -1420.00, NULL, 1, 'df3d6e02525fc7f0e2e02ca4dbba53b0b1ba76df1c3ffed1e4a14e956efcf4bb', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-02-14', '2026-02-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, 'a08da513dd7fd3e39e7d44870f68897af78f26d3f4ac8c9d54658a39d8d94da2', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-03-25', '2026-03-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, '534bb5543e59218658cac0886aa40ac36aa27583afbe94f742cbd058b858faad', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-03-20', '2026-03-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, '7a2612c1e7ea8792c3d270f49c9e620f0251d69e9c21bd3e595b3f6f44f98023', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-03-27', '2026-03-27', 'SBAB RÄNTA BOLÅN', -8350.00, NULL, 1, '32c89948fe5a8f1d6142d3979f7ce615973dddb8708789d2188cc209d1565424', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-03-27', '2026-03-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, 'e326cf7accf83fa5d391bf9d423be6dcbeee0b72f57fde32a0bd05c4a6ebf899', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-03-15', '2026-03-15', 'ELLEVIO AB ELNÄT', -2680.00, NULL, 1, '29ec8848e265532d98edc86b7d94ce41e002babdae05a3ae0760e205da041288', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-03-02', '2026-03-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, '55343f5a7c852d66b8a27931c9c7be2bb7a6d304dd39d5eae3a3bd9702815469', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-03-06', '2026-03-06', 'ICA MAXI STORMARKNAD', -3850.00, NULL, 1, '3a8234cd1db4b5567d10516af281f54764f9d866067bba9db797d948d49a0062', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-03-18', '2026-03-18', 'WILLYS HEMMA', -4175.00, NULL, 1, 'dfb43e92c6ad8fee9c2b3d539d5b630faf98bb508d34453ba13628c6037a28c3', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-03-10', '2026-03-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, 'ca2d0d6e78fc34f0ad04d07bcd5855ae13f7df14253275680e1afe04cc1195a7', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-03-12', '2026-03-12', 'CIRCLE K DRIVMEDEL', -1700.00, NULL, 1, '0a268652eea814e433451df28a642a2fdabeb084e74ba1b02bac73dea0ce496f', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-03-14', '2026-03-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, 'b19cdae61e2a9185db64932216a271c43841f84083a7a0f642e3c10371a14eba', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-04-25', '2026-04-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, '84088b3a77f82c192b5e596b34021dab2e63ba377fca702b51d608da1b37e7fc', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-04-20', '2026-04-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, '5a9c5d11eb0b6157dba3b76e5c61872f5baa3885c4eb245c45c2a1a1ccda0af9', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-04-27', '2026-04-27', 'SBAB RÄNTA BOLÅN', -8350.00, NULL, 1, 'fe4246ba398f02457c3e01af2eb7f59d8bd39dc3b4dc0e72deac759d49e39082', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-04-27', '2026-04-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, '456d84d9ea470a4d2d64f8a8c4ebebc4f0b18429365c3903f991406db7f55132', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-04-15', '2026-04-15', 'ELLEVIO AB ELNÄT', -1190.00, NULL, 1, '8bb76636ca1a0e156bcf603e605f37d184b326ebd3a372762ff90160c0777b78', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-04-02', '2026-04-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, 'ed68f0a10b7fc543accd0518d19518b0dc8085a9a5f36ddc639feae5a8354b3b', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-04-06', '2026-04-06', 'ICA MAXI STORMARKNAD', -4060.00, NULL, 1, 'fea5126e7214b419b5959da363827b4588124676a8976687a4035330de74113e', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-04-18', '2026-04-18', 'WILLYS HEMMA', -3620.00, NULL, 1, '3ec3c64170a3d8d9b483e6c3a13d6ae2b0fe0f065477f7b4d4f37ef9044a25ce', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-04-10', '2026-04-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, '0b087ffb330f19e5a11b08e0b6da36ae996b2ab080cb4d003bd033b8e7ab90f0', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-04-12', '2026-04-12', 'CIRCLE K DRIVMEDEL', -1420.00, NULL, 1, '4a96abd6187877061de80f1d70dcbb6f500e3b32b3e07aea629f6ae2d4e74186', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-04-14', '2026-04-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, 'b8c098da72b2a037687579d6b97a9846e64b21b8b6e4a4d6d67bb3c855b79124', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-05-25', '2026-05-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, '5ffc029959a63b93439e91b7803549f6d32fcaaf4e1878fc55c20fcaf9d19671', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-05-20', '2026-05-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, '5ed58d7e117202f4d58f08666cbb566c533e962a1694ac5ef67592ba8c758b59', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-05-27', '2026-05-27', 'SBAB RÄNTA BOLÅN', -8350.00, NULL, 1, 'de5a71f9d9d9a932eef8e6b8d08d3b05dfca455ea47282de575bae83f5f94592', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-05-27', '2026-05-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, '32ed4f7fc0291032db25b979affc0be2aef50b66b1a6f948ddc41a767e4bff1e', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-05-15', '2026-05-15', 'ELLEVIO AB ELNÄT', -1190.00, NULL, 1, 'a636c2642f858a4e50ad034de844e1f3ef3549eaeefe429ff859e96c66fc4500', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-05-02', '2026-05-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, '9f64ba944869852ca3d090732e2d2c86af68fca35d7c7880c85def74ecf6d62d', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-05-06', '2026-05-06', 'ICA MAXI STORMARKNAD', -4270.00, NULL, 1, 'cd273c13ac95adba998464ea05f1201eff3bca09c12a901c490a28615184476c', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-05-18', '2026-05-18', 'WILLYS HEMMA', -3805.00, NULL, 1, '5091e0709d0e2d0b6f34403ac0517ae3290d522615aa8ce1a143b0e8b180ebf0', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-05-10', '2026-05-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, 'e703b27728ea05263f24304d017bd5fe3d1f41bb7f2d16f39b2d8b1c3c3d0d6b', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-05-12', '2026-05-12', 'CIRCLE K DRIVMEDEL', -1700.00, NULL, 1, '2e18314688ffdc51e95fd5ce4523185d7ea8184cc34b09de742debb6bb6a53bf', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-05-14', '2026-05-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, '3ddccab420b1138e2038ec4594e3808945fcc1f2441cf480d982ce536e768fb7', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-06-25', '2026-06-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, '9ce6594b59a4fcb91a8436c17388c4b5164378f14f181cb8361ede15a94f8963', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-06-20', '2026-06-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, 'ed8ec303efea3175271c8208ee0851f335d9c3419ea33ed002406a0f1a27da81', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-06-27', '2026-06-27', 'SBAB RÄNTA BOLÅN', -8350.00, NULL, 1, '1a66cdd591dadff3ebf99e9acfd5ff57b545629fd4b0b8d5241129670bd4d26b', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-06-27', '2026-06-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, '5f3e9956978e0e02642d28d8da42a859a6cafd4105f89818b30b779c75558ad3', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-06-15', '2026-06-15', 'ELLEVIO AB ELNÄT', -1190.00, NULL, 1, '9ae24d633010d3f669432a60c9d189ffa314df2b767db37c310777e7edc6212e', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-06-02', '2026-06-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, 'b9547b8b346e977d37ba020f95f51a4a6a94e3a8a525c27a0a0eb1fc569fa5f8', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-06-06', '2026-06-06', 'ICA MAXI STORMARKNAD', -3850.00, NULL, 1, '636967a1291bc7c0b86f4ece47bf84b6cd3884da65e6ab737201287d8eb0f79d', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-06-18', '2026-06-18', 'WILLYS HEMMA', -3990.00, NULL, 1, '41bf80bfe3282639042020db2f49995e806f2a68d04f762a14585d80745dabc3', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-06-10', '2026-06-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, 'c4d61eb41d8878e37265b9b3025918989ac7581945dcdae9b45c2337a24dd972', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-06-12', '2026-06-12', 'CIRCLE K DRIVMEDEL', -1420.00, NULL, 1, 'd7e01cd40e46d40984d6aea1227b7aec06186da0ef557fceccd06b30182ac285', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-06-14', '2026-06-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, '4cf0fdb8866d1067c37751e36a30e3d140bffe08faf309717381862d32bc46e0', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-07-25', '2026-07-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, 'ef0c974a80b871d8c8a38e6636c8fc4b9b0d01f4dd29c741a90275cfec4eec65', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-07-20', '2026-07-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, '0cb03368d07aa16637e798be80a7cedbfb061e0e408e20d6635c42956a2379d8', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-07-27', '2026-07-27', 'SBAB RÄNTA BOLÅN', -8050.00, NULL, 1, 'e0a6beec8903ffce0fc09a31dd5a73846962c3c14373b9e6a37e6bb6f3415d00', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-07-27', '2026-07-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, 'f835e95a9ffaa012dab912fa550efa2f20b44f2f125f2d81fcf107f2e1c0dbc6', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-07-15', '2026-07-15', 'ELLEVIO AB ELNÄT', -1190.00, NULL, 1, '68e652f7161d90f4903942c0bf84e8ccf7768530e2de24ba2abd3fc749f67e22', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-07-02', '2026-07-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, '8855fec950b6db7f431dd75746d15bfcd9bf9618de0ea57340397c3799a0144a', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-07-06', '2026-07-06', 'ICA MAXI STORMARKNAD', -4060.00, NULL, 1, 'c5ec7a9d290c84310084b62b799f7149299d2ec26780c3e9bc5d5068029abc4c', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-07-18', '2026-07-18', 'WILLYS HEMMA', -4175.00, NULL, 1, '92d058d634b7f26e50ffc4b0c93bf9d5f1b30a42052a7cc604316560be685faa', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-07-10', '2026-07-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, '571510110c840a487b83f854ade75f5826e6687a1f819111c10d2f3e26e1f4da', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-07-12', '2026-07-12', 'CIRCLE K DRIVMEDEL', -1700.00, NULL, 1, '48afced5ef2898f5c403750f89bbcab908f9a46d117d68ab5c8d458e4e6367c9', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-07-14', '2026-07-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, '1f57074998b012943947ed844ae7d7918efb7d6416bab428243b72a490918c35', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-08-25', '2026-08-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, '161091d66bf3c56fbe6fd3f2414c484ef25b9d36149e0bc33cd02347c067040a', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-08-20', '2026-08-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, '058413bfde6eafebc69cf83275644410d41ffd0ff8f069babc4407bfcc37b448', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-08-27', '2026-08-27', 'SBAB RÄNTA BOLÅN', -8050.00, NULL, 1, 'a34c4f421f6f30de63d2fa63adf7feedc1ab3ad3e5e20ab7a3f076d947806a52', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-08-27', '2026-08-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, '2630e679b5ede22be67a32b7f5fbe748accc96760eb76fdf5c8cd2cd55cae106', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-08-15', '2026-08-15', 'ELLEVIO AB ELNÄT', -1190.00, NULL, 1, '172d9bd6e3b16d3828d310935666c483d31fbf4ba46389f86df1fe668bdfc711', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-08-02', '2026-08-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, '17d494849afedb0cf0770d26c4419f5f8609d7a375b0cd98e1e242a9c9ffbd50', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-08-06', '2026-08-06', 'ICA MAXI STORMARKNAD', -4270.00, NULL, 1, '2aa5211aef5316f4ace3ad37a79a7d1fb2093f76c59181b07475df3c2187908c', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-08-18', '2026-08-18', 'WILLYS HEMMA', -3620.00, NULL, 1, 'ce958f205e52de6e016c3ffc8a54ebf4032516ea8c1d1adab58675fb0b84bb13', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-08-10', '2026-08-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, '384d48a16cd453affb495e27a5dfb69a288a5cbeadc0d6825ba2189614120ca0', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-08-12', '2026-08-12', 'CIRCLE K DRIVMEDEL', -1420.00, NULL, 1, '79401eb8ac37a3db07154c42148ae11b3a2b0638338a7ff65068577dc667e0aa', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-08-14', '2026-08-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, '356288fee901ad8d1a4b335f8e4bf64894ab91762d8200b3ec1bcac7b273d6c6', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-09-25', '2026-09-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, 'daa8dc1537682d27378d316dd9447413dcc73ca01f50199a95a7402843dc65e5', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-09-20', '2026-09-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, 'b9f31bc3082d60f06bc26db3c6cce41333729c50ed1e8f48d1764ab891d96589', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-09-27', '2026-09-27', 'SBAB RÄNTA BOLÅN', -8050.00, NULL, 1, '2046dab32451d05a76bece2d984a482cec8714a2a36be60d477ee70dcbc397ec', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-09-27', '2026-09-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, 'c4ac24abc6feb5b2673e27a151e0bbe60e49097bf8b0e94ea7bfaa3f3383c5bd', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-09-15', '2026-09-15', 'ELLEVIO AB ELNÄT', -1190.00, NULL, 1, 'bda07e454a69be2880d95a4c2c4ffdda01a937de431faa5d3447ee994df61ee9', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-09-02', '2026-09-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, 'd5fac770dd36c43cdf180a9c0bca6362b742823919e605912535803494cf265b', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-09-06', '2026-09-06', 'ICA MAXI STORMARKNAD', -3850.00, NULL, 1, '634cfc7cc250e27b3268e32ff60a655c1e4065ac4df5e08d67ed3bf55087f275', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-09-18', '2026-09-18', 'WILLYS HEMMA', -3805.00, NULL, 1, '4a7bf50815ecd7b323c3a9e37a446a24f4453b25e87c745cf9db888ed1b6e836', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-09-10', '2026-09-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, '854e7c56fd68724aad2d86f0c9ca0dcda6473cca8a0d61ffaa77d6a12b5109a6', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-09-12', '2026-09-12', 'CIRCLE K DRIVMEDEL', -1700.00, NULL, 1, '779b07fddb8b6ea957b0b8d7f449694f5ca33cd897ff94281a27e934732b19b1', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-09-14', '2026-09-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, '08d24b14f3c9e89b475eba0ac2e33feed8fda80c8949d577e86419c0d3c5cfb1', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-10-25', '2026-10-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, '9437e0057c546dd7eac9e2441ff80c53909fb4808bad62fed47288f87899ba6a', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-10-20', '2026-10-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, '7d357ec92fc121750d8e76e8a5aeb0d922f08019261d66976218d19f9200f62f', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-10-27', '2026-10-27', 'SBAB RÄNTA BOLÅN', -8050.00, NULL, 1, 'd89461dc736209e8895d5720d172f8c23629a955e3770cb3c1d6af29957f5313', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-10-27', '2026-10-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, '9462c4c029a9176ddefae4eb0b0389641efbd5711c40314f1b94ecad0b35fcaa', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-10-15', '2026-10-15', 'ELLEVIO AB ELNÄT', -1190.00, NULL, 1, '8817d694a61b0034d946ca1e8173fd150ea2e0975d6b0b15af68938a4ebea8a8', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-10-02', '2026-10-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, 'e2e4f55d0e082db4307aa4ba142e8529990df5cf312deb1e429f8a624544e28b', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-10-06', '2026-10-06', 'ICA MAXI STORMARKNAD', -4060.00, NULL, 1, 'cc66a81beaa5a940704ae2f9ab10194696cb1b71bc33ee0e1f0db5a446f10d30', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-10-18', '2026-10-18', 'WILLYS HEMMA', -3990.00, NULL, 1, 'acbbbcc82e28858015737e0b7a94d22839cc4ed20207290dd77d3644d41352c3', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-10-10', '2026-10-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, '832d2132b162c47af9b940a79c9ab9b652685e3cbd76fb3ad5f4a36aa2d9b235', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-10-12', '2026-10-12', 'CIRCLE K DRIVMEDEL', -1420.00, NULL, 1, '8adddb806043d7e9164fab603ecfc7bb0fa8429105b44b9ceecd3b309a6e6dad', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-10-14', '2026-10-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, '35f937ed215499e52a9e88b1afdfc0ce3bc40a7ffcb6e1c65af79aa97c71bd02', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-11-25', '2026-11-25', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, 'af890e064f5c328ee1a87d6e60de7852880c20f9cb31175ecd2d094fbfe6b91b', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-11-20', '2026-11-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, 'e74d23be9caaa1989eed1479992760e3ad13cdc738ccab3f23ba9c0e32395fe8', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-11-27', '2026-11-27', 'SBAB RÄNTA BOLÅN', -8050.00, NULL, 1, '0f4f121c35a453b0889535cdceaf15da5997f6c4a61592aae3cf5ec9ddddac75', @cat_ranta_bolan, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-11-27', '2026-11-27', 'SBAB AMORT BOLÅN', -5000.00, NULL, 1, '0b9b67dc944356cfacc415d1e93aa3c080de71f49cb909795eebd5070d61d59e', @cat_amort_villa, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-11-15', '2026-11-15', 'ELLEVIO AB ELNÄT', -2680.00, NULL, 1, '7c71c4b4c37dcd43c088e6c10229c389a2f0ca1ca176c91894bdb3cb870ebeee', @cat_el, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-11-02', '2026-11-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, '2c097864ad2f587aff887c452e738fa4a40ed31a350288c7d5716b66e72ffd92', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-11-06', '2026-11-06', 'ICA MAXI STORMARKNAD', -4270.00, NULL, 1, '24d61494b03125d066f2b9c25abd982d8f98ba15fd4812338261df86c7754415', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-11-18', '2026-11-18', 'WILLYS HEMMA', -4175.00, NULL, 1, 'c05d239dfff444b3249f09582c552f8f0bfe8bf428a74bcb304e011d697fc539', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-11-10', '2026-11-10', 'SPOTIFY & NETFLIX', -418.00, NULL, 1, 'f6c46d34b2b5f9968ee9a92998810976d8c01d353414042e669a2dbd9440d792', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-11-12', '2026-11-12', 'CIRCLE K DRIVMEDEL', -1700.00, NULL, 1, '705231a42850e5f2cf84953d748d3e4b401107a63c97b130fdaa8a5c05791d5f', @cat_bransle, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-11-14', '2026-11-14', 'SL MÅNADSKORT', -1020.00, NULL, 1, '71ddcf9b21628eb722cb0e5a0a2ae1b3b79c99e3318615dd2039115ba3afd5a0', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-12-23', '2026-12-23', 'LÖN ANNA & ERIK', 68400.00, NULL, 1, '8c0ebdc40b2990bdfb63af4aded8d28553f7bfc24e6c5ee79e1a133a3a1eda1d', @cat_lon, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-12-20', '2026-12-20', 'BARNBIDRAG FÖRSÄKRINGSKASSAN', 2500.00, NULL, 1, 'ba4f53026cac9b3b822b1bb0f992580ca829fa80ecea3b5ba2c55881f3702673', @cat_barnbidrag, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-12-02', '2026-12-02', 'IF SKADEFÖRSÄKRING VILLA', -1245.00, NULL, 1, 'b79ca2840a747ad332035e6bbfd5ed7fd373bab29b03c4da77c540c39ade0a4e', @cat_forsakring, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-12-05', '2026-12-05', 'TELIA SVERIGE AB', -849.00, NULL, 1, '0150a2bf7e567b658bc5e5a6079bd6395d017f2ef9e2c031cbe60f5f445c7d44', @cat_bredband, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-12-04', '2026-12-04', 'ICA MAXI STORMARKNAD', -2340.00, NULL, 1, '88dd8a107a6b8b3bcdcbd920fa57450304ba8d4d904745415225eb84946fd719', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-12-11', '2026-12-11', 'WILLYS HEMMA', -1985.00, NULL, 1, '3a9d24efcd02a6ec03b869995049075676fd51f34730f2b4b696ea613da99736', @cat_matbutik, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-12-09', '2026-12-09', 'SPOTIFY AB', -199.00, NULL, 1, '3b01fa55ba3e40843bccb4a9fe2f7029f8875b0289debc5d1f197bda9de6ab38', @cat_streaming, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-12-12', '2026-12-12', 'SL MÅNADSKORT', -1020.00, NULL, 1, 'ae9f7e6eb2b342ae81013d247929b9bed2b6f5b3592084b0107bd04a5fd856cd', @cat_kollektiv, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-12-15', '2026-12-15', 'APOTEKET AB', -435.00, NULL, 1, '7ba0f107390125288c2ca4bacf9fb56b48d871e7eaafcb80d63ae6671a788a74', @cat_apotek, 'AUTO_RULE', 0, NULL, 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-03-14', '2026-03-14', 'VÄRMEPUMP SERVICE & DELAR', -18500.00, NULL, 1, 'ba25dd0304a7bf11ba083d092b4db01758e9c33da55f787dfbc3e29907ec90db', @cat_drift, 'MANUAL', 1, 'Större engångsservice på bergvärmepump', 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_mc, NULL, '2026-07-19', '2026-07-19', 'SOMMARRESA ITALIEN FLYG & HOTELL', -32000.00, NULL, 1, 'd3642204fb79244d6751d784d3eb89bdc6bc45322923c3933bea10c6de74dee0', @cat_resa, 'MANUAL', 1, 'Sommarsemester 2026 utanför löpande månadsbudget', 0, 0, 'APPROVED', NULL),
    (@demo_family_id, @acc_lone, NULL, '2026-11-25', '2026-11-25', 'ÅRSBONUS ARBETSGIVARE', 25000.00, NULL, 1, '87d4451f709b3fbd4824551074719146701ca8ad9f8cb0823665c69e8892fb5f', @cat_bonus, 'MANUAL', 1, 'Engångsbonus 2026', 0, 0, 'APPROVED', NULL);

-- 2 Splittade transaktioner (category_id = NULL, is_split = 1, exakt summa)
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_mc, NULL, '2026-12-16', '2026-12-16', 'ICA MAXI STORHANDLING & HEM', -1840.00, NULL, 1, 'a896e5443ad41e120ea49089a46bb09c477ff38c62dc20a9be59403435369538', NULL, 'MANUAL', 0, NULL, 0, 1, 'APPROVED', NULL);
SET @tx_split_ica = LAST_INSERT_ID();
INSERT INTO `transaction_splits` (`family_id`, `bank_transaction_id`, `category_id`, `amount_sek`, `is_extraordinary`, `extraordinary_note`, `note`) VALUES
    (@demo_family_id, @tx_split_ica, @cat_matbutik,    -1390.00, 0, NULL, 'Matvaror'),
    (@demo_family_id, @tx_split_ica, @cat_hem_hushall,  -450.00, 0, NULL, 'Städ & hushållsartiklar');

INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_mc, NULL, '2026-10-11', '2026-10-11', 'BAUHAUS BYGG & TRÄDGÅRD', -2450.00, NULL, 1, 'efd673907175d9fa4d881b3e7a815bcba1361c889dcb490049515baedcc42cea', NULL, 'MANUAL', 0, NULL, 0, 1, 'APPROVED', NULL);
SET @tx_split_bauhaus = LAST_INSERT_ID();
INSERT INTO `transaction_splits` (`family_id`, `bank_transaction_id`, `category_id`, `amount_sek`, `is_extraordinary`, `extraordinary_note`, `note`) VALUES
    (@demo_family_id, @tx_split_bauhaus, @cat_hem_hushall, -1850.00, 0, NULL, 'Färg & inomhusmaterial'),
    (@demo_family_id, @tx_split_bauhaus, @cat_tradgard,     -600.00, 0, NULL, 'Höstlökar & trädgård');

-- 4 Parade interna överföringar (länkade i transfer_links, dubbelräknas aldrig)
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_lone, NULL, '2026-10-26', '2026-10-26', 'ÖVERFÖRING TILL BUFFERTKONTO', -3000.00, NULL, 1, '4059fd6c839a42500dca98a8f4e7e4f17348424901ee4f674eedec6e02858ce9', @cat_intern_ovf, 'TRANSFER', 0, NULL, 1, 0, 'APPROVED', NULL);
SET @tr_from_1 = LAST_INSERT_ID();
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_buffert, NULL, '2026-10-26', '2026-10-26', 'ÖVERFÖRING FRÅN LÖNEKONTO', 3000.00, NULL, 1, '902c6d110f90b6f18a55f9527596485f7f03adcdb3ad88443b3b970da3237581', @cat_intern_ovf, 'TRANSFER', 0, NULL, 1, 0, 'APPROVED', NULL);
SET @tr_to_1 = LAST_INSERT_ID();
INSERT INTO `transfer_links` (`family_id`, `from_transaction_id`, `to_transaction_id`, `match_method`, `confidence_pct`, `created_by_user_id`)
VALUES (@demo_family_id, @tr_from_1, @tr_to_1, 'AUTO', 100, NULL);
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_lone, NULL, '2026-11-26', '2026-11-26', 'ÖVERFÖRING TILL BUFFERTKONTO', -3000.00, NULL, 1, 'fb32f72a4b23f8e481f983ab0587e24b9a5f54a96329c074260750920df75b1e', @cat_intern_ovf, 'TRANSFER', 0, NULL, 1, 0, 'APPROVED', NULL);
SET @tr_from_2 = LAST_INSERT_ID();
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_buffert, NULL, '2026-11-26', '2026-11-26', 'ÖVERFÖRING FRÅN LÖNEKONTO', 3000.00, NULL, 1, 'd18a85915969b19be4d31a82aec2943ba1ac5b7c5a29f9119f5d91a843b7b5c2', @cat_intern_ovf, 'TRANSFER', 0, NULL, 1, 0, 'APPROVED', NULL);
SET @tr_to_2 = LAST_INSERT_ID();
INSERT INTO `transfer_links` (`family_id`, `from_transaction_id`, `to_transaction_id`, `match_method`, `confidence_pct`, `created_by_user_id`)
VALUES (@demo_family_id, @tr_from_2, @tr_to_2, 'AUTO', 100, NULL);
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_lone, NULL, '2026-12-26', '2026-12-26', 'ÖVERFÖRING TILL BUFFERTKONTO', -3000.00, NULL, 1, '40490b35b55b61cc0889937cfd0e2b889140a6ceddf21e892df6ae5f02ee7aae', @cat_intern_ovf, 'TRANSFER', 0, NULL, 1, 0, 'APPROVED', NULL);
SET @tr_from_3 = LAST_INSERT_ID();
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_buffert, NULL, '2026-12-26', '2026-12-26', 'ÖVERFÖRING FRÅN LÖNEKONTO', 3000.00, NULL, 1, '853e8188fcb5a4a933d25c8b0ccd07fb66d9397bb6ee677c0507a2701f266952', @cat_intern_ovf, 'TRANSFER', 0, NULL, 1, 0, 'APPROVED', NULL);
SET @tr_to_3 = LAST_INSERT_ID();
INSERT INTO `transfer_links` (`family_id`, `from_transaction_id`, `to_transaction_id`, `match_method`, `confidence_pct`, `created_by_user_id`)
VALUES (@demo_family_id, @tr_from_3, @tr_to_3, 'AUTO', 100, NULL);
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_lone, NULL, '2026-11-28', '2026-11-28', 'BETALNING MASTERCARD VARDAG', -13900.00, NULL, 1, '076824295e3b06d67b7c53a1fb03f99e426a08680d8203db805783fc309df6a4', @cat_intern_ovf, 'TRANSFER', 0, NULL, 1, 0, 'APPROVED', NULL);
SET @tr_from_4 = LAST_INSERT_ID();
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_mc, NULL, '2026-11-28', '2026-11-28', 'INBETALNING FRÅN LÖNEKONTO', 13900.00, NULL, 1, '625510cc07728cec7835358a04946dce3dfc1d891b237a24eefecc746c279a2b', @cat_intern_ovf, 'TRANSFER', 0, NULL, 1, 0, 'APPROVED', NULL);
SET @tr_to_4 = LAST_INSERT_ID();
INSERT INTO `transfer_links` (`family_id`, `from_transaction_id`, `to_transaction_id`, `match_method`, `confidence_pct`, `created_by_user_id`)
VALUES (@demo_family_id, @tr_from_4, @tr_to_4, 'AUTO', 100, NULL);

-- 8 Transaktioner i granskningskön (december 2026: NEEDS_REVIEW + AI_PENDING + förslag)
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_lone, NULL, '2026-12-18', '2026-12-18', 'ELLEVIO AB ELNÄT DECEMBER', -2410.00, NULL, 1, 'ee0b324f1e35c308887d7b81c62244d1feb2b6302d26c33637bab4f152aa0985', @cat_el, 'AI_PENDING', 0, NULL, 0, 0, 'NEEDS_REVIEW', NULL);
SET @tx_rev_1 = LAST_INSERT_ID();
INSERT INTO `ai_categorization_suggestions` (`family_id`, `bank_transaction_id`, `suggested_category_id`, `confidence_pct`, `reason`, `model_name`, `status`)
VALUES (@demo_family_id, @tx_rev_1, @cat_el, 68, 'Tvetydig leverantör (always_review): kontrollera om fakturan avser permanentbostad eller extra förbrukning.', 'claude-haiku-4.5', 'PENDING');
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_mc, NULL, '2026-12-22', '2026-12-22', 'TRATTORIA BELLINI STOCKHOLM', -895.00, NULL, 1, '84889fc23a7f4a58b2eaaf6cfb95138ea5321fbe4ad26d12813e37fce05c5335', @cat_restaurang, 'AI_PENDING', 0, NULL, 0, 0, 'NEEDS_REVIEW', NULL);
SET @tx_rev_2 = LAST_INSERT_ID();
INSERT INTO `ai_categorization_suggestions` (`family_id`, `bank_transaction_id`, `suggested_category_id`, `confidence_pct`, `reason`, `model_name`, `status`)
VALUES (@demo_family_id, @tx_rev_2, @cat_restaurang, 94, 'Restaurangnamn och kvällsbelopp matchar middag ute.', 'claude-haiku-4.5', 'PENDING');
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_mc, NULL, '2026-12-21', '2026-12-21', 'CLAS OHLSON CITY', -549.00, NULL, 1, 'b1e0c9f4a31d302859876874cefba9876968add573bc97400b54d6abcab27166', @cat_hem_hushall, 'AI_PENDING', 0, NULL, 0, 0, 'NEEDS_REVIEW', NULL);
SET @tx_rev_3 = LAST_INSERT_ID();
INSERT INTO `ai_categorization_suggestions` (`family_id`, `bank_transaction_id`, `suggested_category_id`, `confidence_pct`, `reason`, `model_name`, `status`)
VALUES (@demo_family_id, @tx_rev_3, @cat_hem_hushall, 84, 'Typiskt inköp av hem- och hushållsartiklar.', 'claude-haiku-4.5', 'PENDING');
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_mc, NULL, '2026-12-19', '2026-12-19', 'ESPRESSO HOUSE CENTRALEN', -128.00, NULL, 1, '4cad5169c2e6ac285eb34e048270c2dfd36712b334ab76d368bb967cb8387a36', @cat_kaffe, 'AI_PENDING', 0, NULL, 0, 0, 'NEEDS_REVIEW', NULL);
SET @tx_rev_4 = LAST_INSERT_ID();
INSERT INTO `ai_categorization_suggestions` (`family_id`, `bank_transaction_id`, `suggested_category_id`, `confidence_pct`, `reason`, `model_name`, `status`)
VALUES (@demo_family_id, @tx_rev_4, @cat_kaffe, 92, 'Caféinköp i lågt beloppsspann.', 'claude-haiku-4.5', 'PENDING');
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_mc, NULL, '2026-12-17', '2026-12-17', 'STADIUM OUTLET', -1199.00, NULL, 1, '25137d6c7f98c0b5027764bffa90a3b54598600c5062b71fd2bdbbf7bdb07ede', @cat_klader, 'AI_PENDING', 0, NULL, 0, 0, 'NEEDS_REVIEW', NULL);
SET @tx_rev_5 = LAST_INSERT_ID();
INSERT INTO `ai_categorization_suggestions` (`family_id`, `bank_transaction_id`, `suggested_category_id`, `confidence_pct`, `reason`, `model_name`, `status`)
VALUES (@demo_family_id, @tx_rev_5, @cat_klader, 79, 'Sport- och fritidskläder, kontrollera mot klädbudget.', 'claude-haiku-4.5', 'PENDING');
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_mc, NULL, '2026-12-14', '2026-12-14', 'PREEM LADDSTATION E4', -412.00, NULL, 1, 'c6f6a05902716afcdb40421fcc5bc9e1806a75a921d07137d060dffd36955586', @cat_bransle, 'AI_PENDING', 0, NULL, 0, 0, 'NEEDS_REVIEW', NULL);
SET @tx_rev_6 = LAST_INSERT_ID();
INSERT INTO `ai_categorization_suggestions` (`family_id`, `bank_transaction_id`, `suggested_category_id`, `confidence_pct`, `reason`, `model_name`, `status`)
VALUES (@demo_family_id, @tx_rev_6, @cat_bransle, 88, 'Snabbladdning/drivmedel längs motorväg.', 'claude-haiku-4.5', 'PENDING');
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_mc, NULL, '2026-12-13', '2026-12-13', 'BLOMSTERLANDET', -389.00, NULL, 1, '0f264aa585b980baa57db82a1828234245856871acf7bb5022dc6264c6bca569', @cat_tradgard, 'AI_PENDING', 0, NULL, 0, 0, 'NEEDS_REVIEW', NULL);
SET @tx_rev_7 = LAST_INSERT_ID();
INSERT INTO `ai_categorization_suggestions` (`family_id`, `bank_transaction_id`, `suggested_category_id`, `confidence_pct`, `reason`, `model_name`, `status`)
VALUES (@demo_family_id, @tx_rev_7, @cat_tradgard, 74, 'Växter eller juldekoration — kan även vara Hem & Hushåll.', 'claude-haiku-4.5', 'PENDING');
INSERT INTO `bank_transactions` (`family_id`, `account_id`, `import_batch_id`, `booking_date`, `value_date`, `description_clean`, `amount_sek`, `running_balance_sek`, `intra_day_seq`, `row_hash`, `category_id`, `categorization_source`, `is_extraordinary`, `extraordinary_note`, `is_internal_transfer`, `is_split`, `review_status`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_mc, NULL, '2026-12-10', '2026-12-10', 'SAS ONLINE TJÄNSTERESA', -1640.00, NULL, 1, 'e4d5e7ac2d6d8b10d83ef817908a26064bb5c217ca1b82d6548d1cecc45e7219', @cat_tjansteresa, 'AI_PENDING', 0, NULL, 0, 0, 'NEEDS_REVIEW', NULL);
SET @tx_rev_8 = LAST_INSERT_ID();
INSERT INTO `ai_categorization_suggestions` (`family_id`, `bank_transaction_id`, `suggested_category_id`, `confidence_pct`, `reason`, `model_name`, `status`)
VALUES (@demo_family_id, @tx_rev_8, @cat_tjansteresa, 71, 'Liknar arbetsrelaterat utlägg som ska ersättas av arbetsgivare.', 'claude-haiku-4.5', 'PENDING');

-- -----------------------------------------------------------------------------
-- E. Investeringar: Globala tillgångar (INSERT IGNORE), Family Assets,
--    Transaktioner, Positioner, Prestanda & 2 kompletta 6-sektionsrapporter
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO `global_assets` (`isin`, `ticker`, `yahoo_symbol`, `ft_symbol`, `name`, `asset_type`, `currency`, `exchange`, `is_active`) VALUES
    ('SE0000744195', 'OMXSPI',   '^OMXSPI',      NULL, 'OMX Stockholm PI',              'BENCHMARK', 'SEK', 'NASDAQ_OMX', 1),
    ('SE0015811963', 'INVE-B',   'INVE-B.ST',    NULL, 'Investor B',                    'STOCK',     'SEK', 'NASDAQ_OMX', 1),
    ('SE0017486889', 'ATCO-A',   'ATCO-A.ST',    NULL, 'Atlas Copco A',                 'STOCK',     'SEK', 'NASDAQ_OMX', 1),
    ('SE0012673267', 'EVO',      'EVO.ST',       NULL, 'Evolution',                     'STOCK',     'SEK', 'NASDAQ_OMX', 1),
    ('SE0000115446', 'VOLV-B',   'VOLV-B.ST',    NULL, 'Volvo B',                       'STOCK',     'SEK', 'NASDAQ_OMX', 1),
    ('SE0005188836', 'LF-GLOB',  NULL,           NULL, 'Länsförsäkringar Global Index', 'FUND',      'SEK', 'FUND',       1),
    ('SE0021921269', 'SAAB-B',   'SAAB-B.ST',    NULL, 'Saab B',                        'STOCK',     'SEK', 'NASDAQ_OMX', 1);

SET @ga_omx  = (SELECT `id` FROM `global_assets` WHERE `isin` = 'SE0000744195' LIMIT 1);
SET @ga_inve = (SELECT `id` FROM `global_assets` WHERE `isin` = 'SE0015811963' LIMIT 1);
SET @ga_atco = (SELECT `id` FROM `global_assets` WHERE `isin` = 'SE0017486889' LIMIT 1);
SET @ga_evo  = (SELECT `id` FROM `global_assets` WHERE `isin` = 'SE0012673267' LIMIT 1);
SET @ga_volv = (SELECT `id` FROM `global_assets` WHERE `isin` = 'SE0000115446' LIMIT 1);
SET @ga_lf   = (SELECT `id` FROM `global_assets` WHERE `isin` = 'SE0005188836' LIMIT 1);
SET @ga_saab = (SELECT `id` FROM `global_assets` WHERE `isin` = 'SE0021921269' LIMIT 1);

INSERT IGNORE INTO `fx_rates` (`base_currency`, `quote_currency`, `rate_date`, `rate`, `source`) VALUES
    ('USD', 'SEK', '2026-12-26', 10.620000, 'RIKSBANK_OR_YAHOO'),
    ('EUR', 'SEK', '2026-12-26', 11.380000, 'RIKSBANK_OR_YAHOO');

-- Kurshistorik (52V-spann, 1V/1M-referenser, RSI(14) & OMXSPI) — INSERT IGNORE
INSERT IGNORE INTO `daily_prices` (`global_asset_id`, `price_date`, `close_price`, `currency`, `source`, `rsi_14`, `change_1v_pct`, `change_1m_pct`) VALUES
    (@ga_omx, '2026-01-02', 945.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_omx, '2026-03-31', 972.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_omx, '2026-06-30', 998.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_omx, '2026-09-30', 1018.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_omx, '2026-11-26', 1031.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_omx, '2026-12-18', 1044.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_omx, '2026-12-26', 1052.500000, 'SEK', 'YAHOO', 58.40, 0.81, 2.09),
    (@ga_inve, '2026-01-15', 268.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_inve, '2026-06-15', 292.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_inve, '2026-11-26', 301.500000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_inve, '2026-12-18', 306.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_inve, '2026-12-26', 311.500000, 'SEK', 'YAHOO', 61.20, 1.80, 3.32),
    (@ga_atco, '2026-01-15', 162.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_atco, '2026-06-15', 178.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_atco, '2026-11-26', 184.500000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_atco, '2026-12-18', 188.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_atco, '2026-12-26', 186.400000, 'SEK', 'YAHOO', 52.10, -0.85, 1.03),
    (@ga_evo, '2026-01-15', 1120.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_evo, '2026-06-15', 990.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_evo, '2026-11-26', 928.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_evo, '2026-12-18', 905.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_evo, '2026-12-26', 892.000000, 'SEK', 'YAHOO', 38.70, -1.44, -3.88),
    (@ga_volv, '2026-01-15', 252.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_volv, '2026-06-15', 278.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_volv, '2026-11-26', 281.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_volv, '2026-12-18', 284.500000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_volv, '2026-12-26', 288.000000, 'SEK', 'YAHOO', 59.80, 1.23, 2.49),
    (@ga_lf, '2026-01-15', 96.400000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_lf, '2026-06-15', 102.800000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_lf, '2026-11-26', 109.100000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_lf, '2026-12-18', 111.200000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_lf, '2026-12-26', 112.400000, 'SEK', 'YAHOO', 63.10, 1.08, 3.02),
    (@ga_saab, '2026-01-15', 218.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_saab, '2026-06-15', 249.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_saab, '2026-11-26', 262.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_saab, '2026-12-18', 268.000000, 'SEK', 'YAHOO', NULL, NULL, NULL),
    (@ga_saab, '2026-12-26', 274.500000, 'SEK', 'YAHOO', 64.50, 2.43, 4.77);

-- Sektoruppslag mot globala standardsektorer (family_id IS NULL)
SET @sec_fin  = (SELECT `id` FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Finans & Investmentbolag' LIMIT 1);
SET @sec_ind  = (SELECT `id` FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Industri & Verkstad' LIMIT 1);
SET @sec_tech = (SELECT `id` FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Teknik & Mjukvara' LIMIT 1);
SET @sec_def  = (SELECT `id` FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Försvar & Säkerhet' LIMIT 1);
SET @sec_oth  = (SELECT `id` FROM `sectors` WHERE `family_id` IS NULL AND `name` = 'Övrigt' LIMIT 1);

-- Familjens värdepappersregister (5 ACTIVE + 1 WATCHLIST)
INSERT INTO `family_assets` (`family_id`, `global_asset_id`, `isin`, `ticker`, `name`, `asset_type`, `sector_id`, `currency`, `market_mic`, `country`, `price_symbol`, `is_active`, `status`)
VALUES (@demo_family_id, @ga_inve, 'SE0015811963', 'INVE-B', 'Investor B', 'STOCK', @sec_fin, 'SEK', 'XSTO', 'Sverige', 'INVE-B.ST', 1, 'ACTIVE');
SET @fa_inve = LAST_INSERT_ID();
INSERT INTO `family_assets` (`family_id`, `global_asset_id`, `isin`, `ticker`, `name`, `asset_type`, `sector_id`, `currency`, `market_mic`, `country`, `price_symbol`, `is_active`, `status`)
VALUES (@demo_family_id, @ga_atco, 'SE0017486889', 'ATCO-A', 'Atlas Copco A', 'STOCK', @sec_ind, 'SEK', 'XSTO', 'Sverige', 'ATCO-A.ST', 1, 'ACTIVE');
SET @fa_atco = LAST_INSERT_ID();
INSERT INTO `family_assets` (`family_id`, `global_asset_id`, `isin`, `ticker`, `name`, `asset_type`, `sector_id`, `currency`, `market_mic`, `country`, `price_symbol`, `is_active`, `status`)
VALUES (@demo_family_id, @ga_evo, 'SE0012673267', 'EVO', 'Evolution', 'STOCK', @sec_tech, 'SEK', 'XSTO', 'Sverige', 'EVO.ST', 1, 'ACTIVE');
SET @fa_evo = LAST_INSERT_ID();
INSERT INTO `family_assets` (`family_id`, `global_asset_id`, `isin`, `ticker`, `name`, `asset_type`, `sector_id`, `currency`, `market_mic`, `country`, `price_symbol`, `is_active`, `status`)
VALUES (@demo_family_id, @ga_volv, 'SE0000115446', 'VOLV-B', 'Volvo B', 'STOCK', @sec_ind, 'SEK', 'XSTO', 'Sverige', 'VOLV-B.ST', 1, 'ACTIVE');
SET @fa_volv = LAST_INSERT_ID();
INSERT INTO `family_assets` (`family_id`, `global_asset_id`, `isin`, `ticker`, `name`, `asset_type`, `sector_id`, `currency`, `market_mic`, `country`, `price_symbol`, `is_active`, `status`)
VALUES (@demo_family_id, @ga_lf, 'SE0005188836', 'LF-GLOB', 'Länsförsäkringar Global Index', 'FUND', @sec_oth, 'SEK', 'FUND', 'Sverige', NULL, 1, 'ACTIVE');
SET @fa_lf = LAST_INSERT_ID();
INSERT INTO `family_assets` (`family_id`, `global_asset_id`, `isin`, `ticker`, `name`, `asset_type`, `sector_id`, `currency`, `market_mic`, `country`, `price_symbol`, `is_active`, `status`)
VALUES (@demo_family_id, @ga_saab, 'SE0021921269', 'SAAB-B', 'Saab B', 'STOCK', @sec_def, 'SEK', 'XSTO', 'Sverige', 'SAAB-B.ST', 1, 'WATCHLIST');
SET @fa_saab = LAST_INSERT_ID();

-- Investeringstransaktioner (Familjens ISK, Barnsparande KF & Annas Tjänstepension Avanza)
INSERT INTO `investment_transactions` (`family_id`, `account_id`, `import_batch_id`, `family_asset_id`, `transaction_date`, `settlement_date`, `broker_type_raw`, `canonical_behavior_code`, `quantity`, `price_native`, `amount_native`, `amount_sek`, `fee_sek`, `tax_sek`, `fx_rate`, `currency`, `intra_day_seq`, `row_hash`, `is_quarantined`, `quarantine_reason`, `raw_row_json`) VALUES
    (@demo_family_id, @acc_isk, NULL, NULL, '2026-01-05', '2026-01-05', 'Insättning', 'CASH_DEPOSIT', 0.000000, NULL, 280000.00, 280000.00, 0.00, 0.00, 1.000000, 'SEK', 1, '3a531ab4441a816b734f304afa3e329a08993ca41a13f133b3ead3ccaf6e074e', 0, NULL, NULL),
    (@demo_family_id, @acc_isk, NULL, @fa_inve, '2026-01-12', '2026-01-12', 'Köp', 'BUY', 300.000000, 268.000000, -80449.00, -80449.00, 49.00, 0.00, 1.000000, 'SEK', 1, 'd9fb3a7890b46444c97dc66f02322fc59614384075f4a2a18680023a1e9332d4', 0, NULL, NULL),
    (@demo_family_id, @acc_isk, NULL, @fa_atco, '2026-01-15', '2026-01-15', 'Köp', 'BUY', 400.000000, 162.000000, -64849.00, -64849.00, 49.00, 0.00, 1.000000, 'SEK', 1, '4927306c7ef3c53f248ad679cc1d2ca65b237c34737fcfc4a22c08ef923b394e', 0, NULL, NULL),
    (@demo_family_id, @acc_isk, NULL, @fa_evo, '2026-02-04', '2026-02-04', 'Köp', 'BUY', 50.000000, 1080.000000, -54049.00, -54049.00, 49.00, 0.00, 1.000000, 'SEK', 1, 'ae2cd3198d00340086fbc3401d34ceb42fdec6760a0901567f714957643958f0', 0, NULL, NULL),
    (@demo_family_id, @acc_isk, NULL, @fa_volv, '2026-02-18', '2026-02-18', 'Köp', 'BUY', 200.000000, 254.000000, -50849.00, -50849.00, 49.00, 0.00, 1.000000, 'SEK', 1, '312fb2fa94e2ea971cec4394692fa1c2305b66fd0611a8d3a13cf79f2971ae63', 0, NULL, NULL),
    (@demo_family_id, @acc_isk, NULL, @fa_inve, '2026-05-08', '2026-05-08', 'Utdelning', 'DIVIDEND', 300.000000, 3.650000, 1095.00, 1095.00, 0.00, 0.00, 1.000000, 'SEK', 1, 'adc73d89cdcc2519b6ef5f7a23536045bab54e152066ec391c2891a36e879ed1', 0, NULL, NULL),
    (@demo_family_id, @acc_isk, NULL, @fa_atco, '2026-05-12', '2026-05-12', 'Utdelning', 'DIVIDEND', 400.000000, 1.500000, 600.00, 600.00, 0.00, 0.00, 1.000000, 'SEK', 1, 'a9db29c65c8792402f465613902948d479feaa36a4994ddb0dccdd77f67a3c03', 0, NULL, NULL),
    (@demo_family_id, @acc_isk, NULL, @fa_volv, '2026-04-06', '2026-04-06', 'Utdelning', 'DIVIDEND', 200.000000, 18.500000, 3700.00, 3700.00, 0.00, 0.00, 1.000000, 'SEK', 1, 'd4aeb8c0b7ea814618ae8869dd829c055347330a515cd7476bc1244301ce445d', 0, NULL, NULL),
    (@demo_family_id, @acc_isk, NULL, @fa_evo, '2026-05-15', '2026-05-15', 'Utdelning', 'DIVIDEND', 50.000000, 30.200000, 1510.00, 1510.00, 0.00, 0.00, 1.000000, 'SEK', 1, 'f0f6d918a3ccedde013b7a7179b298f47160aad035015e7b399d3ff869782321', 0, NULL, NULL),
    (@demo_family_id, @acc_barn_kf, NULL, NULL, '2026-01-05', '2026-01-05', 'Insättning', 'CASH_DEPOSIT', 0.000000, NULL, 120000.00, 120000.00, 0.00, 0.00, 1.000000, 'SEK', 1, '153e401434f4a26543a46c1959c6e693c4e9444bbd1ebe666bc5f04cc4a29c56', 0, NULL, NULL),
    (@demo_family_id, @acc_barn_kf, NULL, @fa_lf, '2026-01-10', '2026-01-10', 'Köp', 'BUY', 1000.000000, 96.400000, -96400.00, -96400.00, 0.00, 0.00, 1.000000, 'SEK', 1, '1a07476a65aca90430c04b68af93fd825a335c7d65205b8dbcc62da3211ce897', 0, NULL, NULL),
    (@demo_family_id, @acc_barn_kf, NULL, @fa_lf, '2026-07-10', '2026-07-10', 'Köp', 'BUY', 200.000000, 103.500000, -20700.00, -20700.00, 0.00, 0.00, 1.000000, 'SEK', 1, '86a33baa34b79fee7eb89ce529610f588e443a1e6128f4c32ac77a5c706278d2', 0, NULL, NULL),
    (@demo_family_id, @acc_p_anna_avz, NULL, NULL, '2026-01-08', '2026-01-08', 'Insättning', 'CASH_DEPOSIT', 0.000000, NULL, 240000.00, 240000.00, 0.00, 0.00, 1.000000, 'SEK', 1, '1579e054f15bb60edc4a89dd751d054446aed6f449422eeed5a948fc81dad86a', 0, NULL, NULL),
    (@demo_family_id, @acc_p_anna_avz, NULL, @fa_lf, '2026-01-14', '2026-01-14', 'Köp', 'BUY', 1400.000000, 96.400000, -134960.00, -134960.00, 0.00, 0.00, 1.000000, 'SEK', 1, '1f552b8ee2cdd1206daa3d262dc1516b0b29f30b83c29e4f3b561dab5cca3d0d', 0, NULL, NULL),
    (@demo_family_id, @acc_p_anna_avz, NULL, @fa_inve, '2026-01-14', '2026-01-14', 'Köp', 'BUY', 350.000000, 268.000000, -93849.00, -93849.00, 49.00, 0.00, 1.000000, 'SEK', 1, '7b1c93d629695a0c6b7f6b77e08f0e4cab019dd880ffef6e8a00e0acec50ee31', 0, NULL, NULL);

-- Positionssnapshots (2026-12-26)
INSERT INTO `position_snapshots` (`family_id`, `account_id`, `family_asset_id`, `snapshot_date`, `quantity`, `avg_cost_sek`, `market_price_native`, `fx_rate`, `market_value_sek`, `unrealized_pnl_sek`, `import_batch_id`) VALUES
    (@demo_family_id, @acc_isk,        @fa_inve, '2026-12-26',  300.000000,  268.163333, 311.500000, 1.000000,  93450.00,  13001.00, NULL),
    (@demo_family_id, @acc_isk,        @fa_atco, '2026-12-26',  400.000000,  162.122500, 186.400000, 1.000000,  74560.00,   9711.00, NULL),
    (@demo_family_id, @acc_isk,        @fa_evo,  '2026-12-26',   50.000000, 1080.980000, 892.000000, 1.000000,  44600.00,  -9449.00, NULL),
    (@demo_family_id, @acc_isk,        @fa_volv, '2026-12-26',  200.000000,  254.245000, 288.000000, 1.000000,  57600.00,   6751.00, NULL),
    (@demo_family_id, @acc_barn_kf,    @fa_lf,   '2026-12-26', 1200.000000,   97.583333, 112.400000, 1.000000, 134880.00,  17780.00, NULL),
    (@demo_family_id, @acc_p_anna_avz, @fa_lf,   '2026-12-26', 1400.000000,   96.400000, 112.400000, 1.000000, 157360.00,  22400.00, NULL),
    (@demo_family_id, @acc_p_anna_avz, @fa_inve, '2026-12-26',  350.000000,  268.140000, 311.500000, 1.000000, 109025.00,  15176.00, NULL);

-- Aggregerade prestandasnapshots (Familjens portfölj vs. OMXSPI)
INSERT INTO `investment_performance_snapshots` (`family_id`, `account_id`, `snapshot_date`, `total_market_value_sek`, `total_cost_basis_sek`, `net_deposits_sek`, `realized_pnl_sek`, `unrealized_pnl_sek`, `dividends_sek`, `fees_sek`, `taxes_sek`, `twr_index`) VALUES
    (@demo_family_id, NULL, '2026-01-31', 372000.00, 372000.00, 400000.00, 0.00, 0.00, 0.00, 196.00, 0.00, 100.000000),
    (@demo_family_id, NULL, '2026-02-28', 378500.00, 372000.00, 400000.00, 0.00, 6500.00, 0.00, 196.00, 0.00, 101.800000),
    (@demo_family_id, NULL, '2026-03-31', 383900.00, 372000.00, 400000.00, 0.00, 11900.00, 0.00, 196.00, 0.00, 103.200000),
    (@demo_family_id, NULL, '2026-04-30', 381600.00, 372000.00, 400000.00, 0.00, 9600.00, 3700.00, 196.00, 0.00, 102.600000),
    (@demo_family_id, NULL, '2026-05-31', 391000.00, 372000.00, 400000.00, 0.00, 19000.00, 6905.00, 196.00, 0.00, 105.100000),
    (@demo_family_id, NULL, '2026-06-30', 396000.00, 372000.00, 400000.00, 0.00, 24000.00, 6905.00, 196.00, 0.00, 106.400000),
    (@demo_family_id, NULL, '2026-07-31', 422000.00, 392700.00, 400000.00, 0.00, 29300.00, 6905.00, 196.00, 0.00, 107.900000),
    (@demo_family_id, NULL, '2026-08-31', 417500.00, 392700.00, 400000.00, 0.00, 24800.00, 6905.00, 196.00, 0.00, 106.800000),
    (@demo_family_id, NULL, '2026-09-30', 424000.00, 392700.00, 400000.00, 0.00, 31300.00, 6905.00, 196.00, 0.00, 108.500000),
    (@demo_family_id, NULL, '2026-10-31', 428800.00, 392700.00, 400000.00, 0.00, 36100.00, 6905.00, 196.00, 0.00, 109.700000),
    (@demo_family_id, NULL, '2026-11-30', 434500.00, 392700.00, 400000.00, 0.00, 41800.00, 6905.00, 196.00, 0.00, 111.100000),
    (@demo_family_id, NULL, '2026-12-26', 444999.00, 392700.00, 400000.00, 0.00, 52299.00, 6905.00, 196.00, 0.00, 112.600000);

-- 2 kompletta 6-sektions kvartalsrapportanalyser (tänder värderingsmätaren direkt)
INSERT INTO `reports` (`family_id`, `family_asset_id`, `report_year`, `report_quarter`, `ai_analysis_json`, `valuation_currency`, `neg_min`, `neg_max`, `neutral_min`, `neutral_max`, `pos_min`, `pos_max`, `generated_analysis_pdf_path`, `uploaded_by_user_id`) VALUES
    (@demo_family_id, @fa_inve, 2026, 'Q3', '{"1_sektor_och_bolagstyp":"Investor AB är ett svenskt substansdrivet investmentbolag (Finans & Investmentbolag) med långsiktiga kärninnehav i nordiska kvalitetsbolag som Atlas Copco, ABB och AstraZeneca samt helägda dotterbolag via Patricia Industries.","2_radata_och_finansiella_nyckeltal":{"standardnyckeltal":{"omsattning":{"aktuellt_kvartal":"17 950","foregaende_ar":"16 820","forandring_yoy":"+6,7 %","enhet":"Mkr (Patricia Ind.)"},"rorelseresultat_ebit":{"aktuellt_kvartal":"4 620","foregaende_ar":"4 290","forandring_yoy":"+7,7 %","enhet":"Mkr"},"ebitda":{"aktuellt_kvartal":"5 410","foregaende_ar":"5 010","forandring_yoy":"+8,0 %","enhet":"Mkr"},"arets_resultat":{"aktuellt_kvartal":"28 400","foregaende_ar":"22 100","forandring_yoy":"+28,5 %","enhet":"Mkr"},"fritt_kassaflode":{"aktuellt_kvartal":"3 980","foregaende_ar":"3 620","forandring_yoy":"+9,9 %","enhet":"Mkr"}},"branschspecifika_nyckeltal":[{"namn":"Justerat substansvärde/aktie","aktuellt_kvartal":"338 kr","foregaende_ar":"305 kr","forandring_yoy":"+10,8 %","enhet":"SEK/aktie"},{"namn":"Substansrabatt","aktuellt_kvartal":"7,8 %","foregaende_ar":"11,2 %","forandring_yoy":"-3,4 pp","enhet":"%"},{"namn":"Skuldsättningsgrad","aktuellt_kvartal":"1,4 %","foregaende_ar":"1,8 %","forandring_yoy":"-0,4 pp","enhet":"%"}],"nettoskuld":"Nettoskuld ca 14 200 Mkr vilket motsvarar en mycket konservativ skuldsättningsgrad om 1,4 %.","utestaende_aktier":"3 062 miljoner aktier efter utspädning."},"3_sekventiell_analys":"Jämfört med Q2 2026 fortsatte justerat substansvärde uppåt drivet av starka rapporter i verkstadsinnehaven och stabil organisk tillväxt i Mölnlycke. Substansrabatten har minskat något men ger fortfarande en viss säkerhetsmarginal.","4_risker_och_mojligheter":{"risker":["Valutamotvind vid starkare krona mot USD och EUR.","Konjunkturkänslighet i noterade verkstadsinnehav."],"mojligheter":["Fortsatt lönsam tillväxt och tilläggsförvärv i Patricia Industries.","Stark balansräkning möjliggör opportunistiska investeringar och växande utdelning."]},"5_fundamentalt_varderingsresonemang":"Historiskt har Investor B handlats kring 5–15 % rabatt mot justerat substansvärde. Med ett uppskattat substansvärde på 338 kr ger aktuell kurs kring 311,50 kr en balanserad och attraktiv långsiktig risk/reward.","6_teoretiska_varderingsscenarier":{"negativ_bedomning":{"motiverad_aktiekurs_spann":"250–285 kr","multipel":"15–25 % rabatt","motivering":"Svagare börsklimat och ökad substansrabatt pressar kursen."},"neutral_bedomning":{"motiverad_aktiekurs_spann":"285–330 kr","multipel":"5–15 % rabatt","motivering":"Normaliserad substansrabatt i takt med historiskt snitt."},"positiv_bedomning":{"motiverad_aktiekurs_spann":"330–375 kr","multipel":"0–10 % premie","motivering":"Stark substansvärdestillväxt och värdesynliggörande i onoterade innehav."},"sammanfattning":"Kärninnehav i familjeportföljen med låg finansiell risk och jämn utdelningstillväxt."}}', 'SEK', 250.0000, 285.0000, 285.0000, 330.0000, 330.0000, 375.0000, NULL, @anna_id),
    (@demo_family_id, @fa_atco, 2026, 'Q3', '{"1_sektor_och_bolagstyp":"Atlas Copco A är ett globalt industri- och verkstadsbolag (Industri & Verkstad) med marknadsledande positioner inom kompressorteknik, vakuumteknik, industriteknik och energiteknik. Hög andel serviceintäkter ger stabila marginaler.","2_radata_och_finansiella_nyckeltal":{"standardnyckeltal":{"omsattning":{"aktuellt_kvartal":"44 820","foregaende_ar":"43 100","forandring_yoy":"+4,0 %","enhet":"Mkr"},"rorelseresultat_ebit":{"aktuellt_kvartal":"9 770","foregaende_ar":"9 390","forandring_yoy":"+4,0 %","enhet":"Mkr"},"ebitda":{"aktuellt_kvartal":"11 540","foregaende_ar":"11 080","forandring_yoy":"+4,2 %","enhet":"Mkr"},"arets_resultat":{"aktuellt_kvartal":"7 290","foregaende_ar":"6 940","forandring_yoy":"+5,0 %","enhet":"Mkr"},"fritt_kassaflode":{"aktuellt_kvartal":"7 850","foregaende_ar":"7 120","forandring_yoy":"+10,3 %","enhet":"Mkr"}},"branschspecifika_nyckeltal":[{"namn":"Orderingång","aktuellt_kvartal":"45 600 Mkr","foregaende_ar":"42 800 Mkr","forandring_yoy":"+6,5 %","enhet":"Mkr"},{"namn":"Book-to-Bill","aktuellt_kvartal":"1,02x","foregaende_ar":"0,99x","forandring_yoy":"+0,03x","enhet":"kvot"},{"namn":"Justerad rörelsemarginal","aktuellt_kvartal":"21,8 %","foregaende_ar":"21,8 %","forandring_yoy":"0,0 pp","enhet":"%"}],"nettoskuld":"Nettoskuld 21 400 Mkr (0,47x EBITDA), mycket stark balansräkning.","utestaende_aktier":"4 872 miljoner aktier."},"3_sekventiell_analys":"Orderingången vände svagt upp mot Q2 2026 tack vare återhämtning inom vakuumteknik och stark serviceefterfrågan. Kassaflödeskonverteringen överträffade föregående kvartal.","4_risker_och_mojligheter":{"risker":["Avvaktande investeringscykel inom halvledarindustrin.","Geopolitisk osäkerhet och tullar kan påverka leveranskedjor."],"mojligheter":["Accelererande AI- och datacenterinvesteringar driver kompressor- och vakuumbehov.","Fortsatt tillväxt i återkommande serviceavtal."]},"5_fundamentalt_varderingsresonemang":"Atlas Copco motiverar historiskt en kvalitetsmultipel på P/E 25–30x tack vare avkastning på sysselsatt kapital över 28 % och stark kassagenerering.","6_teoretiska_varderingsscenarier":{"negativ_bedomning":{"motiverad_aktiekurs_spann":"145–170 kr","multipel":"EV/EBIT 18–21x","motivering":"Förlängd industrinedgång dämpar volymer och multipel."},"neutral_bedomning":{"motiverad_aktiekurs_spann":"170–200 kr","multipel":"EV/EBIT 21–24x","motivering":"Stabil tillväxt och bibehållna marginaler nära historiskt snitt."},"positiv_bedomning":{"motiverad_aktiekurs_spann":"200–225 kr","multipel":"EV/EBIT 24–27x","motivering":"Kraftig uppväxling i Vakuumteknik och accelererande orderingång."},"sammanfattning":"Handlas mitt i Neutral värderingszon kring 186,40 kr med god marginalkvalitet."}}', 'SEK', 145.0000, 170.0000, 170.0000, 200.0000, 200.0000, 225.0000, NULL, @anna_id);

-- -----------------------------------------------------------------------------
-- F. Nyheter, Fredags-veckobrev, AI-baskontext & AI-kostnadsgraf
-- -----------------------------------------------------------------------------
INSERT INTO `news_search_sources` (`family_id`, `family_asset_id`, `source_type`, `label`, `value_url_or_topic`, `is_active`) VALUES
    (@demo_family_id, NULL, 'MACRO_TOPIC', 'Riksbanken & styrränta', 'Riksbanken styrränta penningpolitik Sverige 2026', 1),
    (@demo_family_id, NULL, 'MACRO_TOPIC', 'SEK-kurs & inflation',   'Svensk krona USD EUR KPIF inflation', 1),
    (@demo_family_id, NULL, 'MACRO_TOPIC', 'Stockholmsbörsen',       'OMXSPI börsutveckling rapporter verkstad', 1);

INSERT INTO `asset_news` (`family_id`, `url_hash`, `source_url`, `headline`, `news_summary`, `impact_analysis`, `overall_sentiment`, `published_at`)
VALUES (@demo_family_id, '86107d85c6a538cdb6d8a4f774ba05b70c848cadc07b1cc0d49139a1a0ce8ff9', 'https://demo.example.com/news/inve-patricia-q4', 'Patricia Industries genomför tilläggsförvärv inom medicinteknik', 'Investors onoterade innehavsbolag fortsätter expandera i Nordamerika genom ett strategiskt bolagsköp finansierat med befintlig kassa.', 'Stärker långsiktig vinsttillväxt i den onoterade portföljen utan att öka skuldsättningen nämnvärt.', 'POSITIVE', '2026-12-23 08:30:00');
SET @n1 = LAST_INSERT_ID();
INSERT INTO `asset_news_links` (`family_id`, `news_id`, `family_asset_id`, `matched_entity_or_term`, `asset_impact_sentiment`, `asset_impact_note`)
VALUES (@demo_family_id, @n1, @fa_inve, 'Investor B', 'POSITIVE', 'Värdeskapande allokering i kärninnehav.');
INSERT INTO `asset_news` (`family_id`, `url_hash`, `source_url`, `headline`, `news_summary`, `impact_analysis`, `overall_sentiment`, `published_at`)
VALUES (@demo_family_id, 'e8a69c60ff033a1989c243a6d4df67918f55b6d2d8e77374c29e7bb535ad4943', 'https://demo.example.com/news/atco-vakuum-order', 'Atlas Copco vinner större serviceavtal inom halvledarsektorn', 'Bolaget meddelar ett flerårigt serviceavtal i Europa som stärker återkommande intäkter inom Vakuumteknik.', 'Målsätter högre andel stabila serviceintäkter men begränsad kortsiktig påverkan på helåret 2026.', 'POSITIVE', '2026-12-21 10:15:00');
SET @n2 = LAST_INSERT_ID();
INSERT INTO `asset_news_links` (`family_id`, `news_id`, `family_asset_id`, `matched_entity_or_term`, `asset_impact_sentiment`, `asset_impact_note`)
VALUES (@demo_family_id, @n2, @fa_atco, 'Atlas Copco A', 'POSITIVE', 'Positivt stöd för orderingång och marginalstabilitet.');
INSERT INTO `asset_news` (`family_id`, `url_hash`, `source_url`, `headline`, `news_summary`, `impact_analysis`, `overall_sentiment`, `published_at`)
VALUES (@demo_family_id, 'fb59d22ffd5f2ba645bc512c884229fd414203fd2cb69aab7d26b8870685d48f', 'https://demo.example.com/news/evo-reglering-eu', 'Evolution möter ökade compliance-krav på europeisk marknad', 'Nya riktlinjer från tillsynsmyndigheter kan innebära högre kostnader för regelefterlevnad under 2027.', 'Kortsiktig osäkerhet och något högre kostnadsbas tynger sentimentet trots fortsatt starkt kassaflöde.', 'NEGATIVE', '2026-12-20 14:40:00');
SET @n3 = LAST_INSERT_ID();
INSERT INTO `asset_news_links` (`family_id`, `news_id`, `family_asset_id`, `matched_entity_or_term`, `asset_impact_sentiment`, `asset_impact_note`)
VALUES (@demo_family_id, @n3, @fa_evo, 'Evolution', 'NEGATIVE', 'Ökar regulatorisk riskpremie i aktien.');
INSERT INTO `asset_news` (`family_id`, `url_hash`, `source_url`, `headline`, `news_summary`, `impact_analysis`, `overall_sentiment`, `published_at`)
VALUES (@demo_family_id, 'bb17c5c9173527329ff92bc371ae746c0c0ba4478d3a9a18f32db11c1a5dad46', 'https://demo.example.com/news/volv-ellastbilar', 'Volvo Lastvagnar ser stabil orderingång för elektriska fordon', 'Leveranserna av eldrivna tunga lastbilar i Europa följer prognos inför årsskiftet 2026/2027.', 'Bekräftar Volvos ledande marknadsposition utan stora avvikelser från marknadens förväntningar.', 'NEUTRAL', '2026-12-19 09:05:00');
SET @n4 = LAST_INSERT_ID();
INSERT INTO `asset_news_links` (`family_id`, `news_id`, `family_asset_id`, `matched_entity_or_term`, `asset_impact_sentiment`, `asset_impact_note`)
VALUES (@demo_family_id, @n4, @fa_volv, 'Volvo B', 'NEUTRAL', 'I linje med tidigare guidning.');
INSERT INTO `asset_news` (`family_id`, `url_hash`, `source_url`, `headline`, `news_summary`, `impact_analysis`, `overall_sentiment`, `published_at`)
VALUES (@demo_family_id, '9e5d3dad17637fc8d6f887616cf6602d6ec70dd81b241b91be15de6b2b916747', 'https://demo.example.com/news/saab-forsvarsorder', 'Saab tar försvarsorder värd 1,8 Mdr kr från nordisk kund', 'Beställningen avser avancerade sensorsystem med leveransperiod 2027–2029.', 'Ytterligare påfyllnad i en redan rekordhög orderbok stärker visibiliteten för kommande år.', 'POSITIVE', '2026-12-18 11:20:00');
SET @n5 = LAST_INSERT_ID();
INSERT INTO `asset_news_links` (`family_id`, `news_id`, `family_asset_id`, `matched_entity_or_term`, `asset_impact_sentiment`, `asset_impact_note`)
VALUES (@demo_family_id, @n5, @fa_saab, 'Saab B', 'POSITIVE', 'Stärker bevakningscaset inför ev. köp.');
INSERT INTO `asset_news` (`family_id`, `url_hash`, `source_url`, `headline`, `news_summary`, `impact_analysis`, `overall_sentiment`, `published_at`)
VALUES (@demo_family_id, 'a86d8dfdca40e47eab388761ac4fe23df19885e5b2bb8d11dac0646af3f53c9b', 'https://demo.example.com/news/atco-valuta-q4', 'Starkare krona kan ge mindre valutamotvind för exportbolag', 'Kronförstärkningen mot USD under december skapar en viss omräkningseffekt för svenska industribolag.', 'Kan dämpa redovisad omsättningstillväxt i SEK något under Q4 utan att ändra underliggande efterfrågan.', 'NEUTRAL', '2026-12-16 15:00:00');
SET @n6 = LAST_INSERT_ID();
INSERT INTO `asset_news_links` (`family_id`, `news_id`, `family_asset_id`, `matched_entity_or_term`, `asset_impact_sentiment`, `asset_impact_note`)
VALUES (@demo_family_id, @n6, @fa_atco, 'Atlas Copco A', 'NEUTRAL', 'Måttlig omräkningseffekt i Q4.');
INSERT INTO `asset_news` (`family_id`, `url_hash`, `source_url`, `headline`, `news_summary`, `impact_analysis`, `overall_sentiment`, `published_at`)
VALUES (@demo_family_id, 'bee95eed83ebd3caf2a254ac55728a0d397932c4c81c8eb6edee4102a4efbec3', 'https://demo.example.com/news/makro-riksbanken', 'Riksbanken lämnar styrräntan oförändrad vid decembermötet', 'Direktionen bedömer att inflationstrycket är stabilt nära målet och signalerar fortsatt försiktig penningpolitik under 2027.', 'Stödjer stabila bolåneräntor för hushållen och en lugnare räntemiljö för aktiemarknaden.', 'POSITIVE', '2026-12-19 09:30:00');
SET @n7 = LAST_INSERT_ID();
INSERT INTO `asset_news_links` (`family_id`, `news_id`, `family_asset_id`, `matched_entity_or_term`, `asset_impact_sentiment`, `asset_impact_note`)
VALUES (@demo_family_id, @n7, NULL, 'Riksbanken', 'POSITIVE', 'Positivt för bolånekostnad och riskaptit.');
INSERT INTO `asset_news` (`family_id`, `url_hash`, `source_url`, `headline`, `news_summary`, `impact_analysis`, `overall_sentiment`, `published_at`)
VALUES (@demo_family_id, '05c2064dde2cc12af28c8d528af847fff3c782243ab3cbeca635aa7b64a9c734', 'https://demo.example.com/news/makro-omxspi', 'Stockholmsbörsen avslutar året nära årshögsta', 'Bred uppgång bland storbolagen lyfter OMXSPI under december trots låg julhandel.', 'Ger medvind åt familjens ISK och globala indexinnehav vid årsskiftet.', 'NEUTRAL', '2026-12-22 17:35:00');
SET @n8 = LAST_INSERT_ID();
INSERT INTO `asset_news_links` (`family_id`, `news_id`, `family_asset_id`, `matched_entity_or_term`, `asset_impact_sentiment`, `asset_impact_note`)
VALUES (@demo_family_id, @n8, NULL, 'OMXSPI', 'NEUTRAL', 'Normal säsongsbetonad avslutning.');

-- 2 färdiga fredags-veckobrev (2026-W51 & 2026-W52) + 1 ON_DEMAND-analys
INSERT INTO `weekly_newsletters` (`family_id`, `year_week`, `newsletter_date`, `macro_summary`, `macro_sentiment`, `asset_cards_json`, `html_body`, `sent_at`) VALUES
    (@demo_family_id, '2026-W51', '2026-12-18', 'Riksbanken höll styrräntan oförändrad vilket gav en stabil räntebild inför 2027. Verkstadsbolagen visade fortsatt god motståndskraft medan kronan stärktes marginellt mot USD.', 'NEUTRAL',
     CONCAT('{"portfolio_return_1w":0.8,"omxspi_return_1w":0.5,"macro_sentiment":"NEUTRAL","portfolio_summary":{"as_of_date":"2026-12-18","total_value_sek":628000,"portfolio_return_1w":0.8,"portfolio_return_1m":1.9,"omxspi_return_1w":0.5,"omxspi_return_1m":1.4},"cards":[',
       '{"asset_id":', @fa_inve, ',"name":"Investor B","ticker":"INVE-B","asset_type":"STOCK","current_price":306.0,"currency":"SEK","change_1w_pct":0.9,"change_1m_pct":2.1,"rsi_14":59.0,"sentiment":"NEUTRAL","signal_label":"Behåll","signal_arrow":"→","valuation":{"negMin":250,"negMax":285,"neuMax":330,"posMax":375,"currency":"SEK"},"range_52w":{"low":265,"high":318},"valuation_basis":"Q3 2026","quiet_week_carry_forward":true,"conclusion":"Lugn nyhetsvecka med oförändrad långsiktig tes i Neutral zon."},',
       '{"asset_id":', @fa_atco, ',"name":"Atlas Copco A","ticker":"ATCO-A","asset_type":"STOCK","current_price":188.0,"currency":"SEK","change_1w_pct":1.1,"change_1m_pct":1.8,"rsi_14":54.2,"sentiment":"NEUTRAL","signal_label":"Behåll","signal_arrow":"→","valuation":{"negMin":145,"negMax":170,"neuMax":200,"posMax":225,"currency":"SEK"},"range_52w":{"low":158,"high":196},"valuation_basis":"Q3 2026","quiet_week_carry_forward":false,"conclusion":"Mindre valutamotvind i Q4 men stabil serviceefterfrågan."}',
     ']}'),
     '<div style="font-family:sans-serif;max-width:600px;margin:0 auto;color:#0F172A;"><h2 style="color:#0F766E;">Veckobrev 2026-W51 — Familjen Demo</h2><p>Riksbanken lämnade styrräntan oförändrad. Investor B och Atlas Copco A handlas båda stabilt i Neutral värderingszon.</p></div>',
     '2026-12-18 16:00:00'),
    (@demo_family_id, '2026-W52', '2026-12-25', 'Årets sista vecka präglades av positivt nyhetsflöde för Investor B (tilläggsförvärv i Patricia Industries) och Atlas Copco A (serviceavtal i Europa), medan Evolution tyngdes av regulatoriska krav.', 'POSITIVE',
     CONCAT('{"portfolio_return_1w":1.2,"omxspi_return_1w":0.7,"macro_sentiment":"POSITIVE","portfolio_summary":{"as_of_date":"2026-12-25","total_value_sek":642500,"portfolio_return_1w":1.2,"portfolio_return_1m":2.4,"omxspi_return_1w":0.7,"omxspi_return_1m":1.8},"cards":[',
       '{"asset_id":', @fa_inve, ',"name":"Investor B","ticker":"INVE-B","asset_type":"STOCK","current_price":311.5,"currency":"SEK","change_1w_pct":1.8,"change_1m_pct":3.3,"rsi_14":61.2,"sentiment":"POSITIVE","signal_label":"Öka / Kärninnehav","signal_arrow":"↑","valuation":{"negMin":250,"negMax":285,"neuMax":330,"posMax":375,"currency":"SEK"},"range_52w":{"low":265,"high":318},"valuation_basis":"Q3 2026","quiet_week_carry_forward":false,"conclusion":"Tilläggsförvärvet inom medicinteknik stärker Patricia Industries utan att belasta balansräkningen."},',
       '{"asset_id":', @fa_atco, ',"name":"Atlas Copco A","ticker":"ATCO-A","asset_type":"STOCK","current_price":186.4,"currency":"SEK","change_1w_pct":-0.9,"change_1m_pct":1.0,"rsi_14":52.1,"sentiment":"POSITIVE","signal_label":"Behåll","signal_arrow":"→","valuation":{"negMin":145,"negMax":170,"neuMax":200,"posMax":225,"currency":"SEK"},"range_52w":{"low":158,"high":196},"valuation_basis":"Q3 2026","quiet_week_carry_forward":false,"conclusion":"Nytt europeiskt serviceavtal stärker den återkommande intäktsbasen."},',
       '{"asset_id":', @fa_evo,  ',"name":"Evolution","ticker":"EVO","asset_type":"STOCK","current_price":892.0,"currency":"SEK","change_1w_pct":-1.4,"change_1m_pct":-3.9,"rsi_14":38.7,"sentiment":"NEGATIVE","signal_label":"Bevaka noga","signal_arrow":"↓","valuation":null,"range_52w":{"low":875,"high":1140},"valuation_basis":"Nyhetsläge","quiet_week_carry_forward":false,"conclusion":"Regulatoriska rubriker pressar sentimentet; avvakta nästa kvartalsrapport före ev. ökning."}',
     ']}'),
     '<div style="font-family:sans-serif;max-width:600px;margin:0 auto;color:#0F172A;"><h2 style="color:#0F766E;">Veckobrev 2026-W52 — Familjen Demo</h2><p>Fortsatt starkt nyhetsläge för Investor B och Atlas Copco A inför 2027. Evolution bevakas noga efter regulatoriska uppdateringar.</p></div>',
     '2026-12-25 16:00:00');

INSERT INTO `asset_analyses` (`family_id`, `family_asset_id`, `analysis_date`, `source`, `card_json`, `created_by_user_id`) VALUES
    (@demo_family_id, @fa_inve, '2026-12-24 11:00:00', 'ON_DEMAND',
     CONCAT('{"asset_id":', @fa_inve, ',"name":"Investor B","ticker":"INVE-B","sentiment":"POSITIVE","signal_label":"Öka / Kärninnehav","signal_arrow":"↑","conclusion":"Kvalitetsbolag med låg skuldsättningsgrad (1,4 %) och substansrabatt kring 7,8 %. Patricia Industries förvärv adderar långsiktig intjäning."}'),
     @anna_id);

-- Inställningar & familjens AI-baskontext (används i AI-Chatt)
INSERT INTO `family_newsletter_settings` (`family_id`, `news_sweep_enabled`, `newsletter_enabled`, `recipient_mode`, `recipient_user_ids_json`, `ai_base_context`, `updated_by_user_id`)
VALUES (
    @demo_family_id, 0, 0, 'ALL_ACTIVE', '[]',
    'Familjen Demo har som mål att spara 20 % av nettoinkomsten, behålla minst 150 000 kr i likvid buffert och investera långsiktigt i nordiska kvalitetsbolag och globala indexfonder.',
    @anna_id
);

-- 15 syntetiska AI-kostnadsloggar (2026-07 till 2026-12, inkl. SYSTEM_CRON)
INSERT INTO `ai_usage_logs` (`family_id`, `user_id`, `workflow_type`, `model_name`, `model_mode`, `tokens_in`, `tokens_out`, `cost_usd`, `cost_sek`, `fx_usd_sek`, `latency_ms`, `status`, `error_code`, `created_at`) VALUES
    (@demo_family_id, @anna_id, 'CATEGORIZE_BATCH', 'claude-haiku-4.5', 'fast', 4200, 980, 0.012500, 0.13, 10.620000, 1450, 'SUCCESS', NULL, '2026-07-12 09:15:00'),
    (@demo_family_id, @erik_id, 'FINANCE_CHAT', 'claude-sonnet-4.5', 'standard', 6100, 1450, 0.048000, 0.51, 10.620000, 1450, 'SUCCESS', NULL, '2026-07-24 19:40:00'),
    (@demo_family_id, @anna_id, 'CATEGORIZE_BATCH', 'claude-haiku-4.5', 'fast', 4500, 1020, 0.013800, 0.15, 10.620000, 1450, 'SUCCESS', NULL, '2026-08-10 08:20:00'),
    (@demo_family_id, NULL, 'DAILY_NEWS_SWEEP', 'perplexity-sonar', 'standard', 5200, 1900, 0.062000, 0.66, 10.620000, 1450, 'SUCCESS', NULL, '2026-08-22 06:30:00'),
    (@demo_family_id, @anna_id, 'FINANCE_CHAT', 'claude-sonnet-4.5', 'standard', 7400, 1820, 0.059000, 0.63, 10.620000, 1450, 'SUCCESS', NULL, '2026-09-09 20:10:00'),
    (@demo_family_id, NULL, 'WEEKLY_NEWSLETTER', 'claude-sonnet-4.5', 'deep', 9800, 3200, 0.115000, 1.22, 10.620000, 1450, 'SUCCESS', NULL, '2026-09-18 16:00:00'),
    (@demo_family_id, @anna_id, 'CATEGORIZE_BATCH', 'claude-haiku-4.5', 'fast', 4900, 1100, 0.014900, 0.16, 10.620000, 1450, 'SUCCESS', NULL, '2026-10-05 18:05:00'),
    (@demo_family_id, @anna_id, 'QUARTERLY_REPORT', 'claude-sonnet-4.5', 'deep', 42000, 6500, 0.312000, 3.31, 10.620000, 1450, 'SUCCESS', NULL, '2026-10-22 14:25:00'),
    (@demo_family_id, @anna_id, 'QUARTERLY_REPORT', 'claude-sonnet-4.5', 'deep', 46500, 7100, 0.348000, 3.70, 10.620000, 1450, 'SUCCESS', NULL, '2026-10-24 16:10:00'),
    (@demo_family_id, NULL, 'DAILY_NEWS_SWEEP', 'perplexity-sonar', 'standard', 5600, 2050, 0.067500, 0.72, 10.620000, 1450, 'SUCCESS', NULL, '2026-11-11 06:30:00'),
    (@demo_family_id, @erik_id, 'FINANCE_CHAT', 'claude-haiku-4.5', 'fast', 3800, 890, 0.011000, 0.12, 10.620000, 1450, 'SUCCESS', NULL, '2026-11-19 12:15:00'),
    (@demo_family_id, @anna_id, 'CATEGORIZE_BATCH', 'claude-haiku-4.5', 'fast', 5100, 1240, 0.016200, 0.17, 10.620000, 1450, 'SUCCESS', NULL, '2026-12-03 19:00:00'),
    (@demo_family_id, NULL, 'DAILY_NEWS_SWEEP', 'perplexity-sonar', 'standard', 6100, 2240, 0.074000, 0.79, 10.620000, 1450, 'SUCCESS', NULL, '2026-12-20 06:30:00'),
    (@demo_family_id, NULL, 'WEEKLY_NEWSLETTER', 'claude-sonnet-4.5', 'deep', 10400, 3450, 0.126000, 1.34, 10.620000, 1450, 'SUCCESS', NULL, '2026-12-25 16:00:00'),
    (@demo_family_id, @anna_id, 'FINANCE_CHAT', 'claude-sonnet-4.5', 'standard', 8200, 2100, 0.068000, 0.72, 10.620000, 1450, 'SUCCESS', NULL, '2026-12-26 10:30:00');

-- chat_sessions och chat_messages lämnas medvetet tomma (ingen okrypterad text i DB).

SELECT
    @demo_family_id AS family_id,
    @demo_family_name AS family_name,
    (SELECT COUNT(*) FROM `accounts` WHERE `family_id` = @demo_family_id) AS accounts_count,
    (SELECT COUNT(*) FROM `bank_transactions` WHERE `family_id` = @demo_family_id) AS bank_tx_count,
    (SELECT COUNT(*) FROM `reports` WHERE `family_id` = @demo_family_id) AS reports_count,
    (SELECT COUNT(*) FROM `asset_news` WHERE `family_id` = @demo_family_id) AS news_count,
    (SELECT COUNT(*) FROM `weekly_newsletters` WHERE `family_id` = @demo_family_id) AS newsletters_count,
    (SELECT COUNT(*) FROM `ai_usage_logs` WHERE `family_id` = @demo_family_id) AS ai_logs_count;
