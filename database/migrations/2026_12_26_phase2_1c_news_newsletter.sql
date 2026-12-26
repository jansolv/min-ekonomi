-- =============================================================================
-- Min Ekonomi — Idempotent migrering: Fas 2.1c (v1.3.0)
-- Entitetsupptäckt, Dagligt Nyhetssvep, Fredags-veckobrev & On-Demand Analys
-- Kompatibel med MySQL 8.0+ / MariaDB 10.6+ (phpMyAdmin på Miss Hosting)
-- Alla PK/FK för familjer, användare och tillgångar matchar INT UNSIGNED i schema.sql.
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. Nyhetskällor & makroämnen (strikt tenant-isolerad)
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

-- 2. Bolags- och makronyheter (deduplicerade per familj via URL-hash)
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

-- 3. Kopplingar mellan nyheter och familjens tillgångar / makro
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

-- 4. Veckobrev per familj och vecka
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

-- 5. Enskilda bolagsanalyser (On-demand & från veckobrev)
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

-- 6. Familjens nyhets- och veckobrevsinställningar (inkl. ai_base_context förberedd för Fas 2.1d)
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

SET FOREIGN_KEY_CHECKS = 1;
