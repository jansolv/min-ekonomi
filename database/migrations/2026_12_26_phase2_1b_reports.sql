-- =============================================================================
-- Min Ekonomi — Migrering Fas 2.1b: Kvartalsrapporter & Rapportfiler
-- Kompatibel med MySQL 8.0+ och MariaDB 10.6+ (InnoDB, utf8mb4_unicode_ci)
--
-- Körs EFTER 2026_12_26_phase2_1a_investment_core.sql i phpMyAdmin på Miss Hosting.
-- Idempotent: kan köras om utan fel.
-- OBS: families.id, users.id och family_assets.id är INT UNSIGNED i Min Ekonomi.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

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
