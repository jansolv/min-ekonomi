-- =============================================================================
-- Min Ekonomi — Idempotent migrering: Parregler (PAIR_BY_AMOUNT) (v2.7.0)
-- Utökar categorization_rules med rule_mode, secondary_category_id och
-- pair_window_days så att par av transaktioner med identisk beskrivning kan
-- kategoriseras efter relativt absolutbelopp (störst / lägst).
-- Kompatibel med MySQL 8.0+ / MariaDB 10.6+ (phpMyAdmin på Miss Hosting).
-- Alla FK-typer matchar INT UNSIGNED i database/schema.sql.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. Lägg till rule_mode ENUM('SINGLE', 'PAIR_BY_AMOUNT') NOT NULL DEFAULT 'SINGLE'
SET @has_rule_mode_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categorization_rules'
      AND COLUMN_NAME = 'rule_mode'
);
SET @sql_rule_mode_col := IF(
    @has_rule_mode_col = 0,
    'ALTER TABLE `categorization_rules` ADD COLUMN `rule_mode` ENUM(''SINGLE'', ''PAIR_BY_AMOUNT'') NOT NULL DEFAULT ''SINGLE'' AFTER `pattern`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_rule_mode_col;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Lägg till secondary_category_id INT UNSIGNED NULL (för lägre beloppet)
SET @has_secondary_cat_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categorization_rules'
      AND COLUMN_NAME = 'secondary_category_id'
);
SET @sql_secondary_cat_col := IF(
    @has_secondary_cat_col = 0,
    'ALTER TABLE `categorization_rules` ADD COLUMN `secondary_category_id` INT UNSIGNED NULL AFTER `target_category_id`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_secondary_cat_col;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Lägg till pair_window_days TINYINT UNSIGNED NOT NULL DEFAULT 0
SET @has_pair_window_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categorization_rules'
      AND COLUMN_NAME = 'pair_window_days'
);
SET @sql_pair_window_col := IF(
    @has_pair_window_col = 0,
    'ALTER TABLE `categorization_rules` ADD COLUMN `pair_window_days` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `secondary_category_id`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_pair_window_col;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. Lägg till index idx_cat_rules_family_mode (family_id, is_active, rule_mode, priority)
SET @has_mode_idx := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categorization_rules'
      AND INDEX_NAME = 'idx_cat_rules_family_mode'
);
SET @sql_mode_idx := IF(
    @has_mode_idx = 0,
    'ALTER TABLE `categorization_rules` ADD KEY `idx_cat_rules_family_mode` (`family_id`, `is_active`, `rule_mode`, `priority`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_mode_idx;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. Lägg till FK fk_cat_rules_secondary_cat (ON DELETE SET NULL)
SET @has_secondary_cat_fk := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categorization_rules'
      AND CONSTRAINT_NAME = 'fk_cat_rules_secondary_cat'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @sql_secondary_cat_fk := IF(
    @has_secondary_cat_fk = 0,
    'ALTER TABLE `categorization_rules` ADD CONSTRAINT `fk_cat_rules_secondary_cat` FOREIGN KEY (`secondary_category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql_secondary_cat_fk;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET FOREIGN_KEY_CHECKS = 1;
