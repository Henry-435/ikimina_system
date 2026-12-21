<?php
// ======================================================================
// Member Statement & Ledger View (Printable)
// Shows member profile, all loans, repayments, and tagged contributions
// ======================================================================

$pageTitle = 'Member Statement - Ikimina';
$activePage = 'members';

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

require_login();

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    header("Location: members.php");
    exit;
}

// Fetch member
$mStmt = $conn->prepare("SELECT * FROM members WHERE id = ?");
$mStmt->bind_param("i", $id);
$mStmt->execute();
$member = $mStmt->get_result()->fetch_assoc();
$mStmt->close();

if (!$member) {
    header("Location: members.php?error=invalid_id");
    exit;
}

$shareMessage = '';
$shareMessageType = '';

// Handle Add Share POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_share'])) {
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf_token($token)) {
        $shareMessage = 'Security verification failed. Please try again.';
        $shareMessageType = 'error';
    } else {
        $amountRaw = trim((string)($_POST['amount'] ?? ''));
        $shareDate = trim((string)($_POST['share_date'] ?? ''));
        $accountId = filter_input(INPUT_POST, 'account_id', FILTER_VALIDATE_INT);
        $shareType = trim((string)($_POST['share_type'] ?? 'INITIAL'));
        $notes = trim((string)($_POST['notes'] ?? ''));

        $amount = is_numeric($amountRaw) ? round((float)$amountRaw, 2) : 0.0;
        $dateObj = DateTime::createFromFormat('Y-m-d', $shareDate);
        $validDate = $dateObj && $dateObj->format('Y-m-d') === $shareDate;
        $allowedTypes = ['INITIAL', 'ADDITIONAL'];

        if ($amount <= 0) {
            $shareMessage = 'Share amount must be greater than zero.';
            $shareMessageType = 'error';
        } elseif (!$validDate) {
            $shareMessage = 'Please enter a valid share date.';
            $shareMessageType = 'error';
        } elseif (!$accountId || $accountId < 1) {
            $shareMessage = 'Please select a valid account.';
            $shareMessageType = 'error';
        } elseif (!in_array($shareType, $allowedTypes, true)) {
            $shareMessage = 'Please select a valid share type.';
            $shareMessageType = 'error';
        } else {
            // Verify account exists
            $accStmt = $conn->prepare('SELECT id FROM financial_accounts WHERE id = ? LIMIT 1');
            if (!$accStmt) {
                log_app_error('member_statement account check prepare failed: ' . $conn->error);
                $shareMessage = 'Unable to save share right now. Please try again.';
                $shareMessageType = 'error';
            } else {
                $accStmt->bind_param('i', $accountId);
                $accStmt->execute();
                $accRow = $accStmt->get_result()->fetch_assoc();
                $accStmt->close();

                if (!$accRow) {
                    $shareMessage = 'Selected account was not found.';
                    $shareMessageType = 'error';
                } else {
                    $userId = (int)($_SESSION['user_id'] ?? 0);
                    $ins = $conn->prepare('
                        INSERT INTO member_shares (member_id, amount, share_date, account_id, share_type, notes, created_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ');
                    if (!$ins) {
                        log_app_error('member_statement share insert prepare failed: ' . $conn->error);
                        $shareMessage = 'Unable to save share right now. Please try again.';
                        $shareMessageType = 'error';
                    } else {
                        $ins->bind_param('idsissi', $id, $amount, $shareDate, $accountId, $shareType, $notes, $userId);
                        if ($ins->execute()) {
                            $newShareId = (int)$ins->insert_id;
                            $ins->close();
                            log_activity($conn, 'CREATE', 'member_share', $newShareId, 'Member #' . $id . ' share ' . $shareType . ' amount ' . number_format($amount, 2, '.', ''));
                            header('Location: member_statement.php?id=' . $id . '&share_saved=1');
                            exit;
                        } else {
                            log_app_error('member_statement share insert failed: ' . $conn->error);
                            $shareMessage = 'Unable to save share right now. Please try again.';
                            $shareMessageType = 'error';
                            $ins->close();
                        }
                    }
                }
            }
        }
    }
}

if (isset($_GET['share_saved'])) {
    $shareMessage = 'Capital share recorded successfully.';
    $shareMessageType = 'success';
} elseif (isset($_GET['share_voided'])) {
    $shareMessage = 'Capital share was voided. Balances were updated.';
    $shareMessageType = 'success';
}

// Fetch loans for this member (including repayments)
$loansQuery = $conn->prepare("
    SELECT 
        l.id, l.principal, l.interest_amount, l.total_due, l.loan_date, l.due_date, l.is_void, l.void_reason,
        a.account_name, im.full_name AS insurer_name,
        COALESCE(SUM(CASE WHEN r.is_void = 0 THEN r.amount ELSE 0 END), 0) AS amount_paid,
        GREATEST(l.total_due - COALESCE(SUM(CASE WHEN r.is_void = 0 THEN r.amount ELSE 0 END), 0), 0) AS remaining_balance,
        CASE
            WHEN l.is_void = 1 THEN 'VOIDED'
            WHEN l.total_due <= COALESCE(SUM(CASE WHEN r.is_void = 0 THEN r.amount ELSE 0 END), 0) THEN 'COMPLETED'
            WHEN l.due_date < CURDATE() THEN 'OVERDUE'
            ELSE 'ACTIVE'
        END AS payment_status
    FROM loans l
    LEFT JOIN financial_accounts a ON l.disbursement_account_id = a.id
    LEFT JOIN members im ON l.insurer_member_id = im.id
    LEFT JOIN repayments r ON l.id = r.loan_id
    WHERE l.member_id = ?
    GROUP BY l.id, l.principal, l.interest_amount, l.total_due, l.loan_date, l.due_date, l.is_void, l.void_reason, a.account_name, im.full_name
    ORDER BY l.loan_date DESC, l.id DESC
");
$loansQuery->bind_param("i", $id);
$loansQuery->execute();
$loans = $loansQuery->get_result();
$loansQuery->close();

// Fetch repayments made by this member
$repayQuery = $conn->prepare("
    SELECT r.id, r.amount, r.payment_date, r.notes, r.is_void, r.void_reason,
           r.loan_id, r.interest_part, r.principal_part, r.allocation_method,
           l.interest_model, a.account_name
    FROM repayments r
    INNER JOIN loans l ON r.loan_id = l.id
    LEFT JOIN financial_accounts a ON r.account_id = a.id
    WHERE l.member_id = ?
    ORDER BY r.payment_date DESC, r.id DESC
");
$repayQuery->bind_param("i", $id);
$repayQuery->execute();
$repayments = $repayQuery->get_result();
$repayQuery->close();

// Fetch member contributions / tagged income transactions (e.g. Umugabane)
$contribQuery = $conn->prepare("
    SELECT t.id, t.amount, t.transaction_date, t.description, t.is_void,
           s.source_name, a.account_name
    FROM transactions t
    LEFT JOIN income_sources s ON t.source_id = s.id
    LEFT JOIN financial_accounts a ON t.account_id = a.id
    WHERE t.member_id = ?
    ORDER BY t.transaction_date DESC, t.id DESC
");
$contribQuery->bind_param("i", $id);
$contribQuery->execute();
$contributions = $contribQuery->get_result();
$contribQuery->close();

// Fetch member capital shares (equity, NOT income)
$sharesQuery = $conn->prepare("
    SELECT ms.id, ms.amount, ms.share_date, ms.share_type, ms.notes, ms.is_void, ms.void_reason,
           a.account_name, u.full_name AS recorded_by_name
    FROM member_shares ms
    LEFT JOIN financial_accounts a ON ms.account_id = a.id
    LEFT JOIN users u ON ms.created_by = u.id
    WHERE ms.member_id = ?
    ORDER BY ms.share_date DESC, ms.id DESC
");
$sharesQuery->bind_param("i", $id);
$sharesQuery->execute();
$shares = $sharesQuery->get_result();
$sharesQuery->close();

// Accounts for share form
$accountsResult = $conn->query("SELECT id, account_name FROM financial_accounts ORDER BY id ASC");
$accounts = [];
if ($accountsResult) {
    while ($a = $accountsResult->fetch_assoc()) {
        $accounts[] = $a;
    }
}

// Calculate member totals
$totalBorrowed = 0.0;
$totalRepaid = 0.0;
$totalOutstanding = 0.0;
$totalContributions = 0.0;
$totalShares = 0.0;
$interestUnpaidDue = 0.0;

if ($loans && $loans->num_rows > 0) {
    while ($l = $loans->fetch_assoc()) {
        if ((int)$l['is_void'] === 0) {
            $totalBorrowed += (float)$l['total_due'];
            $totalRepaid += (float)$l['amount_paid'];
            $totalOutstanding += (float)$l['remaining_balance'];
        }
    }
    $loans->data_seek(0);
}

if ($contributions && $contributions->num_rows > 0) {
    while ($c = $contributions->fetch_assoc()) {
        if ((int)$c['is_void'] === 0) {
            $totalContributions += (float)$c['amount'];
        }
    }
    $contributions->data_seek(0);
}

if ($shares && $shares->num_rows > 0) {
    while ($s = $shares->fetch_assoc()) {
        if ((int)$s['is_void'] === 0) {
            $totalShares += (float)$s['amount'];
        }
    }
    $shares->data_seek(0);
}

// Interest due but unpaid (monthly loans, due schedule rows) - not cash income until paid
$iuStmt = $conn->prepare("
    SELECT COALESCE(SUM(GREATEST(lis.interest_due - lis.interest_paid, 0)), 0) AS unpaid
    FROM loan_interest_schedule lis
    INNER JOIN loans l ON l.id = lis.loan_id
    WHERE l.member_id = ? AND l.is_void = 0 AND l.interest_model = 'MONTHLY' AND lis.due_date <= CURDATE()
");
if ($iuStmt) {
    $iuStmt->bind_param('i', $id);
    $iuStmt->execute();
    $iuRow = $iuStmt->get_result()->fetch_assoc();
    $iuStmt->close();
    $interestUnpaidDue = round((float)($iuRow['unpaid'] ?? 0), 2);
}

require_once __DIR__ . '/includes/header.php';
?>

<!-- Action Bar (Hidden when printed) -->
<div class="no-print" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 10px;">
    <div>
        <a href="members.php" class="btn btn-secondary btn-sm">← Back to Members</a>
    </div>
    <div style="display: flex; gap: 8px;">
        <button type="button" onclick="window.print()" class="btn btn-primary btn-sm">
            🖨️ Print Member Statement
        </button>
        <?php if (is_admin()): ?>
            <a href="edit_member.php?id=<?= (int)$id ?>" class="btn btn-secondary btn-sm">Edit Profile</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($shareMessage !== ''): ?>
    <div class="alert alert-<?= htmlspecialchars($shareMessageType) ?>">
        <?= htmlspecialchars($shareMessage) ?>
    </div>
<?php endif; ?>

<!-- Member Statement Card -->
<div class="card">
    <div style="display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid var(--primary-light); padding-bottom: 16px; margin-bottom: 20px; flex-wrap: wrap; gap: 14px;">
        <div>
            <h2 style="font-size: 22px; color: var(--primary); margin-bottom: 4px;">
                Member Statement: <?= htmlspecialchars($member['full_name']) ?>
            </h2>
            <p style="color: var(--text-muted); font-size: 14px;">
                Member ID: #<?= (int)$member['id'] ?> | Registered: <?= htmlspecialchars(substr($member['created_at'], 0, 10)) ?>
            </p>
        </div>
        <div style="text-align: right; font-size: 13px; color: var(--text-muted);">
            <div><strong>Ikimina Management System</strong></div>
            <div>Statement Date: <?= date('Y-m-d H:i') ?></div>
            <div>Phone: <?= htmlspecialchars($member['phone'] ?? '—') ?></div>
            <div>Address: <?= htmlspecialchars($member['address'] ?? '—') ?></div>
        </div>
    </div>

    <!-- Summary Metrics Grid -->
    <div class="stat-grid" style="margin-bottom: 24px;">
        <div class="stat-card">
            <div class="stat-label">Total Loans (Due)</div>
            <div class="stat-value" style="font-size: 20px;"><?= number_format($totalBorrowed) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Total Repaid</div>
            <div class="stat-value" style="font-size: 20px; color: var(--success);"><?= number_format($totalRepaid) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Current Outstanding Balance</div>
            <div class="stat-value" style="font-size: 20px; color: var(--danger);"><?= number_format($totalOutstanding) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Interest Due but Unpaid</div>
            <div class="stat-value" style="font-size: 20px; color: #b45309;"><?= number_format($interestUnpaidDue) ?> RWF</div>
            <small style="color: var(--text-muted);">Monthly loans (not cash income)</small>
        </div>
        <div class="stat-card">
            <div class="stat-label">Capital Shares (Equity)</div>
            <div class="stat-value" style="font-size: 20px; color: #6541a5;"><?= number_format($totalShares) ?> RWF</div>
            <small style="color: var(--text-muted);">Not income</small>
        </div>
        <div class="stat-card">
            <div class="stat-label">Member Contributions (Income)</div>
            <div class="stat-value" style="font-size: 20px; color: var(--success);"><?= number_format($totalContributions) ?> RWF</div>
        </div>
    </div>

    <!-- Table 1: Loans -->
    <h3 style="font-size: 16px; color: var(--primary); margin-bottom: 12px;">Loans History</h3>
    <div class="table-wrapper" style="margin-bottom: 28px;">
        <table class="app-table responsive-table">
            <thead>
                <tr>
                    <th>Loan #</th>
                    <th>Insurer</th>
                    <th>Issue Date</th>
                    <th>Principal</th>
                    <th>Interest</th>
                    <th>Total Due</th>
                    <th>Paid</th>
                    <th>Remaining</th>
                    <th>Due Date</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($loans && $loans->num_rows > 0): ?>
                    <?php while ($l = $loans->fetch_assoc()): ?>
                        <tr class="<?= (int)$l['is_void'] === 1 ? 'row-voided' : '' ?>">
                            <td data-label="Loan #">#<?= (int)$l['id'] ?></td>
                            <td data-label="Insurer"><?= $l['insurer_name'] !== null ? htmlspecialchars($l['insurer_name']) : '—' ?></td>
                            <td data-label="Issue Date"><?= htmlspecialchars($l['loan_date']) ?></td>
                            <td data-label="Principal"><?= number_format((float)$l['principal']) ?> RWF</td>
                            <td data-label="Interest"><?= number_format((float)$l['interest_amount']) ?> RWF</td>
                            <td data-label="Total Due"><strong><?= number_format((float)$l['total_due']) ?> RWF</strong></td>
                            <td data-label="Paid" class="amount-income"><?= number_format((float)$l['amount_paid']) ?> RWF</td>
                            <td data-label="Remaining" class="amount-expense">
                                <?= number_format((float)$l['remaining_balance']) ?> RWF
                            </td>
                            <td data-label="Due Date"><?= htmlspecialchars($l['due_date']) ?></td>
                            <td data-label="Status">
                                <span class="badge badge-<?= htmlspecialchars($l['payment_status']) ?>">
                                    <?= htmlspecialchars($l['payment_status']) ?>
                                </span>
                                <?php if ((int)$l['is_void'] === 1): ?>
                                    <small style="display: block; color: var(--text-muted);">(<?= htmlspecialchars($l['void_reason'] ?? 'Voided') ?>)</small>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="10" class="empty-td" style="text-align: center; padding: 18px; color: var(--text-muted);">
                            No loans recorded for this member.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Table 2: Repayments -->
    <h3 style="font-size: 16px; color: var(--primary); margin-bottom: 12px;">Repayment Records</h3>
    <div class="table-wrapper" style="margin-bottom: 28px;">
        <table class="app-table responsive-table">
            <thead>
                <tr>
                    <th>Receipt #</th>
                    <th>Payment Date</th>
                    <th>Loan #</th>
                    <th>Amount Paid</th>
                    <th>Interest / Principal</th>
                    <th>Account</th>
                    <th>Notes</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($repayments && $repayments->num_rows > 0): ?>
                    <?php while ($r = $repayments->fetch_assoc()): ?>
                        <tr class="<?= (int)$r['is_void'] === 1 ? 'row-voided' : '' ?>">
                            <td data-label="Receipt #">#<?= (int)$r['id'] ?></td>
                            <td data-label="Payment Date"><?= htmlspecialchars($r['payment_date']) ?></td>
                            <td data-label="Loan #">#<?= (int)$r['loan_id'] ?></td>
                            <td data-label="Amount Paid" class="amount-income">
                                + <?= number_format((float)$r['amount']) ?> RWF
                            </td>
                            <td data-label="Interest / Principal">
                                <?php $isMonthly = (($r['interest_model'] ?? 'UPFRONT') === 'MONTHLY'); $ip=(float)($r['interest_part'] ?? 0); $pp=(float)($r['principal_part'] ?? 0); ?>
                                <?php if ($isMonthly || $ip > 0 || $pp > 0): ?>
                                    <small>I: <?= number_format($ip) ?> RWF</small><br><small>P: <?= number_format($pp) ?> RWF</small>
                                <?php else: ?>
                                    <small style="color:var(--text-muted);">—</small>
                                <?php endif; ?>
                            </td>
                            <td data-label="Account"><?= htmlspecialchars($r['account_name'] ?? '—') ?></td>
                            <td data-label="Notes"><?= htmlspecialchars($r['notes'] ?? '—') ?></td>
                            <td data-label="Status">
                                <?php if ((int)$r['is_void'] === 1): ?>
                                    <span class="badge badge-VOIDED">VOIDED</span>
                                <?php else: ?>
                                    <span class="badge badge-COMPLETED">PAID</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="8" class="empty-td" style="text-align: center; padding: 18px; color: var(--text-muted);">
                            No repayments recorded yet for this member.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Table 3: Capital Shares (Equity) -->
    <h3 style="font-size: 16px; color: var(--primary); margin-bottom: 12px;">Capital Shares (Equity) — Imigabane y'Igishoro</h3>
    <p style="color: var(--text-muted); font-size: 13px; margin-bottom: 12px;">Shares are member capital. They increase Cash/Bank balance but are <strong>not income</strong>.</p>

    <div class="card" style="background: var(--bg-subtle); margin-bottom: 18px;">
        <div class="card-title" style="margin-bottom: 12px;">
            <span>+ Record Capital Share</span>
        </div>
        <form method="POST" action="member_statement.php?id=<?= (int)$id ?>" class="form-grid-3">
            <?= csrf_field() ?>
            <input type="hidden" name="add_share" value="1">

            <div class="form-group">
                <label for="share_amount">Amount (RWF) <span class="required">*</span></label>
                <input type="number" id="share_amount" name="amount" min="1" step="0.01" required
                       value="<?= htmlspecialchars($_POST['amount'] ?? '') ?>" placeholder="e.g. 5000">
            </div>

            <div class="form-group">
                <label for="share_date">Share Date <span class="required">*</span></label>
                <input type="date" id="share_date" name="share_date" required
                       value="<?= htmlspecialchars($_POST['share_date'] ?? date('Y-m-d')) ?>">
            </div>

            <div class="form-group">
                <label for="share_type">Share Type <span class="required">*</span></label>
                <select id="share_type" name="share_type" required>
                    <option value="INITIAL" <?= (($_POST['share_type'] ?? '') === 'INITIAL') ? 'selected' : '' ?>>INITIAL (first share)</option>
                    <option value="ADDITIONAL" <?= (($_POST['share_type'] ?? 'ADDITIONAL') === 'ADDITIONAL') ? 'selected' : '' ?>>ADDITIONAL (top up)</option>
                </select>
            </div>

            <div class="form-group">
                <label for="share_account">Received Into Account <span class="required">*</span></label>
                <select id="share_account" name="account_id" required>
                    <option value="">-- Select account --</option>
                    <?php foreach ($accounts as $acc): ?>
                        <option value="<?= (int)$acc['id'] ?>" <?= ((string)($_POST['account_id'] ?? '') === (string)$acc['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($acc['account_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group col-span-2">
                <label for="share_notes">Note (optional)</label>
                <input type="text" id="share_notes" name="notes" maxlength="255"
                       value="<?= htmlspecialchars($_POST['notes'] ?? '') ?>" placeholder="e.g. January capital share">
            </div>

            <div class="form-group col-span-full">
                <button type="submit" class="btn btn-primary"
                        onclick="return confirm('Save this capital share? This will increase the selected account balance (not income).');">
                    Save Capital Share
                </button>
            </div>
        </form>
    </div>

    <div class="table-wrapper" style="margin-bottom: 28px;">
        <table class="app-table responsive-table">
            <thead>
                <tr>
                    <th>Share #</th>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Amount</th>
                    <th>Account</th>
                    <th>Note</th>
                    <th>Status</th>
                    <?php if (is_admin()): ?><th>Action</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if ($shares && $shares->num_rows > 0): ?>
                    <?php while ($s = $shares->fetch_assoc()): ?>
                        <tr class="<?= (int)$s['is_void'] === 1 ? 'row-voided' : '' ?>">
                            <td data-label="Share #">#<?= (int)$s['id'] ?></td>
                            <td data-label="Date"><?= htmlspecialchars($s['share_date']) ?></td>
                            <td data-label="Type"><strong><?= htmlspecialchars($s['share_type']) ?></strong></td>
                            <td data-label="Amount" class="amount-income">+ <?= number_format((float)$s['amount']) ?> RWF</td>
                            <td data-label="Account"><?= htmlspecialchars($s['account_name'] ?? '—') ?></td>
                            <td data-label="Note"><?= htmlspecialchars($s['notes'] ?? '—') ?></td>
                            <td data-label="Status">
                                <?php if ((int)$s['is_void'] === 1): ?>
                                    <span class="badge badge-VOIDED">VOIDED</span>
                                    <small style="display:block;color:var(--text-muted);"><?= htmlspecialchars($s['void_reason'] ?? '') ?></small>
                                <?php else: ?>
                                    <span class="badge badge-COMPLETED">RECORDED</span>
                                <?php endif; ?>
                            </td>
                            <?php if (is_admin()): ?>
                                <td data-label="Action">
                                    <?php if ((int)$s['is_void'] === 0): ?>
                                        <a href="void_record.php?type=share&id=<?= (int)$s['id'] ?>&return=member_statement.php?id=<?= (int)$id ?>" class="btn btn-danger btn-sm">Void</a>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="<?= is_admin() ? '8' : '7' ?>" class="empty-td" style="text-align: center; padding: 18px; color: var(--text-muted);">
                            No capital shares recorded for this member yet.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Table 4: Member Contributions / Income -->
    <h3 style="font-size: 16px; color: var(--primary); margin-bottom: 12px;">Member Savings & Contributions (Income) — Imisanzu / Umugabane</h3>
    <div class="table-wrapper">
        <table class="app-table responsive-table">
            <thead>
                <tr>
                    <th>Transaction #</th>
                    <th>Date</th>
                    <th>Source / Type</th>
                    <th>Amount</th>
                    <th>Account</th>
                    <th>Description</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($contributions && $contributions->num_rows > 0): ?>
                    <?php while ($c = $contributions->fetch_assoc()): ?>
                        <tr class="<?= (int)$c['is_void'] === 1 ? 'row-voided' : '' ?>">
                            <td data-label="Tx #">#<?= (int)$c['id'] ?></td>
                            <td data-label="Date"><?= htmlspecialchars($c['transaction_date']) ?></td>
                            <td data-label="Source"><strong><?= htmlspecialchars($c['source_name'] ?? 'Contribution') ?></strong></td>
                            <td data-label="Amount" class="amount-income">+ <?= number_format((float)$c['amount']) ?> RWF</td>
                            <td data-label="Account"><?= htmlspecialchars($c['account_name'] ?? '—') ?></td>
                            <td data-label="Description"><?= htmlspecialchars($c['description'] ?? '—') ?></td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="empty-td" style="text-align: center; padding: 18px; color: var(--text-muted);">
                            No direct member savings/contributions tagged to this member yet.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
