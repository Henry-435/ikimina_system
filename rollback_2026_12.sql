-- ======================================================================
-- Ikimina Management System - ROLLBACK 2026-12 (removes ONLY new objects)
-- ======================================================================
-- WARNING:
--   This removes the Phase 1/2-6 objects created by upgrade_2026_12.sql.
--   It WILL DELETE any data stored in the new tables/columns (shares,
--   schedules, import batches, kogosha collections, repayment allocation
--   parts). It does NOT touch original tables' original columns/data.
--
-- ONLY run this if you need to undo the upgrade AND you accept losing
-- data entered into the new features. Prefer restoring the DB backup.
--
-- Run AFTER taking a backup. Run in phpMyAdmin on ikimina_db.
-- ======================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Drop FKs added by the upgrade (MariaDB 10.4-safe, idempotent)
SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND table_name='transactions' AND constraint_name='fk_transactions_kogosha' AND constraint_type='FOREIGN KEY');
SET @sql := IF(@fk>0, 'ALTER TABLE `transactions` DROP FOREIGN KEY `fk_transactions_kogosha`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND table_name='kogosha_collections' AND constraint_name='fk_kogosha_member' AND constraint_type='FOREIGN KEY');
SET @sql := IF(@fk>0, 'ALTER TABLE `kogosha_collections` DROP FOREIGN KEY `fk_kogosha_member`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND table_name='loan_interest_schedule' AND constraint_name='fk_lis_loan' AND constraint_type='FOREIGN KEY');
SET @sql := IF(@fk>0, 'ALTER TABLE `loan_interest_schedule` DROP FOREIGN KEY `fk_lis_loan`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND table_name='member_shares' AND constraint_name='fk_member_shares_account' AND constraint_type='FOREIGN KEY');
SET @sql := IF(@fk>0, 'ALTER TABLE `member_shares` DROP FOREIGN KEY `fk_member_shares_account`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND table_name='member_shares' AND constraint_name='fk_member_shares_member' AND constraint_type='FOREIGN KEY');
SET @sql := IF(@fk>0, 'ALTER TABLE `member_shares` DROP FOREIGN KEY `fk_member_shares_member`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Restore views to their ORIGINAL definitions (pre-upgrade)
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
    AS current_balance
FROM financial_accounts a;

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

CREATE OR REPLACE VIEW `overall_financial_summary` AS
SELECT
    (SELECT COALESCE(SUM(current_balance), 0) FROM financial_summary) AS total_cash_and_bank,
    (SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE transaction_type = 'INCOME'  AND is_void = 0) AS total_income,
    (SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE transaction_type = 'EXPENSE' AND is_void = 0) AS total_expenses,
    (SELECT COALESCE(SUM(total_due), 0) FROM loans WHERE is_void = 0) AS total_loans,
    (SELECT COALESCE(SUM(amount), 0) FROM repayments WHERE is_void = 0) AS total_repaid,
    (SELECT COALESCE(SUM(remaining_balance), 0) FROM loan_summary WHERE payment_status != 'VOIDED') AS outstanding_loans;

-- Drop new tables (data inside them is lost)
DROP TABLE IF EXISTS `loan_interest_schedule`;
DROP TABLE IF EXISTS `member_shares`;
DROP TABLE IF EXISTS `kogosha_collections`;
DROP TABLE IF EXISTS `import_batches`;

-- Remove new columns from existing tables (data inside them is lost).
-- Note: IF EXISTS on DROP COLUMN requires MariaDB 10.0+.
ALTER TABLE `transactions`
  DROP COLUMN IF EXISTS `kogosha_collection_id`,
  DROP COLUMN IF EXISTS `import_batch_id`;

ALTER TABLE `repayments`
  DROP COLUMN IF EXISTS `interest_part`,
  DROP COLUMN IF EXISTS `principal_part`,
  DROP COLUMN IF EXISTS `allocation_method`,
  DROP COLUMN IF EXISTS `import_batch_id`;

ALTER TABLE `loans`
  DROP COLUMN IF EXISTS `interest_model`,
  DROP COLUMN IF EXISTS `monthly_rate`,
  DROP COLUMN IF EXISTS `term_months`,
  DROP COLUMN IF EXISTS `insurer_member_id`;

ALTER TABLE `members`
  DROP COLUMN IF EXISTS `import_batch_id`;

SET FOREIGN_KEY_CHECKS = 1;

-- ======================================================================
-- END OF ROLLBACK 2026-12
-- After rollback, also remove the new PHP files added by Phases 2-6.
-- ======================================================================
