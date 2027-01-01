-- =============================================================================
-- Min Ekonomi — Idempotent migrering: Självlärande dokumentmallar (v2.20.0)
-- Utökar import_profiles (5 domäner inkl. PENSION_SNAPSHOT, PDF_AI/OCR_VISION),
-- lägger till matched_profile_id och source_document_enc på import_staging_sessions,
-- samt lägger till ANALYZE_DOCUMENT_TEMPLATE i ai_usage_logs.workflow_type.
-- Kompatibel med MySQL 8.0+ / MariaDB 10.6+ (phpMyAdmin på Miss Hosting).
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. Säkerställ att import_profiles.file_kind stöder PDF_AI och OCR_VISION
SET @sql_ip_file_kind := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE `import_profiles` MODIFY COLUMN `file_kind` ENUM(''CSV'', ''XLSX'', ''PDF_TEXT'', ''PDF_AI'', ''OCR_VISION'') NOT NULL DEFAULT ''CSV''',
        'SELECT 1'
    )
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'import_profiles'
      AND COLUMN_NAME = 'file_kind'
      AND COLUMN_TYPE LIKE '%''PDF_AI''%'
      AND COLUMN_TYPE LIKE '%''OCR_VISION''%'
);
PREPARE stmt FROM @sql_ip_file_kind;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Utöka import_profiles.target_domain med PENSION_SNAPSHOT
SET @sql_ip_domain := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE `import_profiles` MODIFY COLUMN `target_domain` ENUM(''BANK_TRANSACTIONS'', ''INVESTMENT_TRANSACTIONS'', ''INVESTMENT_POSITIONS'', ''ACCOUNT_BALANCES'', ''PENSION_SNAPSHOT'') NOT NULL',
        'SELECT 1'
    )
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'import_profiles'
      AND COLUMN_NAME = 'target_domain'
      AND COLUMN_TYPE LIKE '%''PENSION_SNAPSHOT''%'
);
PREPARE stmt FROM @sql_ip_domain;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Lägg till import_staging_sessions.matched_profile_id om kolumnen saknas
SET @has_matched_profile_id := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'import_staging_sessions'
      AND COLUMN_NAME = 'matched_profile_id'
);
SET @sql_iss_matched_col := IF(
    @has_matched_profile_id = 0,
    'ALTER TABLE `import_staging_sessions` ADD COLUMN `matched_profile_id` INT UNSIGNED NULL AFTER `file_kind`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_iss_matched_col;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Index på import_staging_sessions.matched_profile_id
SET @has_matched_profile_idx := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'import_staging_sessions'
      AND INDEX_NAME = 'idx_import_staging_sessions_profile'
);
SET @sql_iss_matched_idx := IF(
    @has_matched_profile_idx = 0,
    'ALTER TABLE `import_staging_sessions` ADD KEY `idx_import_staging_sessions_profile` (`matched_profile_id`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_iss_matched_idx;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- FK på import_staging_sessions.matched_profile_id -> import_profiles(id)
SET @has_matched_profile_fk := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'import_staging_sessions'
      AND CONSTRAINT_NAME = 'fk_import_staging_sessions_profile'
);
SET @sql_iss_matched_fk := IF(
    @has_matched_profile_fk = 0,
    'ALTER TABLE `import_staging_sessions` ADD CONSTRAINT `fk_import_staging_sessions_profile` FOREIGN KEY (`matched_profile_id`) REFERENCES `import_profiles` (`id`) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql_iss_matched_fk;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. Lägg till import_staging_sessions.source_document_enc LONGTEXT NULL om kolumnen saknas
SET @has_source_doc_enc := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'import_staging_sessions'
      AND COLUMN_NAME = 'source_document_enc'
);
SET @sql_iss_source_doc := IF(
    @has_source_doc_enc = 0,
    'ALTER TABLE `import_staging_sessions` ADD COLUMN `source_document_enc` LONGTEXT NULL COMMENT ''AES-256-GCM-krypterad base64-kopia + MIME under pågående granskning/förfining; sätts till NULL vid commit/cancel/expiry'' AFTER `payload_enc`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_iss_source_doc;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. Utöka ai_usage_logs.workflow_type med ANALYZE_DOCUMENT_TEMPLATE
SET @sql_ai_wf_enum := (
    SELECT IF(
        COUNT(*) = 0,
        'ALTER TABLE `ai_usage_logs` MODIFY COLUMN `workflow_type` ENUM(''CATEGORIZE_BATCH'', ''ANALYZE_IMPORT_FORMAT'', ''IMPORT_TYPE_CLASSIFY'', ''EXTRACT_DOCUMENT_ROWS'', ''ANALYZE_DOCUMENT_TEMPLATE'', ''FINANCE_CHAT'', ''VISION_OCR'', ''CHAT_SIMPLE'', ''CHAT_DEEP'', ''REPORT_ANALYSIS'', ''NEWS_SWEEP'', ''QUARTERLY_REPORT'', ''REPORT_REWRITE'', ''ENTITY_DISCOVERY'', ''DAILY_NEWS_SWEEP'', ''WEEKLY_NEWSLETTER'', ''SINGLE_ASSET_ANALYSIS'') NOT NULL',
        'SELECT 1'
    )
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'ai_usage_logs'
      AND COLUMN_NAME = 'workflow_type'
      AND COLUMN_TYPE LIKE '%''ANALYZE_DOCUMENT_TEMPLATE''%'
);
PREPARE stmt FROM @sql_ai_wf_enum;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET FOREIGN_KEY_CHECKS = 1;
