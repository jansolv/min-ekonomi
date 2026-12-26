-- =============================================================================
-- Min Ekonomi — Säker rensning av Demofamilj (Familjen Demo)
-- Kompatibel med MySQL 8.0+ och MariaDB 10.6+ (phpMyAdmin-redo)
--
-- INSTRUKTIONER FÖR PHPMYADMIN:
--   1. Anpassa vid behov @demo_admin_email / @demo_member_email nedan så de
--      matchar mejladresserna du använde vid seedningen.
--   2. Klistra in eller importera hela filen i fliken SQL i phpMyAdmin.
--
-- SÄKERHETSGARANTI:
--   * Rör ALDRIG andra familjer eller riktiga användare.
--   * Rör ALDRIG globala tabeller (global_assets, daily_prices, fx_rates,
--     globala sectors/kpi_definitions/import_profiles/transaction_type_mappings).
--   * Använder INGA TRUNCATE-kommandon.
--   * Om Familjen Demo inte finns raderas 0 rader.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Konfigurerbara variabler (matcha database/seed_demo_family.sql)
-- -----------------------------------------------------------------------------
SET @demo_family_name  = 'Familjen Demo';
SET @demo_family_slug  = 'familjen-demo';
SET @demo_admin_email  = 'demo.admin@example.com';
SET @demo_member_email = 'demo.member@example.com';

-- Slå upp familjens ID (NULL om demofamiljen inte finns)
SET @demo_family_id = (
    SELECT `id` FROM `families`
    WHERE `slug` = @demo_family_slug OR `name` = @demo_family_name
    ORDER BY `id` ASC
    LIMIT 1
);

-- -----------------------------------------------------------------------------
-- 1. Radera all familjespecifik data i strikt barn-till-förälder-ordning
--    (om @demo_family_id IS NULL matchar WHERE family_id = NULL 0 rader)
-- -----------------------------------------------------------------------------

-- AI-chatt & AI-kostnadslogg
DELETE FROM `chat_messages` WHERE `family_id` = @demo_family_id;
DELETE FROM `chat_sessions` WHERE `family_id` = @demo_family_id;
DELETE FROM `ai_usage_logs` WHERE `family_id` = @demo_family_id;

-- Nyheter, veckobrev & bolagsanalyser (Fas 2.1c)
DELETE FROM `asset_analyses` WHERE `family_id` = @demo_family_id;
DELETE FROM `weekly_newsletters` WHERE `family_id` = @demo_family_id;
DELETE FROM `asset_news_links` WHERE `family_id` = @demo_family_id;
DELETE FROM `asset_news` WHERE `family_id` = @demo_family_id;
DELETE FROM `news_search_sources` WHERE `family_id` = @demo_family_id;
DELETE FROM `family_newsletter_settings` WHERE `family_id` = @demo_family_id;

-- Kvartalsrapporter & rapportfiler (Fas 2.1b)
DELETE FROM `report_files` WHERE `family_id` = @demo_family_id;
DELETE FROM `reports` WHERE `family_id` = @demo_family_id;

-- Investeringshistorik, positioner & tillgångar
DELETE FROM `investment_performance_snapshots` WHERE `family_id` = @demo_family_id;
DELETE FROM `position_snapshots` WHERE `family_id` = @demo_family_id;
DELETE FROM `investment_transactions` WHERE `family_id` = @demo_family_id;
UPDATE `family_assets`
   SET `parent_asset_id` = NULL, `underlying_asset_id` = NULL
 WHERE `family_id` = @demo_family_id;
DELETE FROM `family_assets` WHERE `family_id` = @demo_family_id;

-- Eventuella familjespecifika registerrader (aldrig globala family_id IS NULL)
DELETE FROM `kpi_definitions` WHERE `family_id` = @demo_family_id;
DELETE FROM `sectors` WHERE `family_id` = @demo_family_id;
DELETE FROM `transaction_type_mappings` WHERE `family_id` = @demo_family_id;
DELETE FROM `column_header_aliases` WHERE `family_id` = @demo_family_id;

-- Banktransaktioner, splittar, AI-förslag & överföringslänkar
DELETE FROM `transfer_links` WHERE `family_id` = @demo_family_id;
DELETE FROM `ai_categorization_suggestions` WHERE `family_id` = @demo_family_id;
DELETE FROM `transaction_splits` WHERE `family_id` = @demo_family_id;
DELETE FROM `bank_transactions` WHERE `family_id` = @demo_family_id;

-- Kategoriseringsregler & budgetar
DELETE FROM `categorization_rules` WHERE `family_id` = @demo_family_id;
DELETE FROM `budget_lines` WHERE `family_id` = @demo_family_id;
DELETE FROM `budget_versions` WHERE `family_id` = @demo_family_id;

-- Kategoriträd (underkategorier före huvudkategorier p.g.a. ON DELETE RESTRICT)
DELETE FROM `categories` WHERE `family_id` = @demo_family_id;
DELETE FROM `category_groups` WHERE `family_id` = @demo_family_id;

-- Importstaging, saldosnapshots, avstämningar, fullmakter & importbatcher
DELETE FROM `import_staging_rows` WHERE `family_id` = @demo_family_id;
DELETE FROM `import_staging_sessions` WHERE `family_id` = @demo_family_id;
DELETE FROM `account_balance_snapshots` WHERE `family_id` = @demo_family_id;
DELETE FROM `reconciliation_checkpoints` WHERE `family_id` = @demo_family_id;
DELETE FROM `account_import_aliases` WHERE `family_id` = @demo_family_id;
DELETE FROM `account_access_grants` WHERE `family_id` = @demo_family_id;
DELETE FROM `ignored_external_accounts` WHERE `family_id` = @demo_family_id;
DELETE FROM `import_batches` WHERE `family_id` = @demo_family_id;
DELETE FROM `import_profiles` WHERE `family_id` = @demo_family_id;

-- Konton (efter transaktioner/fullmakter/snapshots)
DELETE FROM `accounts` WHERE `family_id` = @demo_family_id;

-- Inbjudningar, loggar, sessioner & familjemedlemskap
DELETE FROM `invitations` WHERE `family_id` = @demo_family_id;
DELETE FROM `audit_logs` WHERE `family_id` = @demo_family_id;
DELETE FROM `user_sessions` WHERE `active_family_id` = @demo_family_id;
DELETE FROM `family_memberships` WHERE `family_id` = @demo_family_id;

-- Ta bort själva demofamiljen
DELETE FROM `families` WHERE `id` = @demo_family_id;

-- -----------------------------------------------------------------------------
-- 2. Radera demo-användarna ENBART om de inte är SYSTEM_ADMIN, saknar andra
--    familjemedlemskap och inte äger något konto i någon annan familj
-- -----------------------------------------------------------------------------
DELETE FROM `login_tokens`
WHERE `user_id` IN (
    SELECT `id` FROM `users`
    WHERE `email` IN (@demo_admin_email, @demo_member_email)
      AND `is_system_admin` = 0
);

DELETE FROM `user_sessions`
WHERE `user_id` IN (
    SELECT `id` FROM `users`
    WHERE `email` IN (@demo_admin_email, @demo_member_email)
      AND `is_system_admin` = 0
      AND `id` NOT IN (SELECT `user_id` FROM `family_memberships`)
);

DELETE FROM `users`
WHERE `email` IN (@demo_admin_email, @demo_member_email)
  AND `is_system_admin` = 0
  AND `id` NOT IN (SELECT `user_id` FROM `family_memberships`)
  AND `id` NOT IN (SELECT `owner_user_id` FROM `accounts` WHERE `owner_user_id` IS NOT NULL);

SELECT
    IF(@demo_family_id IS NULL,
       'Ingen Familjen Demo hittades (0 familjerader raderade).',
       CONCAT('Rensning klar: Familjen Demo (id=', @demo_family_id, ') och obundna demo-konton har tagits bort.')) AS status;
