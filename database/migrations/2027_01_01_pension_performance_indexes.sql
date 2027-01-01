-- =============================================================================
-- Min Ekonomi — Migrering: Prestandaindex för /pension & portfölj (v2.20.9)
-- =============================================================================
-- Idempotent migrering för MySQL 8.0+ / MariaDB 10.6+ (säker att köra i phpMyAdmin).
-- Säkerställer sammansatta index som eliminerar full-table scans vid /pension:
--   - account_balance_snapshots:        idx_balance_snapshots_acct_date (account_id, snapshot_date)
--   - position_snapshots:               idx_pos_snap_family_acct_date (family_id, account_id, snapshot_date)
--   - investment_performance_snapshots: idx_inv_perf_family_acct_date (family_id, account_id, snapshot_date)
--   - investment_transactions:          idx_inv_tx_family_acct_date (family_id, account_id, transaction_date)
--   - daily_prices:                     uq_daily_prices_asset_date (global_asset_id, price_date)
--   - fx_rates:                         idx_fx_rates_base_date (base_currency, rate_date)
-- =============================================================================

SET @db := DATABASE();

-- 1. account_balance_snapshots (account_id, snapshot_date)
SET @has_idx_bal := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'account_balance_snapshots'
      AND INDEX_NAME = 'idx_balance_snapshots_acct_date'
);
SET @sql_idx_bal := IF(
    @has_idx_bal = 0,
    'ALTER TABLE `account_balance_snapshots` ADD KEY `idx_balance_snapshots_acct_date` (`account_id`, `snapshot_date`)',
    'SELECT ''idx_balance_snapshots_acct_date finns redan'' AS info'
);
PREPARE stmt FROM @sql_idx_bal;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. position_snapshots (family_id, account_id, snapshot_date)
SET @has_idx_pos := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'position_snapshots'
      AND INDEX_NAME = 'idx_pos_snap_family_acct_date'
);
SET @sql_idx_pos := IF(
    @has_idx_pos = 0,
    'ALTER TABLE `position_snapshots` ADD KEY `idx_pos_snap_family_acct_date` (`family_id`, `account_id`, `snapshot_date`)',
    'SELECT ''idx_pos_snap_family_acct_date finns redan'' AS info'
);
PREPARE stmt FROM @sql_idx_pos;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. investment_performance_snapshots (family_id, account_id, snapshot_date)
SET @has_idx_perf := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'investment_performance_snapshots'
      AND INDEX_NAME = 'idx_inv_perf_family_acct_date'
);
SET @sql_idx_perf := IF(
    @has_idx_perf = 0,
    'ALTER TABLE `investment_performance_snapshots` ADD KEY `idx_inv_perf_family_acct_date` (`family_id`, `account_id`, `snapshot_date`)',
    'SELECT ''idx_inv_perf_family_acct_date finns redan'' AS info'
);
PREPARE stmt FROM @sql_idx_perf;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. investment_transactions (family_id, account_id, transaction_date)
SET @has_idx_tx := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'investment_transactions'
      AND INDEX_NAME = 'idx_inv_tx_family_acct_date'
);
SET @sql_idx_tx := IF(
    @has_idx_tx = 0,
    'ALTER TABLE `investment_transactions` ADD KEY `idx_inv_tx_family_acct_date` (`family_id`, `account_id`, `transaction_date`)',
    'SELECT ''idx_inv_tx_family_acct_date finns redan'' AS info'
);
PREPARE stmt FROM @sql_idx_tx;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. daily_prices (global_asset_id, price_date) — finns normalt som uq_daily_prices_asset_date
SET @has_idx_dp := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'daily_prices'
      AND INDEX_NAME IN ('uq_daily_prices_asset_date', 'idx_daily_prices_asset_date')
);
SET @sql_idx_dp := IF(
    @has_idx_dp = 0,
    'ALTER TABLE `daily_prices` ADD KEY `idx_daily_prices_asset_date` (`global_asset_id`, `price_date`)',
    'SELECT ''daily_prices (global_asset_id, price_date) finns redan'' AS info'
);
PREPARE stmt FROM @sql_idx_dp;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 6. fx_rates (base_currency, rate_date)
SET @has_idx_fx := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'fx_rates'
      AND INDEX_NAME = 'idx_fx_rates_base_date'
);
SET @sql_idx_fx := IF(
    @has_idx_fx = 0,
    'ALTER TABLE `fx_rates` ADD KEY `idx_fx_rates_base_date` (`base_currency`, `rate_date`)',
    'SELECT ''idx_fx_rates_base_date finns redan'' AS info'
);
PREPARE stmt FROM @sql_idx_fx;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT 'Pensions- och portföljindex verifierade' AS status;
