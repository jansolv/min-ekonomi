-- =============================================================================
-- Min Ekonomi — Fullständig omstart av data för familj 1 (Sölvhammar i Kårsta)
-- Kompatibel med MySQL 8.0+ och MariaDB 10.6+ (phpMyAdmin-redo)
--
-- VIKTIGT FÖRE KÖRNING I PHPMYADMIN:
--   1. TA EN KOMPLETT DATABASBACKUP (Fliken "Exportera" i phpMyAdmin) innan
--      du kör detta skript!
--   2. Klistra in eller importera hela filen i fliken "SQL" i phpMyAdmin.
--   3. Skriptet verifierar att BÅDE families.id = 1 OCH
--      families.slug = 'solvhammar-i-karsta' stämmer. Om de inte matchar
--      förblir @target_family_id NULL och 0 rader raderas.
--
-- VAD SOM RENSAS (ENDAST för family_id = 1):
--   * AI-chatt (chat_messages, chat_sessions)
--   * Nyheter, veckobrev & bolagsanalyser (asset_analyses, asset_news_links,
--     asset_news, weekly_newsletters, bolagskopplade news_search_sources)
--   * Kvartalsrapporter & bilagor (report_files, reports)
--   * Investeringar & bolagsregister (position_snapshots,
--     investment_performance_snapshots, investment_transactions, family_assets)
--   * Banktransaktioner & granskning (ai_categorization_suggestions,
--     transaction_splits, transfer_links, bank_transactions)
--   * Importdata för familj 1 (import_staging_rows, import_staging_sessions,
--     account_balance_snapshots, import_batches, familjens import_profiles,
--     familjens transaction_type_mappings, familjens column_header_aliases)
--   * Konton, avstämningar, kontoalias & fullmakter (account_access_grants,
--     account_import_aliases, ignored_external_accounts,
--     reconciliation_checkpoints, accounts)
--     OBS: categorization_rules.account_id sätts till NULL så reglerna behålls.
--
-- VAD SOM BEHÅLLS HELT ORÖRT:
--   * families, users, family_memberships, invitations, login_tokens,
--     user_sessions, audit_logs
--   * category_groups, categories, categorization_rules (utan raderade regler)
--   * budget_versions, budget_lines
--   * family_newsletter_settings (inkl. sparad ai_base_context) och generella
--     makro-nyhetskällor (news_search_sources WHERE family_asset_id IS NULL)
--   * ai_usage_logs (faktisk AI-kostnadshistorik — se valfri rad längst ned)
--   * Alla globala/delade tabeller (global_assets, daily_prices, fx_rates,
--     globala sectors, kpi_definitions, import_profiles,
--     transaction_type_mappings, column_header_aliases)
--   * Alla övriga familjer (family_id != 1)
--
-- FYSISKA FILER PÅ MISS HOSTING (valfri manuell rensning efter körning):
--   Rensa vid behov familj 1:s underkataloger via cPanel Filhanterare / SFTP:
--     - storage/reports/raw/1/          (uppladdade kvartals-/årsrapporter)
--     - storage/reports/pdf_analyses/1/ (genererade PDF-analyser)
--     - storage/reports/backups/1/      (JSON-backuper från lättläst omskrivning)
--   Lämna alltid .htaccess och .gitkeep i storage/reports/ orörda!
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Dubbel familjekontroll: matchar ENBART id = 1 OCH slug = 'solvhammar-i-karsta'
-- -----------------------------------------------------------------------------
SET @target_family_id = NULL;
SELECT `id` INTO @target_family_id
FROM `families`
WHERE `id` = 1 AND `slug` = 'solvhammar-i-karsta'
LIMIT 1;

-- -----------------------------------------------------------------------------
-- Transaktionsskyddad rensning i strikt FK-ordning (barn före förälder)
-- Använder INGA TRUNCATE- eller DROP-kommandon.
-- Om @target_family_id IS NULL matchar WHERE family_id = NULL alltid 0 rader.
-- -----------------------------------------------------------------------------
START TRANSACTION;

-- 1. AI-chatt
DELETE FROM `chat_messages` WHERE `family_id` = @target_family_id;
DELETE FROM `chat_sessions` WHERE `family_id` = @target_family_id;

-- 2. Nyheter, veckobrev & bolagsanalyser
DELETE FROM `asset_analyses` WHERE `family_id` = @target_family_id;
DELETE FROM `asset_news_links` WHERE `family_id` = @target_family_id;
DELETE FROM `asset_news` WHERE `family_id` = @target_family_id;
DELETE FROM `weekly_newsletters` WHERE `family_id` = @target_family_id;
DELETE FROM `news_search_sources` WHERE `family_id` = @target_family_id AND `family_asset_id` IS NOT NULL;

-- 3. Kvartalsrapporter & bilagor
DELETE FROM `report_files` WHERE `family_id` = @target_family_id;
DELETE FROM `reports` WHERE `family_id` = @target_family_id;

-- 4. Investeringar & bolagsregister
DELETE FROM `position_snapshots` WHERE `family_id` = @target_family_id;
DELETE FROM `investment_performance_snapshots` WHERE `family_id` = @target_family_id;
DELETE FROM `investment_transactions` WHERE `family_id` = @target_family_id;
UPDATE `family_assets`
   SET `parent_asset_id` = NULL,
       `underlying_asset_id` = NULL
 WHERE `family_id` = @target_family_id;
DELETE FROM `family_assets` WHERE `family_id` = @target_family_id;

-- 5. Banktransaktioner & granskning
DELETE FROM `ai_categorization_suggestions` WHERE `family_id` = @target_family_id;
DELETE FROM `transaction_splits` WHERE `family_id` = @target_family_id;
DELETE FROM `transfer_links` WHERE `family_id` = @target_family_id;
DELETE FROM `bank_transactions` WHERE `family_id` = @target_family_id;

-- 6. Importdata (endast familjens egna — rör aldrig globala family_id IS NULL)
DELETE FROM `import_staging_rows` WHERE `family_id` = @target_family_id;
DELETE FROM `import_staging_sessions` WHERE `family_id` = @target_family_id;
DELETE FROM `account_balance_snapshots` WHERE `family_id` = @target_family_id;
DELETE FROM `import_batches` WHERE `family_id` = @target_family_id;
DELETE FROM `import_profiles` WHERE `family_id` = @target_family_id;
DELETE FROM `transaction_type_mappings` WHERE `family_id` = @target_family_id;
DELETE FROM `column_header_aliases` WHERE `family_id` = @target_family_id;

-- 7. Konton, avstämningar, kontoalias & fullmakter
DELETE FROM `account_access_grants` WHERE `family_id` = @target_family_id;
DELETE FROM `account_import_aliases` WHERE `family_id` = @target_family_id;
DELETE FROM `ignored_external_accounts` WHERE `family_id` = @target_family_id;
DELETE FROM `reconciliation_checkpoints` WHERE `family_id` = @target_family_id;
-- Behåll familjens kategoriseringsregler intakta genom att nollställa account_id
UPDATE `categorization_rules`
   SET `account_id` = NULL
 WHERE `family_id` = @target_family_id
   AND `account_id` IS NOT NULL;
DELETE FROM `accounts` WHERE `family_id` = @target_family_id;

COMMIT;

-- -----------------------------------------------------------------------------
-- Kontrollsummering (ska visa 0 på samtliga rensade tabeller för familj 1)
-- -----------------------------------------------------------------------------
SELECT 'KONTROLL' AS `grupp`, '@target_family_id' AS `tabell_eller_kontroll`, @target_family_id AS `antal_rader`, '1 (NULL = skyddsspärr)' AS `forvantat`
UNION ALL SELECT 'RENSAD', 'accounts', COUNT(*), '0' FROM `accounts` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'account_access_grants', COUNT(*), '0' FROM `account_access_grants` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'account_balance_snapshots', COUNT(*), '0' FROM `account_balance_snapshots` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'reconciliation_checkpoints', COUNT(*), '0' FROM `reconciliation_checkpoints` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'account_import_aliases', COUNT(*), '0' FROM `account_import_aliases` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'ignored_external_accounts', COUNT(*), '0' FROM `ignored_external_accounts` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'bank_transactions', COUNT(*), '0' FROM `bank_transactions` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'transaction_splits', COUNT(*), '0' FROM `transaction_splits` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'transfer_links', COUNT(*), '0' FROM `transfer_links` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'ai_categorization_suggestions', COUNT(*), '0' FROM `ai_categorization_suggestions` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'import_batches', COUNT(*), '0' FROM `import_batches` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'import_staging_rows', COUNT(*), '0' FROM `import_staging_rows` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'import_staging_sessions', COUNT(*), '0' FROM `import_staging_sessions` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'import_profiles (familj 1)', COUNT(*), '0' FROM `import_profiles` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'transaction_type_mappings (familj 1)', COUNT(*), '0' FROM `transaction_type_mappings` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'column_header_aliases (familj 1)', COUNT(*), '0' FROM `column_header_aliases` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'family_assets', COUNT(*), '0' FROM `family_assets` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'investment_transactions', COUNT(*), '0' FROM `investment_transactions` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'position_snapshots', COUNT(*), '0' FROM `position_snapshots` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'investment_performance_snapshots', COUNT(*), '0' FROM `investment_performance_snapshots` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'reports', COUNT(*), '0' FROM `reports` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'report_files', COUNT(*), '0' FROM `report_files` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'asset_news', COUNT(*), '0' FROM `asset_news` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'asset_news_links', COUNT(*), '0' FROM `asset_news_links` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'weekly_newsletters', COUNT(*), '0' FROM `weekly_newsletters` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'asset_analyses', COUNT(*), '0' FROM `asset_analyses` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'news_search_sources (bolagskopplade)', COUNT(*), '0' FROM `news_search_sources` WHERE `family_id` = 1 AND `family_asset_id` IS NOT NULL
UNION ALL SELECT 'RENSAD', 'chat_sessions', COUNT(*), '0' FROM `chat_sessions` WHERE `family_id` = 1
UNION ALL SELECT 'RENSAD', 'chat_messages', COUNT(*), '0' FROM `chat_messages` WHERE `family_id` = 1
UNION ALL SELECT 'BEHÅLLEN', 'families (id=1)', COUNT(*), 'intakt' FROM `families` WHERE `id` = 1
UNION ALL SELECT 'BEHÅLLEN', 'family_memberships (familj 1)', COUNT(*), 'intakt' FROM `family_memberships` WHERE `family_id` = 1
UNION ALL SELECT 'BEHÅLLEN', 'category_groups (familj 1)', COUNT(*), 'intakt' FROM `category_groups` WHERE `family_id` = 1
UNION ALL SELECT 'BEHÅLLEN', 'categories (familj 1)', COUNT(*), 'intakt' FROM `categories` WHERE `family_id` = 1
UNION ALL SELECT 'BEHÅLLEN', 'categorization_rules (familj 1)', COUNT(*), 'intakt' FROM `categorization_rules` WHERE `family_id` = 1
UNION ALL SELECT 'BEHÅLLEN', 'budget_versions (familj 1)', COUNT(*), 'intakt' FROM `budget_versions` WHERE `family_id` = 1
UNION ALL SELECT 'BEHÅLLEN', 'budget_lines (familj 1)', COUNT(*), 'intakt' FROM `budget_lines` WHERE `family_id` = 1
UNION ALL SELECT 'BEHÅLLEN', 'family_newsletter_settings (familj 1)', COUNT(*), 'intakt' FROM `family_newsletter_settings` WHERE `family_id` = 1
UNION ALL SELECT 'BEHÅLLEN', 'news_search_sources (makro)', COUNT(*), 'intakt' FROM `news_search_sources` WHERE `family_id` = 1 AND `family_asset_id` IS NULL
UNION ALL SELECT 'BEHÅLLEN', 'ai_usage_logs (familj 1)', COUNT(*), 'intakt' FROM `ai_usage_logs` WHERE `family_id` = 1
UNION ALL SELECT 'GLOBAL', 'import_profiles (family_id IS NULL)', COUNT(*), 'intakt' FROM `import_profiles` WHERE `family_id` IS NULL
UNION ALL SELECT 'GLOBAL', 'global_assets', COUNT(*), 'intakt' FROM `global_assets`
UNION ALL SELECT 'GLOBAL', 'daily_prices', COUNT(*), 'intakt' FROM `daily_prices`
UNION ALL SELECT 'GLOBAL', 'fx_rates', COUNT(*), 'intakt' FROM `fx_rates`
UNION ALL SELECT 'GLOBAL', 'sectors (globala)', COUNT(*), 'intakt' FROM `sectors` WHERE `family_id` IS NULL;

-- -----------------------------------------------------------------------------
-- VALFRITT (avkommentera ENDAST om du även vill nollställa AI-kostnadshistoriken för familj 1):
-- DELETE FROM `ai_usage_logs` WHERE `family_id` = 1 AND EXISTS (SELECT 1 FROM `families` WHERE `id` = 1 AND `slug` = 'solvhammar-i-karsta');
-- -----------------------------------------------------------------------------
