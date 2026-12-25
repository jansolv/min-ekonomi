-- =============================================================================
-- Min Ekonomi — Idempotent SQL-migrering för Tvåspårsimport (Spår 2):
-- MindStudio `extract_document_rows` för PDF-dokument & skärmdumpar
-- Körs i phpMyAdmin på Miss Hosting (MySQL 8.0+ / MariaDB 10.6+).
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 1. Utöka ai_usage_logs.workflow_type med EXTRACT_DOCUMENT_ROWS
ALTER TABLE `ai_usage_logs`
    MODIFY COLUMN `workflow_type` ENUM(
        'CATEGORIZE_BATCH', 'ANALYZE_IMPORT_FORMAT', 'EXTRACT_DOCUMENT_ROWS',
        'VISION_OCR', 'CHAT_SIMPLE', 'CHAT_DEEP', 'REPORT_ANALYSIS', 'NEWS_SWEEP'
    ) NOT NULL;

-- 2. Utöka import_staging_sessions.file_kind med PDF_AI
ALTER TABLE `import_staging_sessions`
    MODIFY COLUMN `file_kind` ENUM(
        'CSV', 'XLSX', 'PDF_TEXT', 'PDF_AI', 'OCR_VISION'
    ) NOT NULL DEFAULT 'CSV';

-- 3. Utöka import_batches.source_type med AI_DOCUMENT
ALTER TABLE `import_batches`
    MODIFY COLUMN `source_type` ENUM(
        'SKANDIABANKEN_XLSX', 'SKANDIABANKEN_CSV', 'GENERIC_CSV',
        'AVANZA_TRANSACTIONS', 'AVANZA_POSITIONS', 'EXCEL_SEED',
        'VISION_OCR', 'PDF_TEXT', 'ACCOUNT_BALANCES', 'UNIVERSAL_IMPORT',
        'AI_DOCUMENT'
    ) NOT NULL;
