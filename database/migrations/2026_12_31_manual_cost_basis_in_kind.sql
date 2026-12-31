-- =============================================================================
-- Min Ekonomi — Idempotent migrering: v2.14.0
-- Manuellt anskaffningsvärde (manual_cost_basis_sek) för externa
-- värdepappersinsättningar (in-kind deposits: Inbokning, Värdepappersinsättning
-- samt fristående positiva Övrigt-inlägg med amount_sek = 0).
-- Kompatibel med MySQL 8.0+ / MariaDB 10.6+ (phpMyAdmin på Miss Hosting).
-- Rör aldrig importerat amount_sek eller row_hash.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

SET @has_manual_cb_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'investment_transactions'
      AND COLUMN_NAME = 'manual_cost_basis_sek'
);
SET @sql_manual_cb_col := IF(
    @has_manual_cb_col = 0,
    'ALTER TABLE `investment_transactions` ADD COLUMN `manual_cost_basis_sek` DECIMAL(16,2) NULL DEFAULT NULL COMMENT ''Valfritt manuellt anskaffningsvärde i SEK för externa värdepappersinbokningar (rör aldrig amount_sek/row_hash)'' AFTER `amount_sek`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_manual_cb_col;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
