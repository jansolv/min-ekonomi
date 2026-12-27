-- =============================================================================
-- Min Ekonomi v2.5.1 — Korrigering av global seed för polymorf `övrigt`
-- Kompatibel med MySQL 8.0+ och MariaDB 10.6+ (idempotent, körbar i phpMyAdmin)
--
-- Ändringar:
--   Uppdaterar global standardmappning för `övrigt` (`family_id IS NULL`) från
--   EXPENSE_OR_TAX till SECURITY_QTY_ADJUST (rad-smart polymorf resolver i PHP
--   hanterar därefter övriga fall med belopp/antal automatiskt).
--   Bevarar eventuella rader som manuellt satts till source = 'USER_MANUAL'.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

INSERT INTO `import_type_mappings`
    (`family_id`, `profile_id`, `scope_key`, `raw_type_normalized`, `raw_type_sample`, `primitive_code`, `source`, `confidence`, `ai_reason`)
VALUES
    (NULL, NULL, 'global:any:övrigt', 'övrigt', 'Övrigt', 'SECURITY_QTY_ADJUST', 'GLOBAL_SEED', 100, 'Standardmappning (polymorf): värdepappershändelse eller kassaflöde beroende på radens belopp/antal')
ON DUPLICATE KEY UPDATE
    `raw_type_sample` = IF(`source` = 'USER_MANUAL', `raw_type_sample`, VALUES(`raw_type_sample`)),
    `primitive_code`  = IF(`source` = 'USER_MANUAL', `primitive_code`,  VALUES(`primitive_code`)),
    `confidence`      = IF(`source` = 'USER_MANUAL', `confidence`,      VALUES(`confidence`)),
    `ai_reason`       = IF(`source` = 'USER_MANUAL', `ai_reason`,       VALUES(`ai_reason`)),
    `updated_at`      = IF(`source` = 'USER_MANUAL', `updated_at`,      CURRENT_TIMESTAMP);

UPDATE `import_type_mappings`
SET `primitive_code` = 'SECURITY_QTY_ADJUST',
    `ai_reason`      = 'Standardmappning (polymorf): värdepappershändelse eller kassaflöde beroende på radens belopp/antal',
    `updated_at`     = CURRENT_TIMESTAMP
WHERE `raw_type_normalized` = 'övrigt'
  AND `family_id` IS NULL
  AND `source` <> 'USER_MANUAL';
