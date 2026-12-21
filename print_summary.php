<?php
// ======================================================================
// Phase 3 - Printable Association Meeting Summary (A4)
// ----------------------------------------------------------------------
// One-page formal financial sheet for meetings. Uses the shared app
// chrome on screen; @media print hides it automatically.
// ======================================================================

$pageTitle = 'Meeting Summary - Ikimina';
$activePage = 'reports';

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/reports_data.php';

require_login();

$currentUser = current_user();
[$from, $to] = rp_resolve_range($_GET);

$balances = get_all_account_balances($conn);
$cashflow = rp_get_monthly_cashflow($conn, $from, $to);
$loans = rp_get_loans_overview($conn, $from, $to);
$recent = rp_get_recent_activity($conn, $from, $to, 10);

$totals = ['income' => 0.0, 'expenses' => 0.0, 'payouts' => 0.0, 'repayments' => 0.0, 'shares' => 0.0, 'net' => 0.0];
foreach ($cashflow as $month) {
    foreach ($totals as $key => $unused) {
        $totals[$key] += (float)($month[$key] ?? 0);
    }
}

$interestReceived = rp_get_interest_received($conn, $from, $to);
$interestDueUnpaid = rp_get_interest_due_unpaid($conn);

$outstanding = 0.0;
$overdue = [];
foreach ($loans as $loan) {
    $outstanding += (float)$loan['remaining_balance'];
    if ($loan['status'] === 'OVERDUE') {
        $overdue[] = $loan;
    }
}

$cashBalance = 0.0;
$bankBalance = 0.0;
foreach ($balances as $account) {
    if (stripos((string)$account['account_name'], 'cash') !== false) {
        $cashBalance += (float)$account['current_balance'];
    } elseif (stripos((string)$account['account_name'], 'bank') !== false) {
        $bankBalance += (float)$account['current_balance'];
    }
}
$totalBalance = 0.0;
foreach ($balances as $account) {
    $totalBalance += (float)$account['current_balance'];
}

$preparedBy = trim((string)($currentUser['full_name'] ?? '')) !== ''
    ? (string)$currentUser['full_name']
    : (string)($currentUser['username'] ?? 'User');
$preparedAt = date('Y-m-d H:i');

require_once __DIR__ . '/includes/header.php';
?>

<!-- Screen-only controls -->
<div class="no-print report-actions-bar">
    <a href="reports.php" class="btn btn-secondary btn-sm">← Back to Reports</a>
    <form method="GET" action="print_summary.php" class="filter-grid print-filter">
        <div class="filter-item">
            <label for="p_from">From Date</label>
            <input type="date" id="p_from" name="from_date" value="<?= htmlspecialchars($from, ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div class="filter-item">
            <label for="p_to">To Date</label>
            <input type="date" id="p_to" name="to_date" value="<?= htmlspecialchars($to, ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div class="filter-actions">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            <button type="button" onclick="window.print()" class="btn btn-success btn-sm">🖨️ Print Summary</button>
        </div>
    </form>
</div>

<div class="card print-sheet">
    <header class="print-sheet-header">
        <div>
            <div class="print-brand">Ikimina Management System</div>
            <h2>Association Meeting - Financial Summary</h2>
            <p class="print-period">Reporting period: <strong><?= htmlspecialchars($from) ?></strong> to <strong><?= htmlspecialchars($to) ?></strong></p>
        </div>
        <div class="print-stamp">
            <span>Prepared by</span>
            <strong><?= htmlspecialchars($preparedBy) ?></strong>
            <span><?= htmlspecialchars($preparedAt) ?></span>
        </div>
    </header>

    <h3 class="print-section-title">1. Current Account Balances</h3>
    <div class="stat-grid print-stat-grid">
        <div class="stat-card">
            <div class="stat-label">Cash Balance</div>
            <div class="stat-value"><?= number_format($cashBalance) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Bank Balance</div>
            <div class="stat-value"><?= number_format($bankBalance) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Total Cash &amp; Bank</div>
            <div class="stat-value"><strong><?= number_format($totalBalance) ?> RWF</strong></div>
        </div>
    </div>

    <h3 class="print-section-title">2. Activity for the Period</h3>
    <div class="stat-grid print-stat-grid">
        <div class="stat-card">
            <div class="stat-label">Income</div>
            <div class="stat-value" style="color: var(--success);"><?= number_format($totals['income']) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Expenses</div>
            <div class="stat-value" style="color: var(--danger);"><?= number_format($totals['expenses']) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Loan Payouts</div>
            <div class="stat-value"><?= number_format($totals['payouts']) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Repayments Received</div>
            <div class="stat-value"><?= number_format($totals['repayments']) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Capital Shares (Equity)</div>
            <div class="stat-value" style="color: #6541a5;"><?= number_format($totals['shares']) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Net Cash Movement</div>
            <div class="stat-value" style="color: <?= $totals['net'] >= 0 ? 'var(--success)' : 'var(--danger)' ?>;">
                <?= number_format($totals['net']) ?> RWF
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Outstanding Loans</div>
            <div class="stat-value" style="color: var(--danger);"><?= number_format($outstanding) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Interest Received (Cash)</div>
            <div class="stat-value" style="color: #0f766e;"><?= number_format($interestReceived) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Interest Due but Unpaid</div>
            <div class="stat-value" style="color: #b45309;"><?= number_format($interestDueUnpaid) ?> RWF</div>
        </div>
    </div>

    <h3 class="print-section-title">3. Recent Transactions (latest 10)</h3>
    <div class="table-wrapper">
        <table class="app-table print-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Ref</th>
                    <th>Type</th>
                    <th>Description</th>
                    <th>Account</th>
                    <th>Debit</th>
                    <th>Credit</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($recent)): ?>
                    <?php foreach ($recent as $entry): ?>
                        <tr>
                            <td><?= htmlspecialchars($entry['entry_date']) ?></td>
                            <td><?= htmlspecialchars($entry['ref_no']) ?></td>
                            <td><?= htmlspecialchars($entry['entry_type']) ?></td>
                            <td><?= htmlspecialchars($entry['description'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($entry['account_name'] ?? '—') ?></td>
                            <td class="amount-expense"><?= $entry['debit'] > 0 ? number_format($entry['debit']) : '—' ?></td>
                            <td class="amount-income"><?= $entry['credit'] > 0 ? number_format($entry['credit']) : '—' ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="empty-td" style="text-align: center; padding: 18px; color: var(--text-muted);">No transactions in this period.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <h3 class="print-section-title">4. Overdue Loans</h3>
    <div class="table-wrapper">
        <table class="app-table print-table">
            <thead>
                <tr>
                    <th>Member</th>
                    <th>Insurer</th>
                    <th>Principal</th>
                    <th>Remaining</th>
                    <th>Due Date</th>
                    <th>Days Overdue</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($overdue)): ?>
                    <?php foreach ($overdue as $loan): ?>
                        <tr>
                            <td><?= htmlspecialchars($loan['full_name']) ?></td>
                            <td><?= $loan['insurer_name'] !== null ? htmlspecialchars($loan['insurer_name']) : '—' ?></td>
                            <td><?= number_format($loan['principal']) ?> RWF</td>
                            <td><strong><?= number_format($loan['remaining_balance']) ?> RWF</strong></td>
                            <td><?= htmlspecialchars($loan['due_date']) ?></td>
                            <td><strong style="color: var(--danger);"><?= (int)$loan['days_overdue'] ?> days</strong></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="empty-td" style="text-align: center; padding: 18px; color: var(--text-muted);">No overdue loans in this period.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="print-signatures">
        <div>Treasurer: ______________________________</div>
        <div>Chairperson: ____________________________</div>
        <div>Date: ___________________________________</div>
    </div>

    <footer class="print-sheet-footer">
        Prepared by <?= htmlspecialchars($preparedBy) ?> (<?= htmlspecialchars($currentUser['username']) ?>) on <?= htmlspecialchars($preparedAt) ?>
        &nbsp;·&nbsp; <?= htmlspecialchars(APP_NAME) ?>
    </footer>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
