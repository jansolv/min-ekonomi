-- =============================================================================
-- Min Ekonomi — Idempotent SQL-migrering för Fas 1.5 (v1.0.0):
-- PC-Dashboard, AI-Chatt (finance_chat, krypterade meddelanden) & Live AI-kostnadsvy
-- Körs i phpMyAdmin på Miss Hosting (MySQL 8.0+ / MariaDB 10.6+).
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 1. Utöka ai_usage_logs.workflow_type med FINANCE_CHAT
ALTER TABLE `ai_usage_logs`
    MODIFY COLUMN `workflow_type` ENUM(
        'CATEGORIZE_BATCH', 'ANALYZE_IMPORT_FORMAT', 'EXTRACT_DOCUMENT_ROWS',
        'FINANCE_CHAT', 'VISION_OCR', 'CHAT_SIMPLE', 'CHAT_DEEP',
        'REPORT_ANALYSIS', 'NEWS_SWEEP'
    ) NOT NULL;

-- 2. Lägg till ai_usage_logs.model_mode (idempotent)
SET @col_ai_mode := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ai_usage_logs' AND COLUMN_NAME = 'model_mode'
);
SET @sql_ai_mode := IF(
    @col_ai_mode = 0,
    'ALTER TABLE `ai_usage_logs` ADD COLUMN `model_mode` VARCHAR(20) NULL AFTER `model_name`',
    'SELECT 1'
);
PREPARE stmt_ai_mode FROM @sql_ai_mode;
EXECUTE stmt_ai_mode;
DEALLOCATE PREPARE stmt_ai_mode;

-- 3. Utöka chat_sessions.model_mode med fast / standard / deep
ALTER TABLE `chat_sessions`
    MODIFY COLUMN `model_mode` ENUM('fast', 'standard', 'deep', 'AUTO', 'SIMPLE', 'DEEP') NOT NULL DEFAULT 'standard';

-- 4. Lägg till chat_messages.follow_up_json (idempotent)
SET @col_fu := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_messages' AND COLUMN_NAME = 'follow_up_json'
);
SET @sql_fu := IF(
    @col_fu = 0,
    'ALTER TABLE `chat_messages` ADD COLUMN `follow_up_json` JSON NULL AFTER `charts_json`',
    'SELECT 1'
);
PREPARE stmt_fu FROM @sql_fu;
EXECUTE stmt_fu;
DEALLOCATE PREPARE stmt_fu;

-- 5. Lägg till chat_messages.model_mode (idempotent)
SET @col_msg_mode := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_messages' AND COLUMN_NAME = 'model_mode'
);
SET @sql_msg_mode := IF(
    @col_msg_mode = 0,
    'ALTER TABLE `chat_messages` ADD COLUMN `model_mode` VARCHAR(20) NULL AFTER `model_used`',
    'SELECT 1'
);
PREPARE stmt_msg_mode FROM @sql_msg_mode;
EXECUTE stmt_msg_mode;
DEALLOCATE PREPARE stmt_msg_mode;
