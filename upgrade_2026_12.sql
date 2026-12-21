-- ======================================================================
-- Ikimina Management System - Upgrade 2026-12 (Phase 1 MIGRATION ONLY)
-- ======================================================================
-- PURPOSE:
--   Additive schema for F1 Shares, F2 Monthly Loan Interest, F3 Interest
--   Income reporting, F4 Kogosha collections, F5 Import batches.
--   NO DATA IS MODIFIED. NO existing column/table is renamed, dropped,
--   or truncated. Existing rows remain untouched.
--
-- SAFETY:
--   - Idempotent: safe to run twice (IF NOT EXISTS / information_schema
--     guards for indexes and foreign keys).
--   - MariaDB 10.4 / XAMPP compatible.
--   - Run AFTER taking the Phase 0 baseline + DB backup.
--
-- HOW TO RUN (phpMyAdmin):
--   1. Select database ikimina_db.
--   2. Open SQL tab, paste this whole file, click Go.
--   3. Confirm "0 rows affected" style warnings only; no errors.
--   4. Run the Phase 1 verification SQL (given in the delivery report).
-- ======================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------------------
-- F1. MEMBER CAPITAL SHARES (equity, NOT income)
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `member_shares` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `member_id` int(11) NOT NULL,
  `amount` decimal(15,2) NOT NULL,
  `share_date` date NOT NULL,
  `account_id` int(11) NOT NULL,
  `share_type` enum('INITIAL','ADDITIONAL') NOT NULL DEFAULT 'INITIAL',
  `notes` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `is_void` tinyint(1) NOT NULL DEFAULT 0,
  `void_reason` varchar(255) DEFAULT NULL,
  `voided_by` int(11) DEFAULT NULL,
  `voided_at` datetime DEFAULT NULL,
  `import_batch_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_member_shares_member` (`member_id`),
  KEY `idx_member_shares_account` (`account_id`),
  KEY `idx_member_shares_void` (`is_void`),
  KEY `idx_member_shares_type` (`share_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ----------------------------------------------------------------------
-- F2. MONTHLY LOAN INTEREST
-- ----------------------------------------------------------------------
ALTER TABLE `loans`
  ADD COLUMN IF NOT EXISTS `interest_model` enum('UPFRONT','MONTHLY') NOT NULL DEFAULT 'UPFRONT',
  ADD COLUMN IF NOT EXISTS `monthly_rate` decimal(6,3) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `term_months` int(11) DEFAULT NULL;

CREATE TABLE IF NOT EXISTS `loan_interest_schedule` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `loan_id` int(11) NOT NULL,
  `month_no` int(11) NOT NULL,
  `due_date` date NOT NULL,
  `interest_due` decimal(15,2) NOT NULL DEFAULT 0.00,
  `interest_paid` decimal(15,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_loan_interest_schedule_loan_month` (`loan_id`, `month_no`),
  KEY `idx_loan_interest_schedule_loan` (`loan_id`),
  KEY `idx_loan_interest_schedule_due` (`due_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `repayments`
  ADD COLUMN IF NOT EXISTS `interest_part` decimal(15,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS `principal_part` decimal(15,2) NOT NULL DEFAULT 0.00,
  ADD COLUMN IF NOT EXISTS `allocation_method` enum('ACTUAL','LEGACY_ESTIMATE') NOT NULL DEFAULT 'ACTUAL',
  ADD COLUMN IF NOT EXISTS `import_batch_id` int(11) DEFAULT NULL;

-- ----------------------------------------------------------------------
-- F4. KOGOSHA COLLECTIONS (class/period tracking, instalment payments)
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `kogosha_collections` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `member_id` int(11) NOT NULL,
  `class_name` varchar(150) NOT NULL,
  `period_label` varchar(100) NOT NULL,
  `students_count` int(11) NOT NULL,
  `expected_amount` decimal(15,2) NOT NULL,
  `notes` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `is_void` tinyint(1) NOT NULL DEFAULT 0,
  `void_reason` varchar(255) DEFAULT NULL,
  `voided_by` int(11) DEFAULT NULL,
  `voided_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_kogosha_member` (`member_id`),
  KEY `idx_kogosha_void` (`is_void`),
  KEY `idx_kogosha_period` (`period_label`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `transactions`
  ADD COLUMN IF NOT EXISTS `kogosha_collection_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `import_batch_id` int(11) DEFAULT NULL;

-- ----------------------------------------------------------------------
-- F5. IMPORT BATCHES (audit + undo-by-void)
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `import_batches` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `import_type` varchar(50) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_hash` char(64) NOT NULL,
  `rows_total` int(11) NOT NULL DEFAULT 0,
  `rows_ok` int(11) NOT NULL DEFAULT 0,
  `rows_failed` int(11) NOT NULL DEFAULT 0,
  `imported_by` int(11) DEFAULT NULL,
  `imported_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `status` enum('PREVIEW','IMPORTED','ROLLED_BACK','FAILED') NOT NULL DEFAULT 'PREVIEW',
  `notes` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_import_batches_type` (`import_type`),
  KEY `idx_import_batches_hash` (`file_hash`),
  KEY `idx_import_batches_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `members`
  ADD COLUMN IF NOT EXISTS `import_batch_id` int(11) DEFAULT NULL;

-- ----------------------------------------------------------------------
-- Foreign keys (idempotent via information_schema checks)
-- ----------------------------------------------------------------------

-- member_shares -> members
SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints
            WHERE constraint_schema = DATABASE() AND table_name = 'member_shares'
              AND constraint_name = 'fk_member_shares_member' AND constraint_type = 'FOREIGN KEY');
SET @sql := IF(@fk = 0,
  'ALTER TABLE `member_shares` ADD CONSTRAINT `fk_member_shares_member` FOREIGN KEY (`member_id`) REFERENCES `members`(`id`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- member_shares -> financial_accounts
SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints
            WHERE constraint_schema = DATABASE() AND table_name = 'member_shares'
              AND constraint_name = 'fk_member_shares_account' AND constraint_type = 'FOREIGN KEY');
SET @sql := IF(@fk = 0,
  'ALTER TABLE `member_shares` ADD CONSTRAINT `fk_member_shares_account` FOREIGN KEY (`account_id`) REFERENCES `financial_accounts`(`id`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- loan_interest_schedule -> loans
SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints
            WHERE constraint_schema = DATABASE() AND table_name = 'loan_interest_schedule'
              AND constraint_name = 'fk_lis_loan' AND constraint_type = 'FOREIGN KEY');
SET @sql := IF(@fk = 0,
  'ALTER TABLE `loan_interest_schedule` ADD CONSTRAINT `fk_lis_loan` FOREIGN KEY (`loan_id`) REFERENCES `loans`(`id`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- kogosha_collections -> members
SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints
            WHERE constraint_schema = DATABASE() AND table_name = 'kogosha_collections'
              AND constraint_name = 'fk_kogosha_member' AND constraint_type = 'FOREIGN KEY');
SET @sql := IF(@fk = 0,
  'ALTER TABLE `kogosha_collections` ADD CONSTRAINT `fk_kogosha_member` FOREIGN KEY (`member_id`) REFERENCES `members`(`id`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- transactions.kogosha_collection_id -> kogosha_collections
SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints
            WHERE constraint_schema = DATABASE() AND table_name = 'transactions'
              AND constraint_name = 'fk_transactions_kogosha' AND constraint_type = 'FOREIGN KEY');
SET @sql := IF(@fk = 0,
  'ALTER TABLE `transactions` ADD CONSTRAINT `fk_transactions_kogosha` FOREIGN KEY (`kogosha_collection_id`) REFERENCES `kogosha_collections`(`id`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Helpful index for transactions.kogosha_collection_id (idempotent)
SET @idx := (SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'transactions'
               AND index_name = 'idx_transactions_kogosha');
SET @sql := IF(@idx = 0,
  'CREATE INDEX idx_transactions_kogosha ON transactions(kogosha_collection_id)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Helpful indexes for import_batch_id columns (idempotent)
SET @idx := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'transactions' AND index_name = 'idx_transactions_import_batch');
SET @sql := IF(@idx = 0, 'CREATE INDEX idx_transactions_import_batch ON transactions(import_batch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'repayments' AND index_name = 'idx_repayments_import_batch');
SET @sql := IF(@idx = 0, 'CREATE INDEX idx_repayments_import_batch ON repayments(import_batch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'members' AND index_name = 'idx_members_import_batch');
SET @sql := IF(@idx = 0, 'CREATE INDEX idx_members_import_batch ON members(import_batch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'member_shares' AND index_name = 'idx_member_shares_import_batch');
SET @sql := IF(@idx = 0, 'CREATE INDEX idx_member_shares_import_batch ON member_shares(import_batch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------
-- VIEWS (CREATE OR REPLACE). Existing column names/order preserved.
-- New columns are appended at the END only.
-- ----------------------------------------------------------------------

-- financial_summary: same 3 columns, same order. Balance now also adds
-- non-void member shares paid into the account (EQUITY, not income).
CREATE OR REPLACE VIEW `financial_summary` AS
SELECT
    a.id AS account_id,
    a.account_name,
    a.opening_balance
    + COALESCE((SELECT SUM(t.amount) FROM transactions t WHERE t.account_id = a.id AND t.transaction_type = 'INCOME'  AND t.is_void = 0), 0)
    - COALESCE((SELECT SUM(t.amount) FROM transactions t WHERE t.account_id = a.id AND t.transaction_type = 'EXPENSE' AND t.is_void = 0), 0)
    - COALESCE((SELECT SUM(tr.amount) FROM transfers tr WHERE tr.from_account_id = a.id AND tr.is_void = 0), 0)
    + COALESCE((SELECT SUM(tr.amount) FROM transfers tr WHERE tr.to_account_id   = a.id AND tr.is_void = 0), 0)
    - COALESCE((SELECT SUM(l.principal) FROM loans l WHERE l.disbursement_account_id = a.id AND l.is_void = 0), 0)
    + COALESCE((SELECT SUM(r.amount) FROM repayments r WHERE r.account_id = a.id AND r.is_void = 0), 0)
    + COALESCE((SELECT SUM(ms.amount) FROM member_shares ms WHERE ms.account_id = a.id AND ms.is_void = 0), 0)
    AS current_balance
FROM financial_accounts a;

-- loan_summary: same columns/order as before (no new columns).
CREATE OR REPLACE VIEW `loan_summary` AS
SELECT
    l.id AS loan_id,
    l.member_id,
    m.full_name,
    l.principal,
    l.interest_amount,
    l.total_due,
    l.loan_date,
    l.due_date,
    COALESCE(SUM(CASE WHEN r.is_void = 0 THEN r.amount ELSE 0 END), 0) AS amount_paid,
    GREATEST(l.total_due - COALESCE(SUM(CASE WHEN r.is_void = 0 THEN r.amount ELSE 0 END), 0), 0) AS remaining_balance,
    CASE
        WHEN l.is_void = 1 THEN 'VOIDED'
        WHEN l.total_due <= COALESCE(SUM(CASE WHEN r.is_void = 0 THEN r.amount ELSE 0 END), 0) THEN 'COMPLETED'
        WHEN l.due_date < CURDATE() THEN 'OVERDUE'
        ELSE 'ACTIVE'
    END AS payment_status,
    TO_DAYS(l.due_date) - TO_DAYS(CURDATE()) AS days_remaining
FROM loans l
JOIN members m ON l.member_id = m.id
LEFT JOIN repayments r ON l.id = r.loan_id
WHERE l.is_void = 0
GROUP BY l.id, l.member_id, m.full_name, l.principal, l.interest_amount,
         l.total_due, l.loan_date, l.due_date, l.is_void;

-- overall_financial_summary: original 6 columns preserved in order;
-- 3 new columns appended at END (F1, F3).
CREATE OR REPLACE VIEW `overall_financial_summary` AS
SELECT
    (SELECT COALESCE(SUM(current_balance), 0) FROM financial_summary) AS total_cash_and_bank,
    (SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE transaction_type = 'INCOME'  AND is_void = 0) AS total_income,
    (SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE transaction_type = 'EXPENSE' AND is_void = 0) AS total_expenses,
    (SELECT COALESCE(SUM(total_due), 0) FROM loans WHERE is_void = 0) AS total_loans,
    (SELECT COALESCE(SUM(amount), 0) FROM repayments WHERE is_void = 0) AS total_repaid,
    (SELECT COALESCE(SUM(remaining_balance), 0) FROM loan_summary WHERE payment_status != 'VOIDED') AS outstanding_loans,
    (SELECT COALESCE(SUM(amount), 0) FROM member_shares WHERE is_void = 0) AS total_capital_shares,
    (SELECT COALESCE(SUM(interest_part), 0) FROM repayments WHERE is_void = 0) AS total_loan_interest_income,
    (SELECT COALESCE(SUM(GREATEST(lis.interest_due - lis.interest_paid, 0)), 0)
       FROM loan_interest_schedule lis
       JOIN loans l ON l.id = lis.loan_id
      WHERE l.is_void = 0 AND lis.due_date <= CURDATE()) AS interest_unpaid_due;

SET FOREIGN_KEY_CHECKS = 1;

-- ======================================================================
-- END OF UPGRADE 2026-12
-- ======================================================================
