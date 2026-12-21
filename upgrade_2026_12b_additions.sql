-- ======================================================================
-- Ikimina Management System - Additions 2026-12b
-- ======================================================================
-- PURPOSE:
--   Kogosha: allow a receiver who is NOT an Ikimina member.
--   Loans:   optional Insurer (member who helps repay the loan).
--
-- SAFETY:
--   - Additive only. No DROP, TRUNCATE, or data modification.
--   - The only existing column change is widening kogosha_collections.member_id
--     from NOT NULL to NULL (no values changed, nothing removed).
--   - Idempotent: safe to run more than once.
--   - No CREATE VIEW statements (works on InfinityFree free hosting).
-- ======================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------------------
-- 1) Kogosha: non-member receiver
-- ----------------------------------------------------------------------
ALTER TABLE `kogosha_collections`
  ADD COLUMN IF NOT EXISTS `receiver_name` varchar(150) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `is_member` tinyint(1) NOT NULL DEFAULT 1;

-- Allow NULL member_id so a non-member receiver can be stored.
-- This does not change any existing value.
ALTER TABLE `kogosha_collections` MODIFY COLUMN `member_id` int(11) DEFAULT NULL;

-- ----------------------------------------------------------------------
-- 2) Loans: optional insurer / guarantor member
-- ----------------------------------------------------------------------
ALTER TABLE `loans`
  ADD COLUMN IF NOT EXISTS `insurer_member_id` int(11) DEFAULT NULL;

-- Helpful index for insurer lookups (idempotent)
SET @idx := (SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'loans'
               AND index_name = 'idx_loans_insurer');
SET @sql := IF(@idx = 0,
  'CREATE INDEX idx_loans_insurer ON loans(insurer_member_id)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Foreign key to members (idempotent, optional relationship)
SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints
            WHERE constraint_schema = DATABASE() AND table_name = 'loans'
              AND constraint_name = 'fk_loans_insurer' AND constraint_type = 'FOREIGN KEY');
SET @sql := IF(@fk = 0,
  'ALTER TABLE `loans` ADD CONSTRAINT `fk_loans_insurer` FOREIGN KEY (`insurer_member_id`) REFERENCES `members`(`id`)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET FOREIGN_KEY_CHECKS = 1;

-- ======================================================================
-- END OF ADDITIONS 2026-12b
-- ======================================================================
