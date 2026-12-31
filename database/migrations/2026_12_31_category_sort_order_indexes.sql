-- =============================================================================
-- Min Ekonomi — Migrering: Sorteringsindex & initial sort_order (v2.16.0)
-- =============================================================================
-- Idempotent migrering för MySQL 8.0+ / MariaDB 10.6+ (körs i phpMyAdmin).
-- 1. Säkerställer att sort_order finns på category_groups och categories.
-- 2. Lägger till sammansatta sorteringsindex:
--      - category_groups: idx_category_groups_family_order_name (family_id, sort_order, name)
--      - categories:      idx_categories_family_group_order_name (family_id, category_group_id, sort_order, name)
-- 3. Normaliserar/seedar sort_order = 1, 2, 3, ... per family_id respektive
--    (family_id, category_group_id) så nuvarande visningsordning bevaras exakt.
-- =============================================================================

SET @db := DATABASE();

-- 1a. Säkerställ category_groups.sort_order
SET @has_cg_sort := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'category_groups'
      AND COLUMN_NAME = 'sort_order'
);
SET @sql_cg_sort := IF(
    @has_cg_sort = 0,
    'ALTER TABLE `category_groups` ADD COLUMN `sort_order` INT NOT NULL DEFAULT 0 AFTER `color_hex`',
    'SELECT ''category_groups.sort_order finns redan'' AS info'
);
PREPARE stmt FROM @sql_cg_sort;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 1b. Säkerställ categories.sort_order
SET @has_cat_sort := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'categories'
      AND COLUMN_NAME = 'sort_order'
);
SET @sql_cat_sort := IF(
    @has_cat_sort = 0,
    'ALTER TABLE `categories` ADD COLUMN `sort_order` INT NOT NULL DEFAULT 0 AFTER `name`',
    'SELECT ''categories.sort_order finns redan'' AS info'
);
PREPARE stmt FROM @sql_cat_sort;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2a. Index på category_groups (family_id, sort_order, name)
SET @has_cg_idx := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'category_groups'
      AND INDEX_NAME = 'idx_category_groups_family_order_name'
);
SET @sql_cg_idx := IF(
    @has_cg_idx = 0,
    'ALTER TABLE `category_groups` ADD KEY `idx_category_groups_family_order_name` (`family_id`, `sort_order`, `name`)',
    'SELECT ''idx_category_groups_family_order_name finns redan'' AS info'
);
PREPARE stmt FROM @sql_cg_idx;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2b. Index på categories (family_id, category_group_id, sort_order, name)
SET @has_cat_idx := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'categories'
      AND INDEX_NAME = 'idx_categories_family_group_order_name'
);
SET @sql_cat_idx := IF(
    @has_cat_idx = 0,
    'ALTER TABLE `categories` ADD KEY `idx_categories_family_group_order_name` (`family_id`, `category_group_id`, `sort_order`, `name`)',
    'SELECT ''idx_categories_family_group_order_name finns redan'' AS info'
);
PREPARE stmt FROM @sql_cat_idx;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Normalisera sort_order = 1, 2, 3, ... i nuvarande ordning (bevarar exakt befintlig visning)
START TRANSACTION;

UPDATE `category_groups` cg
INNER JOIN (
    SELECT id,
           ROW_NUMBER() OVER (PARTITION BY family_id ORDER BY sort_order ASC, name ASC, id ASC) AS rn
    FROM `category_groups`
) ordered_cg ON ordered_cg.id = cg.id
SET cg.sort_order = ordered_cg.rn;

UPDATE `categories` c
INNER JOIN (
    SELECT id,
           ROW_NUMBER() OVER (PARTITION BY family_id, category_group_id ORDER BY sort_order ASC, name ASC, id ASC) AS rn
    FROM `categories`
) ordered_c ON ordered_c.id = c.id
SET c.sort_order = ordered_c.rn;

COMMIT;

-- Snabb verifiering
SELECT 'category_groups' AS tbl, COUNT(*) AS rows_total, MIN(sort_order) AS min_sort, MAX(sort_order) AS max_sort FROM `category_groups`
UNION ALL
SELECT 'categories' AS tbl, COUNT(*) AS rows_total, MIN(sort_order) AS min_sort, MAX(sort_order) AS max_sort FROM `categories`;
