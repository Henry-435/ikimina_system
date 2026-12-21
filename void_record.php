<?php
// ======================================================================
// Universal Void Record Handler (Admin Only)
// Sets is_void = 1 with a required reason. Preserves historical records.
// ======================================================================

$pageTitle = 'Void Record - Ikimina';
$activePage = 'dashboard';

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/loan_interest.php';

require_admin();

$currentUser = current_user();
$type = filter_input(INPUT_GET, 'type', FILTER_SANITIZE_STRING) ?? (filter_input(INPUT_POST, 'type', FILTER_SANITIZE_STRING) ?? '');
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?? (filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT) ?? 0);

$allowedTypes = ['transaction', 'loan', 'repayment', 'transfer', 'share', 'kogosha_collection'];
if (!in_array($type, $allowedTypes, true) || $id < 1) {
    header("Location: index.php");
    exit;
}

$errorMessage = '';
$recordInfo = null;
$redirectUrl = 'index.php';

// Optional safe return URL (internal pages only)
$return = trim((string)($_GET['return'] ?? $_POST['return'] ?? ''));
if ($return !== '' && preg_match('/^[a-zA-Z0-9_]+\.php(\?[a-zA-Z0-9_=&-]+)?$/', $return)) {
    $redirectUrl = $return;
}

// Fetch target record details for preview
switch ($type) {
    case 'transaction':
        $stmt = $conn->prepare("
            SELECT t.*, s.source_name, c.category_name, a.account_name
            FROM transactions t
            LEFT JOIN income_sources s ON t.source_id = s.id
            LEFT JOIN expense_categories c ON t.expense_category_id = c.id
            LEFT JOIN financial_accounts a ON t.account_id = a.id
            WHERE t.id = ?
        ");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $recordInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($recordInfo) {
            $redirectUrl = ($recordInfo['transaction_type'] === 'INCOME') ? 'income.php' : 'expenses.php';
        }
        break;

    case 'loan':
        $stmt = $conn->prepare("
            SELECT l.*, m.full_name, im.full_name AS insurer_name, a.account_name
            FROM loans l
            INNER JOIN members m ON l.member_id = m.id
            LEFT JOIN members im ON l.insurer_member_id = im.id
            LEFT JOIN financial_accounts a ON l.disbursement_account_id = a.id
            WHERE l.id = ?
        ");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $recordInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $redirectUrl = 'loans.php';
        break;

    case 'repayment':
        $stmt = $conn->prepare("
            SELECT r.*, m.full_name, a.account_name
            FROM repayments r
            INNER JOIN loans l ON r.loan_id = l.id
            INNER JOIN members m ON l.member_id = m.id
            LEFT JOIN financial_accounts a ON r.account_id = a.id
            WHERE r.id = ?
        ");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $recordInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $redirectUrl = 'repayments.php';
        break;

    case 'transfer':
        $stmt = $conn->prepare("
            SELECT tr.*, f.account_name AS from_account, t.account_name AS to_account
            FROM transfers tr
            INNER JOIN financial_accounts f ON tr.from_account_id = f.id
            INNER JOIN financial_accounts t ON tr.to_account_id = t.id
            WHERE tr.id = ?
        ");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $recordInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $redirectUrl = 'transfers.php';
        break;

    case 'share':
        $stmt = $conn->prepare("
            SELECT ms.*, m.full_name, a.account_name
            FROM member_shares ms
            INNER JOIN members m ON ms.member_id = m.id
            LEFT JOIN financial_accounts a ON ms.account_id = a.id
            WHERE ms.id = ?
        ");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $recordInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($recordInfo) {
            $redirectUrl = 'member_statement.php?id=' . (int)$recordInfo['member_id'];
        } else {
            $redirectUrl = 'members.php';
        }
        break;

    case 'kogosha_collection':
        $stmt = $conn->prepare("
            SELECT kc.*, m.full_name, COALESCE(m.full_name, kc.receiver_name) AS receiver_label
            FROM kogosha_collections kc
            LEFT JOIN members m ON kc.member_id = m.id
            WHERE kc.id = ?
        ");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $recordInfo = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $redirectUrl = 'kogosha.php';
        break;
}

// If a safe return URL was explicitly provided, respect it.
if ($return !== '' && preg_match('/^[a-zA-Z0-9_]+\.php(\?[a-zA-Z0-9_=&-]+)?$/', $return)) {
    $redirectUrl = $return;
}

if (!$recordInfo) {
    header("Location: index.php");
    exit;
}

if ((int)$recordInfo['is_void'] === 1) {
    $sep = (strpos($redirectUrl, '?') !== false) ? '&' : '?';
    header("Location: {$redirectUrl}{$sep}already_void=1");
    exit;
}

// Process POST Void Action
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $errorMessage = "Security verification failed. Please try again.";
    } else {
        $voidReason = trim($_POST['void_reason'] ?? '');
        if ($voidReason === '') {
            $errorMessage = "A reason is mandatory to void any financial record.";
        } else {
            $userId = $currentUser['id'];

            // Validation for loans: cannot void if non-voided repayments exist
            if ($type === 'loan') {
                $checkRepay = $conn->prepare("SELECT COUNT(*) AS total FROM repayments WHERE loan_id = ? AND is_void = 0");
                $checkRepay->bind_param("i", $id);
                $checkRepay->execute();
                $repayCount = (int)$checkRepay->get_result()->fetch_assoc()['total'];
                $checkRepay->close();

                if ($repayCount > 0) {
                    $errorMessage = "Cannot void this loan because active repayments exist for it. Please void the repayments first.";
                }
            }

            // Validation for kogosha collection: cannot void if active instalment transactions exist
            if ($type === 'kogosha_collection' && $errorMessage === '') {
                $checkTx = $conn->prepare("SELECT COUNT(*) AS total FROM transactions WHERE kogosha_collection_id = ? AND is_void = 0");
                $checkTx->bind_param("i", $id);
                $checkTx->execute();
                $txCount = (int)$checkTx->get_result()->fetch_assoc()['total'];
                $checkTx->close();

                if ($txCount > 0) {
                    $errorMessage = "Cannot void this Kogosha collection because active instalment payments exist. Please void the instalment transactions first.";
                }
            }

            if ($errorMessage === '') {
                $tableMap = [
                    'transfer' => 'transfers',
                    'transaction' => 'transactions',
                    'loan' => 'loans',
                    'repayment' => 'repayments',
                    'share' => 'member_shares',
                    'kogosha_collection' => 'kogosha_collections',
                ];
                $table = $tableMap[$type] ?? '';
                if ($table === '') {
                    $errorMessage = 'Invalid record type.';
                }
            }

            if ($errorMessage === '') {
                try {
                    $conn->begin_transaction();

                    if ($type === 'repayment') {
                        // Lock repayment row
                        $rStmt = $conn->prepare("SELECT id, loan_id, amount, interest_part, principal_part, is_void FROM repayments WHERE id = ? FOR UPDATE");
                        $rStmt->bind_param("i", $id);
                        $rStmt->execute();
                        $repRow = $rStmt->get_result()->fetch_assoc();
                        $rStmt->close();
                        if (!$repRow || (int)$repRow['is_void'] === 1) {
                            throw new Exception('Repayment not found or already voided.');
                        }

                        // Lock loan
                        $lStmt = $conn->prepare("SELECT id, total_due, due_date, interest_model FROM loans WHERE id = ? FOR UPDATE");
                        $loanId = (int)$repRow['loan_id'];
                        $lStmt->bind_param("i", $loanId);
                        $lStmt->execute();
                        $loanRow = $lStmt->get_result()->fetch_assoc();
                        $lStmt->close();
                        if (!$loanRow) {
                            throw new Exception('Loan not found.');
                        }

                        $upStmt = $conn->prepare("UPDATE repayments SET is_void = 1, void_reason = ?, voided_by = ?, voided_at = NOW() WHERE id = ? AND is_void = 0");
                        $upStmt->bind_param("sii", $voidReason, $userId, $id);
                        $upStmt->execute();
                        $affected = $upStmt->affected_rows;
                        $upStmt->close();
                        if ($affected < 1) {
                            throw new Exception('Unable to void repayment.');
                        }

                        $model = loan_interest_normalize_model($loanRow['interest_model'] ?? 'UPFRONT');
                        $interestPart = round((float)($repRow['interest_part'] ?? 0), 2);
                        if ($model === 'MONTHLY' && $interestPart > 0) {
                            loan_interest_reverse_payment($conn, $loanId, $interestPart);
                        }

                        // Recalculate loan status
                        $sumStmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) AS paid FROM repayments WHERE loan_id = ? AND is_void = 0");
                        $sumStmt->bind_param("i", $loanId);
                        $sumStmt->execute();
                        $newPaid = round((float)$sumStmt->get_result()->fetch_assoc()['paid'], 2);
                        $sumStmt->close();

                        $newStatus = loan_interest_new_status((float)$loanRow['total_due'], $newPaid, (string)$loanRow['due_date']);
                        $upL = $conn->prepare("UPDATE loans SET status = ? WHERE id = ?");
                        $upL->bind_param("si", $newStatus, $loanId);
                        $upL->execute();
                        $upL->close();
                    } else {
                        $upStmt = $conn->prepare("
                            UPDATE {$table}
                            SET is_void = 1, void_reason = ?, voided_by = ?, voided_at = NOW()
                            WHERE id = ?
                        ");
                        $upStmt->bind_param("sii", $voidReason, $userId, $id);
                        $upStmt->execute();
                        $affected = $upStmt->affected_rows;
                        $upStmt->close();
                        if ($affected < 1) {
                            throw new Exception('Unable to void this record.');
                        }
                    }

                    $conn->commit();
                    log_activity($conn, 'VOID', $type, $id, "Reason: {$voidReason}");

                    $sep = (strpos($redirectUrl, '?') !== false) ? '&' : '?';
                    $suffix = ($type === 'share') ? 'share_voided=1' : 'voided=1';
                    header("Location: {$redirectUrl}{$sep}{$suffix}");
                    exit;
                } catch (Throwable $e) {
                    $conn->rollback();
                    log_app_error('Void failed: ' . $e->getMessage());
                    $errorMessage = "Unable to void this record. " . (($type === 'repayment') ? 'Please try again.' : '');
                    if ($type === 'loan' && strpos($e->getMessage(), 'repayments') !== false) {
                        $errorMessage = $e->getMessage();
                    }
                }
            }
        }
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="card" style="max-width: 650px; margin: 0 auto;">
    <div class="card-title" style="color: var(--danger);">
        <span>⚠️ Void <?= ucfirst($type) ?> Record #<?= (int)$id ?></span>
        <a href="<?= htmlspecialchars($redirectUrl) ?>" class="btn btn-secondary btn-sm">Cancel</a>
    </div>

    <?php if ($errorMessage !== ''): ?>
        <div class="alert alert-error">
            <?= htmlspecialchars($errorMessage) ?>
        </div>
    <?php endif; ?>

    <div class="alert alert-warning" style="display: block; line-height: 1.6;">
        <strong>Notice:</strong> Voiding a record marks it as canceled and removes its amount from all account balances and totals. The record will remain visible in the ledger marked as <code>VOIDED</code> for accountability and honesty.
    </div>

    <!-- Record summary box -->
    <div style="background: var(--bg-subtle); padding: 16px; border-radius: var(--radius-md); margin-bottom: 20px; font-size: 14px;">
        <h4 style="margin-bottom: 8px; color: var(--primary);">Record Details:</h4>
        <?php if ($type === 'transaction'): ?>
            <p><strong>Type:</strong> <?= htmlspecialchars($recordInfo['transaction_type']) ?></p>
            <p><strong>Category/Source:</strong> <?= htmlspecialchars($recordInfo['category_name'] ?? ($recordInfo['source_name'] ?? 'Other')) ?></p>
            <p><strong>Amount:</strong> <?= number_format((float)$recordInfo['amount']) ?> RWF</p>
            <p><strong>Account:</strong> <?= htmlspecialchars($recordInfo['account_name'] ?? '—') ?></p>
            <p><strong>Date:</strong> <?= htmlspecialchars($recordInfo['transaction_date']) ?></p>
            <p><strong>Description:</strong> <?= htmlspecialchars($recordInfo['description'] ?? '—') ?></p>
        <?php elseif ($type === 'loan'): ?>
            <p><strong>Member:</strong> <?= htmlspecialchars($recordInfo['full_name']) ?></p>
            <p><strong>Insurer:</strong> <?= htmlspecialchars($recordInfo['insurer_name'] ?? '—') ?></p>
            <p><strong>Principal:</strong> <?= number_format((float)$recordInfo['principal']) ?> RWF</p>
            <p><strong>Interest:</strong> <?= number_format((float)$recordInfo['interest_amount']) ?> RWF</p>
            <p><strong>Total Due:</strong> <?= number_format((float)$recordInfo['total_due']) ?> RWF</p>
            <p><strong>Disbursement Account:</strong> <?= htmlspecialchars($recordInfo['account_name'] ?? '—') ?></p>
            <p><strong>Loan Date:</strong> <?= htmlspecialchars($recordInfo['loan_date']) ?></p>
        <?php elseif ($type === 'repayment'): ?>
            <p><strong>Member:</strong> <?= htmlspecialchars($recordInfo['full_name']) ?></p>
            <p><strong>Loan ID:</strong> #<?= (int)$recordInfo['loan_id'] ?></p>
            <p><strong>Amount Repaid:</strong> <?= number_format((float)$recordInfo['amount']) ?> RWF</p>
            <p><strong>Receiving Account:</strong> <?= htmlspecialchars($recordInfo['account_name'] ?? '—') ?></p>
            <p><strong>Payment Date:</strong> <?= htmlspecialchars($recordInfo['payment_date']) ?></p>
        <?php elseif ($type === 'transfer'): ?>
            <p><strong>From:</strong> <?= htmlspecialchars($recordInfo['from_account']) ?></p>
            <p><strong>To:</strong> <?= htmlspecialchars($recordInfo['to_account']) ?></p>
            <p><strong>Amount:</strong> <?= number_format((float)$recordInfo['amount']) ?> RWF</p>
            <p><strong>Date:</strong> <?= htmlspecialchars($recordInfo['transfer_date']) ?></p>
        <?php elseif ($type === 'share'): ?>
            <p><strong>Member:</strong> <?= htmlspecialchars($recordInfo['full_name']) ?></p>
            <p><strong>Share Type:</strong> <?= htmlspecialchars($recordInfo['share_type'] ?? '—') ?></p>
            <p><strong>Amount:</strong> <?= number_format((float)$recordInfo['amount']) ?> RWF</p>
            <p><strong>Account:</strong> <?= htmlspecialchars($recordInfo['account_name'] ?? '—') ?></p>
            <p><strong>Share Date:</strong> <?= htmlspecialchars($recordInfo['share_date'] ?? '—') ?></p>
            <p><strong>Notes:</strong> <?= htmlspecialchars($recordInfo['notes'] ?? '—') ?></p>
        <?php elseif ($type === 'kogosha_collection'): ?>
            <p><strong>Receiver:</strong> <?= htmlspecialchars($recordInfo['receiver_label'] ?? '—') ?>
                <?php if ((int)($recordInfo['is_member'] ?? 1) === 0): ?>(Not a member)<?php endif; ?>
            </p>
            <p><strong>Class:</strong> <?= htmlspecialchars($recordInfo['class_name'] ?? '—') ?></p>
            <p><strong>Period:</strong> <?= htmlspecialchars($recordInfo['period_label'] ?? '—') ?></p>
            <p><strong>Students:</strong> <?= (int)($recordInfo['students_count'] ?? 0) ?></p>
            <p><strong>Expected Amount:</strong> <?= number_format((float)($recordInfo['expected_amount'] ?? 0)) ?> RWF</p>
            <p><strong>Notes:</strong> <?= htmlspecialchars($recordInfo['notes'] ?? '—') ?></p>
        <?php endif; ?>
    </div>

    <form method="POST" action="void_record.php?type=<?= urlencode($type) ?>&id=<?= (int)$id ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="type" value="<?= htmlspecialchars($type) ?>">
        <input type="hidden" name="id" value="<?= (int)$id ?>">
        <input type="hidden" name="return" value="<?= htmlspecialchars($return) ?>">

        <div class="form-group" style="margin-bottom: 20px;">
            <label for="void_reason">Reason for Voiding <span class="required">*</span></label>
            <textarea id="void_reason" name="void_reason" rows="3" required
                      placeholder="Explain why this record is being voided (e.g., 'Duplicate entry entered by mistake', 'Wrong amount entered', etc.)..."><?= htmlspecialchars($_POST['void_reason'] ?? '') ?></textarea>
            <span class="input-hint">This reason will be permanently attached to the record for review.</span>
        </div>

        <div style="display: flex; gap: 12px;">
            <button type="submit" class="btn btn-danger">
                Confirm & Void Record
            </button>
            <a href="<?= htmlspecialchars($redirectUrl) ?>" class="btn btn-secondary">
                Cancel
            </a>
        </div>
    </form>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
