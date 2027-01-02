-- =============================================================================
-- Min Ekonomi — Idempotent migrering: Alternativa uttagsplaner (Scenarier)
-- och AI-pensionsoptimerare (v2.24.0)
-- Datum: 2027-01-02
-- Säker att köra flera gånger i phpMyAdmin på Miss Hosting (MySQL 8.0 / MariaDB 10.6).
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 1. Ny tabell: pension_scenarios
-- -----------------------------------------------------------------------------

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

-- -----------------------------------------------------------------------------
-- 2. Ny tabell: pension_scenario_account_overrides
-- -----------------------------------------------------------------------------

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

-- -----------------------------------------------------------------------------
-- 3. Utöka ai_usage_logs.workflow_type med 'PENSION_OPTIMIZE'
-- -----------------------------------------------------------------------------

SET @has_enum := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'ai_usage_logs'
      AND COLUMN_NAME = 'workflow_type'
      AND COLUMN_TYPE LIKE '%''PENSION_OPTIMIZE''%'
);
SET @sql := IF(
    @has_enum = 0,
    'ALTER TABLE `ai_usage_logs` MODIFY COLUMN `workflow_type` ENUM(''CATEGORIZE_BATCH'', ''ANALYZE_IMPORT_FORMAT'', ''IMPORT_TYPE_CLASSIFY'', ''EXTRACT_DOCUMENT_ROWS'', ''ANALYZE_DOCUMENT_TEMPLATE'', ''FINANCE_CHAT'', ''VISION_OCR'', ''CHAT_SIMPLE'', ''CHAT_DEEP'', ''REPORT_ANALYSIS'', ''NEWS_SWEEP'', ''QUARTERLY_REPORT'', ''REPORT_REWRITE'', ''ENTITY_DISCOVERY'', ''DAILY_NEWS_SWEEP'', ''WEEKLY_NEWSLETTER'', ''SINGLE_ASSET_ANALYSIS'', ''PENSION_OPTIMIZE'') NOT NULL',
    'SELECT ''ai_usage_logs.workflow_type innehåller redan PENSION_OPTIMIZE'''
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
