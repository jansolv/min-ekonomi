-- =============================================================================
-- Min Ekonomi — Komplett Multi-Tenant Databasschema (Fas 1 + Fas 2.1 + Fas 2.2, 51 tabeller)
-- Kompatibel med MySQL 8.0+ och MariaDB 10.6+ (InnoDB, utf8mb4_unicode_ci)
--
-- Kör denna fil i phpMyAdmin på Miss Hosting följt av database/seed.sql.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- -----------------------------------------------------------------------------
-- DOMÄN 1: Tenant, Auth & RBAC (7 tabeller)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `families` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(120) NOT NULL,
    `slug` VARCHAR(120) NOT NULL,
    `currency` CHAR(3) NOT NULL DEFAULT 'SEK',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_by_user_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_families_slug` (`slug`),
    KEY `idx_families_active` (`is_active`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `email` VARCHAR(191) NOT NULL,
    `display_name` VARCHAR(120) NOT NULL DEFAULT '',
    `is_system_admin` TINYINT(1) NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `session_idle_timeout_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 120,
    `last_login_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_email` (`email`),
    KEY `idx_users_sysadmin` (`is_system_admin`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `family_memberships` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `role` ENUM('FAMILY_ADMIN', 'FAMILY_MEMBER') NOT NULL DEFAULT 'FAMILY_MEMBER',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_family_memberships_family_user` (`family_id`, `user_id`),
    KEY `idx_family_memberships_family_role` (`family_id`, `role`, `is_active`),
    KEY `idx_family_memberships_user` (`user_id`, `is_active`),
    CONSTRAINT `fk_family_memberships_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_family_memberships_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invitations` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `email` VARCHAR(191) NOT NULL,
    `role` ENUM('FAMILY_ADMIN', 'FAMILY_MEMBER') NOT NULL DEFAULT 'FAMILY_MEMBER',
    `token_hash` CHAR(64) NOT NULL,
    `invited_by_user_id` INT UNSIGNED NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `accepted_at` DATETIME NULL,
    `accepted_by_user_id` INT UNSIGNED NULL,
    `revoked_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_invitations_token_hash` (`token_hash`),
    KEY `idx_invitations_family_status` (`family_id`, `accepted_at`, `revoked_at`, `expires_at`),
    KEY `idx_invitations_family_email` (`family_id`, `email`),
    CONSTRAINT `fk_invitations_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_invitations_invited_by` FOREIGN KEY (`invited_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_invitations_accepted_by` FOREIGN KEY (`accepted_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `login_tokens` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `email` VARCHAR(191) NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `poll_token_hash` CHAR(64) NULL,
    `browser_cookie_hash` CHAR(64) NULL,
    `control_code` CHAR(2) NOT NULL,
    `challenge_id` CHAR(32) NOT NULL,
    `device_name` VARCHAR(120) NOT NULL DEFAULT '',
    `requested_from_pwa` TINYINT(1) NOT NULL DEFAULT 0,
    `status` ENUM('pending', 'approved', 'consumed', 'expired', 'revoked') NOT NULL DEFAULT 'pending',
    `request_ip` VARCHAR(45) NULL,
    `user_agent` VARCHAR(255) NULL,
    `expires_at` DATETIME NOT NULL,
    `approved_at` DATETIME NULL,
    `consumed_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_login_tokens_token_hash` (`token_hash`),
    UNIQUE KEY `uq_login_tokens_poll_token_hash` (`poll_token_hash`),
    UNIQUE KEY `uq_login_tokens_challenge_id` (`challenge_id`),
    KEY `idx_login_tokens_user_expires` (`user_id`, `expires_at`),
    KEY `idx_login_tokens_status_expires` (`status`, `expires_at`),
    CONSTRAINT `fk_login_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_sessions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_id_hash` CHAR(64) NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `active_family_id` INT UNSIGNED NULL,
    `ip_address` VARCHAR(45) NULL,
    `user_agent` VARCHAR(255) NULL,
    `idle_timeout_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 120,
    `last_activity_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `expires_at` DATETIME NOT NULL,
    `revoked_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_sessions_sid_hash` (`session_id_hash`),
    KEY `idx_user_sessions_user_active` (`user_id`, `revoked_at`, `expires_at`),
    KEY `idx_user_sessions_family` (`active_family_id`, `revoked_at`),
    CONSTRAINT `fk_user_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_user_sessions_family` FOREIGN KEY (`active_family_id`) REFERENCES `families` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NULL,
    `user_id` INT UNSIGNED NULL,
    `actor_role` VARCHAR(32) NOT NULL DEFAULT 'SYSTEM',
    `action` VARCHAR(80) NOT NULL,
    `entity_type` VARCHAR(64) NULL,
    `entity_id` VARCHAR(64) NULL,
    `metadata_json` JSON NULL,
    `ip_address` VARCHAR(45) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_audit_logs_family_created` (`family_id`, `created_at`),
    KEY `idx_audit_logs_user_created` (`user_id`, `created_at`),
    KEY `idx_audit_logs_action_created` (`action`, `created_at`),
    CONSTRAINT `fk_audit_logs_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_audit_logs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOMÄN 2: Konton, Skulder, Fullmakter & Pensionsplaner (10 tabeller; inkl. account_import_aliases, account_access_grants, pension_account_plans, pension_user_profiles, pension_scenarios & pension_scenario_account_overrides)
-- (import_profiles och import_batches skapas före account_balance_snapshots för FK-stöd)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `accounts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `account_category` ENUM('LIQUID_BANK', 'CREDIT_CARD', 'INVESTMENT', 'PENSION', 'RECEIVABLE', 'LIABILITY', 'MANUAL_ASSET') NOT NULL,
    `owner_user_id` INT UNSIGNED NULL COMMENT 'Obligatorisk för PENSION (privat ägare inom samma family_id)',
    `institution` VARCHAR(80) NOT NULL,
    `display_name` VARCHAR(120) NOT NULL,
    `account_number_enc` TEXT NULL,
    `account_number_bidx` CHAR(64) NULL,
    `account_number_masked` VARCHAR(32) NULL,
    `currency` CHAR(3) NOT NULL DEFAULT 'SEK',
    `opening_balance_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `opening_balance_date` DATE NULL,
    `credit_limit_sek` DECIMAL(16,2) NULL,
    `interest_rate_pct` DECIMAL(6,3) NULL,
    `include_in_net_worth` TINYINT(1) NOT NULL DEFAULT 1,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `archived_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_accounts_family_bidx` (`family_id`, `account_number_bidx`),
    KEY `idx_accounts_family_category` (`family_id`, `account_category`, `is_active`),
    KEY `idx_accounts_family_owner` (`family_id`, `owner_user_id`),
    CONSTRAINT `fk_accounts_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_accounts_owner_user` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `pension_account_plans` (
    `account_id` INT UNSIGNED NOT NULL,
    `family_id` INT UNSIGNED NOT NULL,
    `pension_category` ENUM('PUBLIC', 'OCCUPATIONAL', 'PRIVATE') NOT NULL DEFAULT 'OCCUPATIONAL',
    `pension_subtype` ENUM('INCOME_PENSION', 'PREMIUM_PENSION', 'DEFINED_BENEFIT', 'TRADITIONAL', 'FUND', 'DEPOT') NOT NULL DEFAULT 'FUND',
    `expected_annual_return_pct` DECIMAL(6,2) NOT NULL DEFAULT 2.10,
    `payout_start_month` CHAR(7) NULL COMMENT 'Format YYYY-MM, t.ex. 2028-06',
    `payout_duration_type` ENUM('FIXED_YEARS', 'LIFETIME') NOT NULL DEFAULT 'LIFETIME',
    `payout_duration_years` INT UNSIGNED NULL,
    `divisor_override` DECIMAL(6,2) NULL COMMENT 'Valfritt manuellt delningstal för LIFETIME',
    `fixed_monthly_payout_sek` DECIMAL(12,2) NULL COMMENT 'Månatligt belopp för förmånsbestämd pension',
    `is_tax_free_payout` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = skattefritt uttag (redan skattade medel, t.ex. ISK/KF)',
    `contribution_mode` VARCHAR(32) NOT NULL DEFAULT 'NONE' COMMENT 'NONE|PUBLIC_INCOME|PUBLIC_PPM|SALARY_PCT|ITP1|FIXED_MONTHLY|DEFINED_BENEFIT_TARGET',
    `contribution_monthly_sek` DECIMAL(16,2) NULL COMMENT 'Fast månadsinbetalning vid FIXED_MONTHLY',
    `contribution_salary_pct` DECIMAL(6,3) NULL COMMENT 'Procentsats av bruttolön vid SALARY_PCT (t.ex. 2.000 för ITPK)',
    `contribution_end_month` CHAR(7) NULL COMMENT 'Valfri egen stoppmånad YYYY-MM för framtida inbetalningar',
    `target_monthly_pension_sek` DECIMAL(16,2) NULL COMMENT 'Förväntad månadspension vid fullt arbete till 65 för DEFINED_BENEFIT_TARGET',
    `payout_schedule_json` TEXT NULL COMMENT 'JSON-array av {start_month: YYYY-MM, payout_pct: 0|25|50|75|100} för PUBLIC',
    `capital_fee_pct` DECIMAL(5,3) NOT NULL DEFAULT 0.000 COMMENT 'Årlig kapitalavgift (%)',
    `fixed_annual_fee_sek` DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Fast årlig avgift (kr)',
    `has_repayment_protection` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = återbetalningsskydd, 0 = arvsvinst',
    `forecast_rate_pct` DECIMAL(5,2) NULL COMMENT 'Prognosränta (%) för traditionell försäkring',
    `guaranteed_monthly_sek` DECIMAL(16,2) NULL COMMENT 'Garanterat lägsta månadsbelopp (kr) för trad. försäkring',
    `payout_events_json` TEXT NULL COMMENT 'JSON-array av PAUSE/EXTEND-händelser (2025 års regler) för OCCUPATIONAL/PRIVATE',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`account_id`),
    KEY `idx_pension_plans_family_category` (`family_id`, `pension_category`),
    CONSTRAINT `fk_pension_plans_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pension_plans_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pension_user_profiles` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `birth_month` CHAR(7) NULL COMMENT 'Format YYYY-MM, t.ex. 1963-06',
    `monthly_gross_salary_sek` DECIMAL(16,2) NULL COMMENT 'Bruttolön/mån i dagens penningvärde',
    `work_end_month` CHAR(7) NULL COMMENT 'Planerad sista arbetsmånad YYYY-MM',
    `ibb_sek` DECIMAL(16,2) NOT NULL DEFAULT 86600.00 COMMENT 'Inkomstbasbelopp (default 86 600 kr för 2027)',
    `estimated_tax_rate_pct` DECIMAL(5,2) NULL COMMENT 'Valfri platt skattesats-override (%) på skattepliktiga uttag; NULL = svensk skattemodul',
    `display_mode` VARCHAR(16) NOT NULL DEFAULT 'REAL' COMMENT 'REAL eller NOMINAL',
    `inflation_rate_pct` DECIMAL(5,2) NOT NULL DEFAULT 2.00 COMMENT 'Förväntad årlig inflation (%)',
    `slr_rate_pct` DECIMAL(5,2) NOT NULL DEFAULT 2.50 COMMENT 'Statslåneränta (%) för årlig avkastningsskatt',
    `target_retirement_age` TINYINT UNSIGNED NULL COMMENT 'Riktålder (NULL = auto från födelseår)',
    `municipal_tax_rate_pct` DECIMAL(5,2) NOT NULL DEFAULT 32.40 COMMENT 'Kommunalskattesats (%)',
    `state_tax_threshold_sek` DECIMAL(16,2) NOT NULL DEFAULT 643100.00 COMMENT 'Skiktgräns statlig inkomstskatt (kr/år, beskattningsbar inkomst)',
    `pbb_sek` DECIMAL(16,2) NOT NULL DEFAULT 59600.00 COMMENT 'Prisbasbelopp (PBB) för skalning av grundavdrag',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pension_user_profiles_family_user` (`family_id`, `user_id`),
    KEY `idx_pension_user_profiles_user` (`user_id`),
    CONSTRAINT `fk_pension_user_profiles_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pension_user_profiles_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pension_scenarios` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `name` VARCHAR(120) NOT NULL,
    `description` TEXT NULL,
    `source_type` VARCHAR(16) NOT NULL DEFAULT 'MANUAL' COMMENT 'MANUAL eller AI_OPTIMIZER',
    `work_end_month_override` CHAR(7) NULL COMMENT 'Valfri scenariosspecifik sista arbetsmånad YYYY-MM',
    `ai_rationale_json` TEXT NULL COMMENT 'JSON med applied_rules, warnings och strategisammanfattning från AI-optimeraren',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_pension_scenarios_family_user` (`family_id`, `user_id`),
    CONSTRAINT `fk_pension_scenarios_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pension_scenarios_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pension_scenario_account_overrides` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `scenario_id` INT UNSIGNED NOT NULL,
    `account_id` INT UNSIGNED NOT NULL,
    `payout_start_month` CHAR(7) NULL,
    `payout_duration_type` VARCHAR(16) NULL COMMENT 'LIFETIME eller FIXED_YEARS',
    `payout_duration_years` TINYINT UNSIGNED NULL,
    `custom_divisor` DECIMAL(6,2) NULL,
    `payout_events_json` TEXT NULL COMMENT '2025 års paus- och förlängningshändelser för detta scenario',
    `payout_schedule_json` TEXT NULL COMMENT '0/25/50/75/100 %-schema för PUBLIC i detta scenario',
    `rationale` VARCHAR(500) NULL COMMENT 'Kort motivering (t.ex. från AI-optimeraren)',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pension_scenario_acct` (`scenario_id`, `account_id`),
    KEY `idx_pension_scenario_overrides_acct` (`account_id`),
    CONSTRAINT `fk_pension_scen_ovr_scenario` FOREIGN KEY (`scenario_id`) REFERENCES `pension_scenarios` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pension_scen_ovr_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `ignored_external_accounts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `institution` VARCHAR(80) NOT NULL,
    `account_number_bidx` CHAR(64) NOT NULL,
    `label_masked` VARCHAR(64) NOT NULL,
    `reason` VARCHAR(160) NULL,
    `created_by_user_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ignored_accounts_family_bidx` (`family_id`, `account_number_bidx`),
    KEY `idx_ignored_accounts_family_inst` (`family_id`, `institution`),
    CONSTRAINT `fk_ignored_accounts_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ignored_accounts_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOMÄN 5 (del 1): Import-batcher (skapas här p.g.a. FK från snapshots/transaktioner)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `import_profiles` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NULL COMMENT 'NULL = global systemmall, INT = familjespecifik profil',
    `source_name` VARCHAR(80) NOT NULL,
    `file_kind` ENUM('CSV', 'XLSX', 'PDF_TEXT', 'PDF_AI', 'OCR_VISION') NOT NULL DEFAULT 'CSV',
    `target_domain` ENUM('BANK_TRANSACTIONS', 'INVESTMENT_TRANSACTIONS', 'INVESTMENT_POSITIONS', 'ACCOUNT_BALANCES', 'PENSION_SNAPSHOT') NOT NULL,
    `format_fingerprint` CHAR(64) NOT NULL,
    `profile_json` JSON NOT NULL,
    `default_account_id` INT UNSIGNED NULL,
    `is_verified` TINYINT(1) NOT NULL DEFAULT 0,
    `deduplicate_paired_issue_qty` TINYINT(1) NOT NULL DEFAULT 1,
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

CREATE TABLE IF NOT EXISTS `import_batches` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `account_id` INT UNSIGNED NULL,
    `import_profile_id` INT UNSIGNED NULL,
    `source_type` ENUM('SKANDIABANKEN_XLSX', 'SKANDIABANKEN_CSV', 'GENERIC_CSV', 'AVANZA_TRANSACTIONS', 'AVANZA_POSITIONS', 'EXCEL_SEED', 'VISION_OCR', 'PDF_TEXT', 'ACCOUNT_BALANCES', 'UNIVERSAL_IMPORT', 'AI_DOCUMENT', 'PENSION_SNAPSHOT') NOT NULL,
    `original_filename` VARCHAR(255) NOT NULL,
    `file_hash_sha256` CHAR(64) NULL,
    `status` ENUM('STAGING', 'AWAITING_ACCOUNT_GATE', 'COMMITTED', 'ROLLED_BACK', 'FAILED', 'CANCELLED') NOT NULL DEFAULT 'STAGING',
    `total_rows` INT UNSIGNED NOT NULL DEFAULT 0,
    `inserted_new` INT UNSIGNED NOT NULL DEFAULT 0,
    `skipped_duplicates` INT UNSIGNED NOT NULL DEFAULT 0,
    `skipped_ignored_accounts` INT UNSIGNED NOT NULL DEFAULT 0,
    `quarantined_rows` INT UNSIGNED NOT NULL DEFAULT 0,
    `summary_json` JSON NULL,
    `uploaded_by_user_id` INT UNSIGNED NOT NULL,
    `committed_at` DATETIME NULL,
    `rolled_back_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_import_batches_family_status` (`family_id`, `status`, `created_at`),
    KEY `idx_import_batches_family_account` (`family_id`, `account_id`, `created_at`),
    KEY `idx_import_batches_family_profile` (`family_id`, `import_profile_id`),
    CONSTRAINT `fk_import_batches_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_import_batches_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_import_batches_profile` FOREIGN KEY (`import_profile_id`) REFERENCES `import_profiles` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_import_batches_user` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `account_balance_snapshots` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `account_id` INT UNSIGNED NOT NULL,
    `snapshot_date` DATE NOT NULL,
    `balance_sek` DECIMAL(16,2) NOT NULL,
    `source` ENUM('IMPORT', 'MANUAL', 'OCR', 'CALCULATED') NOT NULL DEFAULT 'MANUAL',
    `import_batch_id` INT UNSIGNED NULL,
    `note` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_balance_snapshots_family_acct_date` (`family_id`, `account_id`, `snapshot_date`),
    KEY `idx_balance_snapshots_acct_date` (`account_id`, `snapshot_date`),
    CONSTRAINT `fk_balance_snapshots_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_balance_snapshots_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_balance_snapshots_batch` FOREIGN KEY (`import_batch_id`) REFERENCES `import_batches` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reconciliation_checkpoints` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `account_id` INT UNSIGNED NOT NULL,
    `checkpoint_date` DATE NOT NULL,
    `expected_balance_sek` DECIMAL(16,2) NOT NULL,
    `actual_balance_sek` DECIMAL(16,2) NOT NULL,
    `difference_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `status` ENUM('MATCHED', 'DISCREPANCY', 'RESOLVED') NOT NULL DEFAULT 'MATCHED',
    `note` VARCHAR(255) NULL,
    `created_by_user_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_reconciliations_family_acct_date` (`family_id`, `account_id`, `checkpoint_date`),
    CONSTRAINT `fk_reconciliations_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reconciliations_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reconciliations_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOMÄN 3: Kategorier & Budget (4 tabeller)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `category_groups` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `flow_type` ENUM('INCOME', 'EXPENSE', 'SAVING', 'INTERNAL_TRANSFER', 'REIMBURSABLE', 'DEBT_AMORTIZATION') NOT NULL,
    `color_hex` CHAR(7) NOT NULL DEFAULT '#0F766E',
    `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_category_groups_family_name` (`family_id`, `name`),
    KEY `idx_category_groups_family_sort` (`family_id`, `flow_type`, `sort_order`),
    KEY `idx_category_groups_family_order_name` (`family_id`, `sort_order`, `name`),
    CONSTRAINT `fk_category_groups_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `categories` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `category_group_id` INT UNSIGNED NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_categories_family_group_name` (`family_id`, `category_group_id`, `name`),
    KEY `idx_categories_family_group` (`family_id`, `category_group_id`, `sort_order`),
    KEY `idx_categories_family_group_order_name` (`family_id`, `category_group_id`, `sort_order`, `name`),
    CONSTRAINT `fk_categories_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_categories_group` FOREIGN KEY (`category_group_id`) REFERENCES `category_groups` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `budget_versions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `budget_year` SMALLINT UNSIGNED NOT NULL,
    `version_no` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `effective_from_month` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `label` VARCHAR(100) NOT NULL DEFAULT 'Ursprunglig budget',
    `note` VARCHAR(255) NULL,
    `created_by_user_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_budget_versions_family_year_ver` (`family_id`, `budget_year`, `version_no`),
    KEY `idx_budget_versions_family_year_eff` (`family_id`, `budget_year`, `effective_from_month`),
    CONSTRAINT `fk_budget_versions_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_budget_versions_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `budget_lines` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `budget_version_id` INT UNSIGNED NOT NULL,
    `category_id` INT UNSIGNED NOT NULL,
    `month_no` TINYINT UNSIGNED NOT NULL,
    `amount_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_budget_lines_family_ver_cat_month` (`family_id`, `budget_version_id`, `category_id`, `month_no`),
    KEY `idx_budget_lines_family_ver_month` (`family_id`, `budget_version_id`, `month_no`),
    CONSTRAINT `fk_budget_lines_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_budget_lines_version` FOREIGN KEY (`budget_version_id`) REFERENCES `budget_versions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_budget_lines_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOMÄN 4: Banktransaktioner & Regler (5 tabeller)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `bank_transactions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `account_id` INT UNSIGNED NOT NULL,
    `import_batch_id` INT UNSIGNED NULL,
    `booking_date` DATE NOT NULL,
    `value_date` DATE NULL,
    `description_clean` VARCHAR(255) NOT NULL,
    `amount_sek` DECIMAL(16,2) NOT NULL,
    `running_balance_sek` DECIMAL(16,2) NULL,
    `intra_day_seq` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `row_hash` CHAR(64) NOT NULL,
    `category_id` INT UNSIGNED NULL,
    `categorization_source` ENUM('UNASSIGNED', 'AUTO_RULE', 'AI_PENDING', 'AI_AUTO', 'MANUAL', 'TRANSFER') NOT NULL DEFAULT 'UNASSIGNED',
    `is_extraordinary` TINYINT(1) NOT NULL DEFAULT 0,
    `extraordinary_note` VARCHAR(255) NULL,
    `is_internal_transfer` TINYINT(1) NOT NULL DEFAULT 0,
    `is_split` TINYINT(1) NOT NULL DEFAULT 0,
    `review_status` ENUM('APPROVED', 'NEEDS_REVIEW', 'QUARANTINE') NOT NULL DEFAULT 'NEEDS_REVIEW',
    `raw_row_json` JSON NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_bank_tx_family_row_hash` (`family_id`, `row_hash`),
    KEY `idx_bank_tx_family_date` (`family_id`, `booking_date`, `account_id`),
    KEY `idx_bank_tx_family_review` (`family_id`, `review_status`, `booking_date`),
    KEY `idx_bank_tx_family_category` (`family_id`, `category_id`, `booking_date`),
    KEY `idx_bank_tx_family_batch` (`family_id`, `import_batch_id`),
    CONSTRAINT `fk_bank_tx_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_bank_tx_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_bank_tx_batch` FOREIGN KEY (`import_batch_id`) REFERENCES `import_batches` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_bank_tx_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `transaction_splits` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `bank_transaction_id` BIGINT UNSIGNED NOT NULL,
    `category_id` INT UNSIGNED NOT NULL,
    `amount_sek` DECIMAL(16,2) NOT NULL,
    `is_extraordinary` TINYINT(1) NOT NULL DEFAULT 0,
    `extraordinary_note` VARCHAR(255) NULL,
    `note` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_tx_splits_family_tx` (`family_id`, `bank_transaction_id`),
    KEY `idx_tx_splits_family_cat` (`family_id`, `category_id`),
    CONSTRAINT `fk_tx_splits_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tx_splits_tx` FOREIGN KEY (`bank_transaction_id`) REFERENCES `bank_transactions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tx_splits_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `categorization_rules` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `priority` SMALLINT UNSIGNED NOT NULL DEFAULT 100,
    `match_type` ENUM('CONTAINS', 'STARTS_WITH', 'EXACT', 'REGEX') NOT NULL DEFAULT 'CONTAINS',
    `pattern` VARCHAR(191) NOT NULL,
    `rule_mode` ENUM('SINGLE', 'PAIR_BY_AMOUNT') NOT NULL DEFAULT 'SINGLE',
    `account_id` INT UNSIGNED NULL,
    `min_amount` DECIMAL(16,2) NULL,
    `max_amount` DECIMAL(16,2) NULL,
    `month_mask` SMALLINT UNSIGNED NULL COMMENT 'Bitmask 1..4095 (bit 0 = jan .. bit 11 = dec)',
    `target_category_id` INT UNSIGNED NOT NULL,
    `secondary_category_id` INT UNSIGNED NULL COMMENT 'Kategori för lägre absolutbelopp vid PAIR_BY_AMOUNT',
    `pair_window_days` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Tidsfönster i dagar (±0..14) vid PAIR_BY_AMOUNT',
    `always_review` TINYINT(1) NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `hit_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_cat_rules_family_prio` (`family_id`, `is_active`, `priority`),
    KEY `idx_cat_rules_family_mode` (`family_id`, `is_active`, `rule_mode`, `priority`),
    KEY `idx_cat_rules_family_account` (`family_id`, `account_id`),
    CONSTRAINT `fk_cat_rules_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cat_rules_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_cat_rules_target_cat` FOREIGN KEY (`target_category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cat_rules_secondary_cat` FOREIGN KEY (`secondary_category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ai_categorization_suggestions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `bank_transaction_id` BIGINT UNSIGNED NOT NULL,
    `suggested_category_id` INT UNSIGNED NOT NULL,
    `confidence_pct` TINYINT UNSIGNED NOT NULL,
    `reason` VARCHAR(255) NULL,
    `model_name` VARCHAR(80) NULL,
    `status` ENUM('PENDING', 'ACCEPTED', 'REJECTED', 'OVERRIDDEN') NOT NULL DEFAULT 'PENDING',
    `decided_by_user_id` INT UNSIGNED NULL,
    `decided_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ai_sugg_family_status` (`family_id`, `status`, `created_at`),
    KEY `idx_ai_sugg_family_tx` (`family_id`, `bank_transaction_id`),
    CONSTRAINT `fk_ai_sugg_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ai_sugg_tx` FOREIGN KEY (`bank_transaction_id`) REFERENCES `bank_transactions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ai_sugg_category` FOREIGN KEY (`suggested_category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ai_sugg_user` FOREIGN KEY (`decided_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `transfer_links` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `from_transaction_id` BIGINT UNSIGNED NOT NULL,
    `to_transaction_id` BIGINT UNSIGNED NOT NULL,
    `match_method` ENUM('AUTO', 'MANUAL') NOT NULL DEFAULT 'AUTO',
    `confidence_pct` TINYINT UNSIGNED NOT NULL DEFAULT 100,
    `created_by_user_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_transfer_links_family_pair` (`family_id`, `from_transaction_id`, `to_transaction_id`),
    KEY `idx_transfer_links_family_to` (`family_id`, `to_transaction_id`),
    CONSTRAINT `fk_transfer_links_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_transfer_links_from` FOREIGN KEY (`from_transaction_id`) REFERENCES `bank_transactions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_transfer_links_to` FOREIGN KEY (`to_transaction_id`) REFERENCES `bank_transactions` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_transfer_links_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOMÄN 5 (del 2): Import Staging, Kolumnalias & Staging-sessioner (Fas 1.4.5)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `import_staging_sessions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `token_hash` CHAR(64) NOT NULL,
    `family_id` INT UNSIGNED NOT NULL,
    `created_by_user_id` INT UNSIGNED NOT NULL,
    `original_filename_clean` VARCHAR(255) NOT NULL,
    `file_kind` ENUM('CSV', 'XLSX', 'PDF_TEXT', 'PDF_AI', 'OCR_VISION') NOT NULL DEFAULT 'CSV',
    `matched_profile_id` INT UNSIGNED NULL,
    `proposed_profile_json` JSON NOT NULL,
    `payload_enc` MEDIUMTEXT NOT NULL,
    `source_document_enc` LONGTEXT NULL COMMENT 'AES-256-GCM-krypterad base64-kopia + MIME under pågående granskning/förfining; sätts till NULL vid commit/cancel/expiry',
    `gate_reasons_json` JSON NOT NULL,
    `status` ENUM('AWAITING_CONFIRMATION', 'COMMITTED', 'CANCELLED', 'EXPIRED') NOT NULL DEFAULT 'AWAITING_CONFIRMATION',
    `expires_at` DATETIME NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_import_staging_sessions_token` (`token_hash`),
    KEY `idx_import_staging_sessions_family_status` (`family_id`, `status`, `expires_at`),
    KEY `idx_import_staging_sessions_status_exp` (`status`, `expires_at`),
    KEY `idx_import_staging_sessions_profile` (`matched_profile_id`),
    CONSTRAINT `fk_import_staging_sessions_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_import_staging_sessions_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_import_staging_sessions_profile` FOREIGN KEY (`matched_profile_id`) REFERENCES `import_profiles` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `import_staging_rows` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `import_batch_id` INT UNSIGNED NOT NULL,
    `row_index` INT UNSIGNED NOT NULL,
    `row_type` ENUM('BANK_TX', 'INVESTMENT_TX', 'POSITION', 'BALANCE_SNAPSHOT', 'UNKNOWN') NOT NULL DEFAULT 'BANK_TX',
    `status` ENUM('READY', 'NEEDS_REVIEW', 'QUARANTINE', 'COMMITTED', 'DISCARDED') NOT NULL DEFAULT 'READY',
    `parsed_json` JSON NULL,
    `raw_row_json` JSON NULL,
    `confidence_pct` TINYINT UNSIGNED NULL,
    `error_message` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_staging_rows_family_batch` (`family_id`, `import_batch_id`, `status`),
    CONSTRAINT `fk_staging_rows_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_staging_rows_batch` FOREIGN KEY (`import_batch_id`) REFERENCES `import_batches` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `column_header_aliases` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NULL COMMENT 'NULL = global standardmall, annars familjespecifikt alias',
    `scope_key` VARCHAR(160) NOT NULL COMMENT 'Idempotent nyckel t.ex. global:SKANDIABANKEN_BANK:bokforingsdag',
    `source_profile` VARCHAR(64) NOT NULL,
    `source_header` VARCHAR(120) NOT NULL,
    `canonical_field` VARCHAR(64) NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_header_aliases_scope_key` (`scope_key`),
    KEY `idx_header_aliases_family_profile` (`family_id`, `source_profile`, `is_active`),
    CONSTRAINT `fk_header_aliases_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOMÄN 7 (del 1): Global Marknadsdata (3 delade tabeller, utan family_id)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `global_assets` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `isin` VARCHAR(20) NULL,
    `ticker` VARCHAR(32) NULL,
    `yahoo_symbol` VARCHAR(32) NULL,
    `ft_symbol` VARCHAR(64) NULL,
    `name` VARCHAR(160) NOT NULL,
    `asset_type` ENUM('STOCK', 'FUND', 'ETF', 'BOND', 'CERTIFICATE', 'BENCHMARK', 'OTHER') NOT NULL DEFAULT 'STOCK',
    `currency` CHAR(3) NOT NULL DEFAULT 'SEK',
    `exchange` VARCHAR(32) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_global_assets_isin` (`isin`),
    KEY `idx_global_assets_ticker` (`ticker`),
    KEY `idx_global_assets_type_active` (`asset_type`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `daily_prices` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `global_asset_id` INT UNSIGNED NOT NULL,
    `price_date` DATE NOT NULL,
    `close_price` DECIMAL(18,6) NOT NULL,
    `currency` CHAR(3) NOT NULL DEFAULT 'SEK',
    `source` VARCHAR(40) NOT NULL DEFAULT 'YAHOO',
    `rsi_14` DECIMAL(6,2) NULL,
    `change_1v_pct` DECIMAL(8,2) NULL,
    `change_1m_pct` DECIMAL(8,2) NULL,
    `fetched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_daily_prices_asset_date` (`global_asset_id`, `price_date`),
    KEY `idx_daily_prices_date` (`price_date`),
    CONSTRAINT `fk_daily_prices_asset` FOREIGN KEY (`global_asset_id`) REFERENCES `global_assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fx_rates` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `base_currency` CHAR(3) NOT NULL,
    `quote_currency` CHAR(3) NOT NULL DEFAULT 'SEK',
    `rate_date` DATE NOT NULL,
    `rate` DECIMAL(18,6) NOT NULL,
    `source` VARCHAR(40) NOT NULL DEFAULT 'RIKSBANK_OR_YAHOO',
    `fetched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_fx_rates_pair_date` (`base_currency`, `quote_currency`, `rate_date`),
    KEY `idx_fx_rates_date` (`rate_date`),
    KEY `idx_fx_rates_base_date` (`base_currency`, `rate_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOMÄN 6: Investeringar & Sektorregister (7 tabeller, inkl. Fas 2.1a)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `sectors` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NULL COMMENT 'NULL = global standardsektor, annars familjespecifik',
    `name` VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_sectors_family_name` (`family_id`, `name`),
    KEY `idx_sectors_family_active` (`family_id`, `is_active`, `sort_order`),
    CONSTRAINT `fk_sectors_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `kpi_definitions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NULL COMMENT 'NULL = global standardmall, annars familjespecifik',
    `sector_id` INT UNSIGNED NULL COMMENT 'NULL = universellt rådata-KPI för alla bolag',
    `name` VARCHAR(120) NOT NULL,
    `unit` VARCHAR(32) NOT NULL DEFAULT '',
    `extraction_hint` VARCHAR(255) NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_kpi_defs_family_sector` (`family_id`, `sector_id`, `sort_order`),
    CONSTRAINT `fk_kpi_defs_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_kpi_defs_sector` FOREIGN KEY (`sector_id`) REFERENCES `sectors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `family_assets` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `global_asset_id` INT UNSIGNED NULL,
    `parent_asset_id` INT UNSIGNED NULL COMMENT 'Sammanlänkar historiska ISIN-byten/splits/dotterinstrument till aktiv moderpost',
    `underlying_asset_id` INT UNSIGNED NULL COMMENT 'Kopplar certifikat till underliggande bolag (utan dubbelräkning)',
    `exposure_direction` ENUM('LONG', 'INVERSE') NULL,
    `isin` VARCHAR(20) NULL,
    `ticker` VARCHAR(32) NULL,
    `name` VARCHAR(160) NOT NULL,
    `asset_type` ENUM('STOCK', 'FUND', 'ETF', 'BOND', 'CERTIFICATE', 'CORPORATE_ACTION_SUB', 'OTHER') NOT NULL DEFAULT 'STOCK',
    `sector_id` INT UNSIGNED NULL,
    `currency` CHAR(3) NOT NULL DEFAULT 'SEK',
    `market_mic` VARCHAR(16) NULL,
    `country` VARCHAR(64) NULL,
    `price_symbol` VARCHAR(64) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `status` ENUM('ACTIVE', 'INDIRECT_HOLDING', 'WATCHLIST', 'EXITED', 'DELISTED_FROZEN') NOT NULL DEFAULT 'ACTIVE',
    `search_profile_json` LONGTEXT NULL,
    `search_profile_updated_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_family_assets_family_isin` (`family_id`, `isin`),
    KEY `idx_family_assets_family_parent` (`family_id`, `parent_asset_id`),
    KEY `idx_family_assets_family_underlying` (`family_id`, `underlying_asset_id`),
    KEY `idx_family_assets_family_global` (`family_id`, `global_asset_id`),
    KEY `idx_family_assets_family_status` (`family_id`, `status`),
    KEY `idx_family_assets_sector` (`sector_id`),
    CONSTRAINT `fk_family_assets_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_family_assets_global` FOREIGN KEY (`global_asset_id`) REFERENCES `global_assets` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_family_assets_parent` FOREIGN KEY (`parent_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_family_assets_underlying` FOREIGN KEY (`underlying_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_family_assets_sector` FOREIGN KEY (`sector_id`) REFERENCES `sectors` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `transaction_type_mappings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NULL COMMENT 'NULL = global standardmappning, annars familjeöverskrivning',
    `scope_key` VARCHAR(160) NOT NULL COMMENT 'Idempotent nyckel t.ex. global:AVANZA:kop',
    `institution` VARCHAR(64) NOT NULL DEFAULT 'AVANZA',
    `broker_type_raw` VARCHAR(120) NOT NULL,
    `canonical_behavior_code` VARCHAR(64) NOT NULL,
    `affects_quantity` TINYINT(1) NOT NULL DEFAULT 0,
    `affects_cost_basis` TINYINT(1) NOT NULL DEFAULT 0,
    `affects_cash` TINYINT(1) NOT NULL DEFAULT 0,
    `description` VARCHAR(255) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tx_type_mappings_scope_key` (`scope_key`),
    KEY `idx_tx_type_mappings_family_inst` (`family_id`, `institution`, `broker_type_raw`),
    CONSTRAINT `fk_tx_type_mappings_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `investment_transactions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `account_id` INT UNSIGNED NOT NULL,
    `import_batch_id` INT UNSIGNED NULL,
    `family_asset_id` INT UNSIGNED NULL,
    `transaction_date` DATE NOT NULL,
    `settlement_date` DATE NULL,
    `broker_type_raw` VARCHAR(120) NOT NULL,
    `canonical_behavior_code` VARCHAR(64) NOT NULL,
    `quantity` DECIMAL(18,6) NOT NULL DEFAULT 0.000000,
    `price_native` DECIMAL(18,6) NULL,
    `amount_native` DECIMAL(16,2) NULL,
    `amount_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `manual_cost_basis_sek` DECIMAL(16,2) NULL DEFAULT NULL COMMENT 'Valfritt manuellt anskaffningsvärde i SEK för externa värdepappersinbokningar',
    `fee_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `tax_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `fx_rate` DECIMAL(18,6) NOT NULL DEFAULT 1.000000,
    `currency` CHAR(3) NOT NULL DEFAULT 'SEK',
    `intra_day_seq` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `row_hash` CHAR(64) NOT NULL,
    `is_quarantined` TINYINT(1) NOT NULL DEFAULT 0,
    `quarantine_reason` VARCHAR(255) NULL,
    `raw_row_json` JSON NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_inv_tx_family_row_hash` (`family_id`, `row_hash`),
    KEY `idx_inv_tx_family_acct_date` (`family_id`, `account_id`, `transaction_date`),
    KEY `idx_inv_tx_family_asset_date` (`family_id`, `family_asset_id`, `transaction_date`),
    KEY `idx_inv_tx_family_quarantine` (`family_id`, `is_quarantined`),
    CONSTRAINT `fk_inv_tx_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_inv_tx_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_inv_tx_batch` FOREIGN KEY (`import_batch_id`) REFERENCES `import_batches` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_inv_tx_asset` FOREIGN KEY (`family_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `position_snapshots` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `account_id` INT UNSIGNED NOT NULL,
    `family_asset_id` INT UNSIGNED NOT NULL,
    `snapshot_date` DATE NOT NULL,
    `quantity` DECIMAL(18,6) NOT NULL DEFAULT 0.000000,
    `avg_cost_sek` DECIMAL(18,6) NOT NULL DEFAULT 0.000000,
    `market_price_native` DECIMAL(18,6) NOT NULL DEFAULT 0.000000,
    `fx_rate` DECIMAL(18,6) NOT NULL DEFAULT 1.000000,
    `market_value_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `unrealized_pnl_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `import_batch_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pos_snap_family_acct_asset_date` (`family_id`, `account_id`, `family_asset_id`, `snapshot_date`),
    KEY `idx_pos_snap_family_date` (`family_id`, `snapshot_date`),
    KEY `idx_pos_snap_family_acct_date` (`family_id`, `account_id`, `snapshot_date`),
    CONSTRAINT `fk_pos_snap_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pos_snap_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pos_snap_asset` FOREIGN KEY (`family_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pos_snap_batch` FOREIGN KEY (`import_batch_id`) REFERENCES `import_batches` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `investment_performance_snapshots` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `account_id` INT UNSIGNED NULL COMMENT 'NULL = aggregerat för hela familjens portfölj',
    `snapshot_date` DATE NOT NULL,
    `total_market_value_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `total_cost_basis_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `net_deposits_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `realized_pnl_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `unrealized_pnl_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `dividends_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `fees_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `taxes_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `twr_index` DECIMAL(18,6) NOT NULL DEFAULT 100.000000,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_inv_perf_family_date` (`family_id`, `snapshot_date`),
    KEY `idx_inv_perf_family_acct_date` (`family_id`, `account_id`, `snapshot_date`),
    CONSTRAINT `fk_inv_perf_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_inv_perf_account` FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOMÄN 6 (del 2): Kvartalsrapporter & Analysfiler (Fas 2.1b, 2 tabeller)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `reports` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `family_asset_id` INT UNSIGNED NOT NULL,
    `report_year` SMALLINT UNSIGNED NOT NULL,
    `report_quarter` ENUM('Q1', 'Q2', 'Q3', 'Q4') NOT NULL,
    `ai_analysis_json` LONGTEXT NULL,
    `valuation_currency` VARCHAR(8) NULL,
    `neg_min` DECIMAL(18,4) NULL,
    `neg_max` DECIMAL(18,4) NULL,
    `neutral_min` DECIMAL(18,4) NULL,
    `neutral_max` DECIMAL(18,4) NULL,
    `pos_min` DECIMAL(18,4) NULL,
    `pos_max` DECIMAL(18,4) NULL,
    `generated_analysis_pdf_path` VARCHAR(255) NULL,
    `uploaded_by_user_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reports_family_asset_period` (`family_id`, `family_asset_id`, `report_year`, `report_quarter`),
    KEY `idx_reports_family_asset_sort` (`family_id`, `family_asset_id`, `report_year`, `report_quarter`),
    CONSTRAINT `fk_reports_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reports_asset` FOREIGN KEY (`family_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reports_uploaded_by` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `report_files` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `report_id` INT UNSIGNED NOT NULL,
    `original_file_name` VARCHAR(255) NOT NULL,
    `mime_type` VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
    `stored_file_path` VARCHAR(255) NOT NULL,
    `file_sha256` CHAR(64) NOT NULL,
    `extracted_markdown_text` LONGTEXT NULL,
    `uploaded_by_user_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_report_files_family_sha256` (`family_id`, `file_sha256`),
    KEY `idx_report_files_family_report` (`family_id`, `report_id`),
    CONSTRAINT `fk_report_files_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_report_files_report` FOREIGN KEY (`report_id`) REFERENCES `reports` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_report_files_uploaded_by` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOMÄN 7 (del 1b): Nyheter, Veckobrev & Bolagsanalyser (Fas 2.1c — 6 tabeller)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `news_search_sources` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `family_asset_id` INT UNSIGNED NULL,
    `source_type` ENUM('MANDATORY_URL', 'MACRO_TOPIC') NOT NULL,
    `label` VARCHAR(160) NOT NULL,
    `value_url_or_topic` VARCHAR(500) NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_news_sources_family_type_active` (`family_id`, `source_type`, `is_active`),
    KEY `idx_news_sources_family_asset` (`family_id`, `family_asset_id`),
    CONSTRAINT `fk_news_sources_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_news_sources_asset` FOREIGN KEY (`family_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_news` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `url_hash` CHAR(64) NOT NULL,
    `source_url` VARCHAR(1000) NOT NULL,
    `headline` VARCHAR(300) NOT NULL,
    `news_summary` TEXT NOT NULL,
    `impact_analysis` TEXT NULL,
    `overall_sentiment` ENUM('NEGATIVE', 'NEUTRAL', 'POSITIVE') NOT NULL DEFAULT 'NEUTRAL',
    `published_at` DATETIME NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_asset_news_family_url_hash` (`family_id`, `url_hash`),
    KEY `idx_asset_news_family_published` (`family_id`, `published_at`),
    KEY `idx_asset_news_family_sentiment` (`family_id`, `overall_sentiment`, `published_at`),
    CONSTRAINT `fk_asset_news_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_news_links` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `news_id` INT UNSIGNED NOT NULL,
    `family_asset_id` INT UNSIGNED NULL,
    `matched_entity_or_term` VARCHAR(160) NULL,
    `asset_impact_sentiment` ENUM('NEGATIVE', 'NEUTRAL', 'POSITIVE') NOT NULL DEFAULT 'NEUTRAL',
    `asset_impact_note` TEXT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_asset_news_links_family_asset_news` (`family_id`, `family_asset_id`, `news_id`),
    KEY `idx_asset_news_links_family_news` (`family_id`, `news_id`),
    CONSTRAINT `fk_asset_news_links_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_asset_news_links_news` FOREIGN KEY (`news_id`) REFERENCES `asset_news` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_asset_news_links_asset` FOREIGN KEY (`family_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `weekly_newsletters` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `year_week` VARCHAR(16) NOT NULL,
    `newsletter_date` DATE NOT NULL,
    `macro_summary` TEXT NULL,
    `macro_sentiment` ENUM('NEGATIVE', 'NEUTRAL', 'POSITIVE') NOT NULL DEFAULT 'NEUTRAL',
    `asset_cards_json` LONGTEXT NULL,
    `html_body` LONGTEXT NULL,
    `sent_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_weekly_newsletters_family_week` (`family_id`, `year_week`),
    KEY `idx_weekly_newsletters_family_date` (`family_id`, `newsletter_date`),
    CONSTRAINT `fk_weekly_newsletters_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `asset_analyses` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `family_asset_id` INT UNSIGNED NOT NULL,
    `analysis_date` DATETIME NOT NULL,
    `source` ENUM('ON_DEMAND', 'WEEKLY_NEWSLETTER') NOT NULL DEFAULT 'ON_DEMAND',
    `card_json` LONGTEXT NOT NULL,
    `created_by_user_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_asset_analyses_family_asset_date` (`family_id`, `family_asset_id`, `analysis_date`),
    CONSTRAINT `fk_asset_analyses_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_asset_analyses_asset` FOREIGN KEY (`family_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_asset_analyses_user` FOREIGN KEY (`created_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `family_newsletter_settings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `news_sweep_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `newsletter_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `recipient_mode` ENUM('ALL_ACTIVE', 'SELECTED') NOT NULL DEFAULT 'ALL_ACTIVE',
    `recipient_user_ids_json` LONGTEXT NULL,
    `ai_base_context` TEXT NULL,
    `updated_by_user_id` INT UNSIGNED NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_family_newsletter_settings_family` (`family_id`),
    CONSTRAINT `fk_family_newsletter_settings_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_family_newsletter_settings_user` FOREIGN KEY (`updated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- DOMÄN 7 (del 2): AI-kostnadslogg & Chatt (3 tenant-isolerade tabeller)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `ai_usage_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NULL,
    `workflow_type` ENUM('CATEGORIZE_BATCH', 'ANALYZE_IMPORT_FORMAT', 'IMPORT_TYPE_CLASSIFY', 'EXTRACT_DOCUMENT_ROWS', 'ANALYZE_DOCUMENT_TEMPLATE', 'FINANCE_CHAT', 'VISION_OCR', 'CHAT_SIMPLE', 'CHAT_DEEP', 'REPORT_ANALYSIS', 'NEWS_SWEEP', 'QUARTERLY_REPORT', 'REPORT_REWRITE', 'ENTITY_DISCOVERY', 'DAILY_NEWS_SWEEP', 'WEEKLY_NEWSLETTER', 'SINGLE_ASSET_ANALYSIS', 'PENSION_OPTIMIZE') NOT NULL,
    `model_name` VARCHAR(80) NULL,
    `model_mode` VARCHAR(20) NULL,
    `tokens_in` INT UNSIGNED NOT NULL DEFAULT 0,
    `tokens_out` INT UNSIGNED NOT NULL DEFAULT 0,
    `cost_usd` DECIMAL(12,6) NOT NULL DEFAULT 0.000000,
    `cost_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `fx_usd_sek` DECIMAL(18,6) NOT NULL DEFAULT 10.500000,
    `latency_ms` INT UNSIGNED NULL,
    `status` ENUM('SUCCESS', 'ERROR') NOT NULL DEFAULT 'SUCCESS',
    `error_code` VARCHAR(64) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_ai_usage_family_created` (`family_id`, `created_at`),
    KEY `idx_ai_usage_family_user` (`family_id`, `user_id`, `created_at`),
    KEY `idx_ai_usage_workflow` (`workflow_type`, `created_at`),
    CONSTRAINT `fk_ai_usage_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ai_usage_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `chat_sessions` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `context_family_asset_id` INT UNSIGNED NULL,
    `title` VARCHAR(160) NOT NULL DEFAULT 'Ny chatt',
    `model_mode` ENUM('fast', 'standard', 'deep', 'AUTO', 'SIMPLE') NOT NULL DEFAULT 'standard',
    `total_cost_usd` DECIMAL(12,6) NOT NULL DEFAULT 0.000000,
    `total_cost_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `last_message_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_chat_sessions_family_user` (`family_id`, `user_id`, `last_message_at`),
    KEY `idx_chat_sessions_family_asset` (`family_id`, `context_family_asset_id`),
    CONSTRAINT `fk_chat_sessions_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_chat_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_chat_sessions_context_asset` FOREIGN KEY (`context_family_asset_id`) REFERENCES `family_assets` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `chat_messages` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `family_id` INT UNSIGNED NOT NULL,
    `chat_session_id` BIGINT UNSIGNED NOT NULL,
    `role` ENUM('USER', 'ASSISTANT', 'SYSTEM') NOT NULL,
    `content` MEDIUMTEXT NOT NULL,
    `charts_json` JSON NULL,
    `follow_up_json` JSON NULL,
    `model_used` VARCHAR(80) NULL,
    `model_mode` VARCHAR(20) NULL,
    `tokens_in` INT UNSIGNED NOT NULL DEFAULT 0,
    `tokens_out` INT UNSIGNED NOT NULL DEFAULT 0,
    `cost_usd` DECIMAL(12,6) NOT NULL DEFAULT 0.000000,
    `cost_sek` DECIMAL(16,2) NOT NULL DEFAULT 0.00,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_chat_messages_family_session` (`family_id`, `chat_session_id`, `created_at`),
    CONSTRAINT `fk_chat_messages_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_chat_messages_session` FOREIGN KEY (`chat_session_id`) REFERENCES `chat_sessions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
