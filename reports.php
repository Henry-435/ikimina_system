<?php
// ======================================================================
// Phase 3 - Financial Reports Centre
// ----------------------------------------------------------------------
// Four date-filtered report tabs, native CSS bar charts and one-click CSV
// downloads. No JavaScript, no chart libraries, no external dependencies.
// ======================================================================

$pageTitle = 'Financial Reports - Ikimina';
$activePage = 'reports';

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/reports_data.php';

require_login();

$currentUser = current_user();

// ----------------------------------------------------------------------
// Filters
// ----------------------------------------------------------------------
[$from, $to] = rp_resolve_range($_GET);

$tabs = [
    'cashflow'   => '📊 Monthly Cash Flow',
    'expenses'   => '🥧 Expense Breakdown',
    'statements' => '📒 Account Statements',
    'loans'      => '📑 Loans Overview',
];
$tab = (string)($_GET['tab'] ?? 'cashflow');
if (!array_key_exists($tab, $tabs)) {
    $tab = 'cashflow';
}

$accounts = rp_get_accounts($conn);
$accountId = filter_input(INPUT_GET, 'account_id', FILTER_VALIDATE_INT);
$accountId = ($accountId && rp_find_account($accounts, (int)$accountId))
    ? (int)$accountId
    : (int)($accounts[0]['id'] ?? 0);

$baseParams = [
    'from_date'  => $from,
    'to_date'    => $to,
    'account_id' => $accountId,
];

/** Build a link inside this reports page while preserving all filters. */
function reports_link(array $base, array $extra = []): string {
    return 'reports.php?' . http_build_query(array_merge($base, $extra));
}

/** Build a CSV export link while preserving all filters. */
function export_link(array $base, string $type): string {
    return 'export_csv.php?' . http_build_query(array_merge($base, ['type' => $type]));
}

// ----------------------------------------------------------------------
// Report data (all voided records are excluded by the helpers)
// ----------------------------------------------------------------------
$cashflow = rp_get_monthly_cashflow($conn, $from, $to);
$expenseCategories = rp_get_expense_breakdown($conn, $from, $to);
$statement = rp_get_account_statement($conn, $accountId, $from, $to);
$loans = rp_get_loans_overview($conn, $from, $to);

$totals = [
    'income'     => 0.0,
    'expenses'   => 0.0,
    'payouts'    => 0.0,
    'repayments' => 0.0,
    'shares'     => 0.0,
    'net'        => 0.0,
];
foreach ($cashflow as $month) {
    foreach ($totals as $key => $unused) {
        $totals[$key] += (float)($month[$key] ?? 0);
    }
}

$interestReceived = rp_get_interest_received($conn, $from, $to);
$interestDueUnpaid = rp_get_interest_due_unpaid($conn);

$expenseGrandTotal = 0.0;
foreach ($expenseCategories as $category) {
    $expenseGrandTotal += (float)$category['total'];
}

$overdueCount = 0;
$remainingTotal = 0.0;
$loanDueTotal = 0.0;
foreach ($loans as $loan) {
    if ($loan['status'] === 'OVERDUE') {
        $overdueCount++;
    }
    $remainingTotal += (float)$loan['remaining_balance'];
    $loanDueTotal += (float)$loan['total_due'];
}

$statementDebits = 0.0;
$statementCredits = 0.0;
if ($statement) {
    foreach ($statement['rows'] as $entry) {
        $statementDebits += (float)$entry['debit'];
        $statementCredits += (float)$entry['credit'];
    }
}

// Scale both comparison bars against the largest monthly income/expense.
$barMax = 1.0;
foreach ($cashflow as $month) {
    $barMax = max($barMax, (float)$month['income'], (float)$month['expenses']);
}
function chart_width(float $value, float $max): string {
    if ($value <= 0) {
        return '0%';
    }
    return number_format(max(2.0, ($value / $max) * 100), 1, '.', '') . '%';
}

// Quick-range presets (plain links - no JavaScript).
$presetThisMonth = ['from_date' => date('Y-m-01'), 'to_date' => date('Y-m-d')];
$presetLast3 = [
    'from_date' => date('Y-m-01', strtotime('-2 months')),
    'to_date'   => date('Y-m-d'),
];
$presetThisYear = ['from_date' => date('Y-01-01'), 'to_date' => date('Y-m-d')];

require_once __DIR__ . '/includes/header.php';
?>

<!-- Filter Toolbar -->
<div class="filter-card no-print">
    <form method="GET" action="reports.php" class="filter-grid">
        <input type="hidden" name="tab" value="<?= htmlspecialchars($tab, ENT_QUOTES, 'UTF-8') ?>">

        <div class="filter-item">
            <label for="r_from">From Date</label>
            <input type="date" id="r_from" name="from_date" value="<?= htmlspecialchars($from, ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="filter-item">
            <label for="r_to">To Date</label>
            <input type="date" id="r_to" name="to_date" value="<?= htmlspecialchars($to, ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="filter-item">
            <label for="r_account">Account (statements)</label>
            <select id="r_account" name="account_id">
                <?php foreach ($accounts as $account): ?>
                    <option value="<?= (int)$account['id'] ?>" <?= (int)$account['id'] === $accountId ? 'selected' : '' ?>>
                        <?= htmlspecialchars($account['account_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="filter-actions">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
            <a href="<?= htmlspecialchars('reports.php?tab=' . urlencode($tab), ENT_QUOTES, 'UTF-8') ?>"
               class="btn btn-secondary btn-sm">Reset</a>
            <a href="<?= htmlspecialchars('print_summary.php?' . http_build_query($baseParams), ENT_QUOTES, 'UTF-8') ?>"
               class="btn btn-secondary btn-sm">🖨️ Meeting Sheet</a>
        </div>
    </form>

    <div class="report-presets">
        <span>Quick ranges:</span>
        <a href="<?= htmlspecialchars(reports_link($baseParams, array_merge($presetThisMonth, ['tab' => $tab])), ENT_QUOTES, 'UTF-8') ?>">This month</a>
        <a href="<?= htmlspecialchars(reports_link($baseParams, array_merge($presetLast3, ['tab' => $tab])), ENT_QUOTES, 'UTF-8') ?>">Last 3 months</a>
        <a href="<?= htmlspecialchars(reports_link($baseParams, array_merge($presetThisYear, ['tab' => $tab])), ENT_QUOTES, 'UTF-8') ?>">This year</a>
    </div>
</div>

<!-- Report Tabs (CSS-only: links, no JavaScript) -->
<nav class="report-tabs no-print" aria-label="Report sections">
    <?php foreach ($tabs as $key => $label): ?>
        <a href="<?= htmlspecialchars(reports_link($baseParams, ['tab' => $key]), ENT_QUOTES, 'UTF-8') ?>"
           class="report-tab <?= $tab === $key ? 'active' : '' ?>"
           aria-current="<?= $tab === $key ? 'page' : 'false' ?>">
            <?= htmlspecialchars($label) ?>
        </a>
    <?php endforeach; ?>
</nav>

<div class="report-exports no-print">
    <span>Additional export:</span>
    <a class="btn btn-secondary btn-sm" href="<?= htmlspecialchars(export_link($baseParams, 'contributions'), ENT_QUOTES, 'UTF-8') ?>">
        ⬇ Member Contributions CSV (Umugabane)
    </a>
</div>

<p class="report-period">
    Reporting period: <strong><?= htmlspecialchars($from) ?></strong> to <strong><?= htmlspecialchars($to) ?></strong>
</p>

<!-- ==================================================================
     TAB A - Monthly Cash Flow Summary
     ================================================================== -->
<section class="report-panel <?= $tab === 'cashflow' ? 'active' : '' ?>" aria-label="Monthly cash flow summary">
    <div class="stat-grid">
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
            <small style="color: var(--text-muted);">Not income</small>
        </div>
        <div class="stat-card">
            <div class="stat-label">Net Cash Movement</div>
            <div class="stat-value" style="color: <?= $totals['net'] >= 0 ? 'var(--success)' : 'var(--danger)' ?>;">
                <?= $totals['net'] >= 0 ? '+' : '-' ?><?= number_format(abs($totals['net'])) ?> RWF
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Interest Received (Cash)</div>
            <div class="stat-value" style="color: #0f766e;"><?= number_format($interestReceived) ?> RWF</div>
            <small style="color: var(--text-muted);">Period (repayment interest_part)</small>
        </div>
        <div class="stat-card">
            <div class="stat-label">Interest Due but Unpaid</div>
            <div class="stat-value" style="color: #b45309;"><?= number_format($interestDueUnpaid) ?> RWF</div>
            <small style="color: var(--text-muted);">Due now (monthly loans)</small>
        </div>
    </div>

    <div class="card">
        <div class="card-title">Income vs Expenses by Month</div>

        <?php if (!empty($cashflow)): ?>
            <div class="chart-legend">
                <span><i class="legend-dot income"></i> Income</span>
                <span><i class="legend-dot expense"></i> Expenses</span>
                <span class="chart-legend-note">Bar length is relative to the largest monthly value</span>
            </div>

            <div class="bar-chart">
                <?php foreach ($cashflow as $month): ?>
                    <div class="chart-row">
                        <div class="chart-label"><?= htmlspecialchars($month['label']) ?></div>
                        <div class="chart-tracks">
                            <div class="chart-track" title="Income: <?= number_format($month['income']) ?> RWF">
                                <div class="chart-fill income" style="width: <?= chart_width((float)$month['income'], $barMax) ?>"></div>
                            </div>
                            <div class="chart-track" title="Expenses: <?= number_format($month['expenses']) ?> RWF">
                                <div class="chart-fill expense" style="width: <?= chart_width((float)$month['expenses'], $barMax) ?>"></div>
                            </div>
                        </div>
                        <div class="chart-values">
                            <span class="amount-income">+<?= number_format($month['income']) ?></span>
                            <span class="amount-expense">-<?= number_format($month['expenses']) ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="empty-note">No activity in the selected period.</p>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-title report-card-head">
            <span>Monthly Cash Flow Summary</span>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <a class="btn btn-success btn-sm no-print" href="<?= htmlspecialchars(export_link($baseParams, 'cashflow'), ENT_QUOTES, 'UTF-8') ?>">
                    ⬇ Download CSV
                </a>
                <a class="btn btn-secondary btn-sm no-print" href="<?= htmlspecialchars(export_link($baseParams, 'interest'), ENT_QUOTES, 'UTF-8') ?>">
                    ⬇ Interest CSV
                </a>
            </div>
        </div>
        <div class="table-wrapper">
            <table class="app-table responsive-table">
                <thead>
                    <tr>
                        <th>Month</th>
                        <th>Income</th>
                        <th>Expenses</th>
                        <th>Loan Payouts</th>
                        <th>Repayments Received</th>
                        <th>Capital Shares (Equity)</th>
                        <th>Net Cash Movement</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($cashflow)): ?>
                        <?php foreach ($cashflow as $month): ?>
                            <tr>
                                <td data-label="Month"><strong><?= htmlspecialchars($month['label']) ?></strong></td>
                                <td data-label="Income" class="amount-income"><?= number_format($month['income']) ?> RWF</td>
                                <td data-label="Expenses" class="amount-expense"><?= number_format($month['expenses']) ?> RWF</td>
                                <td data-label="Loan Payouts"><?= number_format($month['payouts']) ?> RWF</td>
                                <td data-label="Repayments Received" class="amount-income"><?= number_format($month['repayments']) ?> RWF</td>
                                <td data-label="Capital Shares (Equity)" style="color: #6541a5;"><?= number_format((float)($month['shares'] ?? 0)) ?> RWF</td>
                                <td data-label="Net Cash Movement" style="color: <?= $month['net'] >= 0 ? 'var(--success)' : 'var(--danger)' ?>;">
                                    <strong><?= $month['net'] >= 0 ? '+' : '-' ?><?= number_format(abs($month['net'])) ?> RWF</strong>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="7" class="empty-td" style="text-align: center; padding: 28px; color: var(--text-muted);">No cash flow records in this period.</td></tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="report-total-row">
                        <td data-label="Period total"><strong>PERIOD TOTAL</strong></td>
                        <td data-label="Income" class="amount-income"><?= number_format($totals['income']) ?> RWF</td>
                        <td data-label="Expenses" class="amount-expense"><?= number_format($totals['expenses']) ?> RWF</td>
                        <td data-label="Loan Payouts"><?= number_format($totals['payouts']) ?> RWF</td>
                        <td data-label="Repayments Received" class="amount-income"><?= number_format($totals['repayments']) ?> RWF</td>
                        <td data-label="Capital Shares (Equity)" style="color: #6541a5;"><?= number_format($totals['shares']) ?> RWF</td>
                        <td data-label="Net Cash Movement"><strong><?= number_format($totals['net']) ?> RWF</strong></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</section>

<!-- ==================================================================
     TAB B - Expense Breakdown by Category
     ================================================================== -->
<section class="report-panel <?= $tab === 'expenses' ? 'active' : '' ?>" aria-label="Expense breakdown by category">
    <div class="stat-banner stat-banner-red">
        <span>Total Expenses in Period</span>
        <strong><?= number_format($expenseGrandTotal) ?> RWF</strong>
    </div>

    <div class="card">
        <div class="card-title report-card-head">
            <span>Spending by Category (percentage of all expenses)</span>
            <a class="btn btn-success btn-sm no-print" href="<?= htmlspecialchars(export_link($baseParams, 'expenses'), ENT_QUOTES, 'UTF-8') ?>">
                ⬇ Download CSV
            </a>
        </div>

        <?php if (!empty($expenseCategories)): ?>
            <div class="table-wrapper">
                <table class="app-table responsive-table">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th>Amount</th>
                            <th>Share</th>
                            <th>Visual Comparison</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($expenseCategories as $category): ?>
                            <?php $share = $expenseGrandTotal > 0 ? ((float)$category['total'] / $expenseGrandTotal) * 100 : 0.0; ?>
                            <tr>
                                <td data-label="Category"><strong><?= htmlspecialchars($category['category_name']) ?></strong></td>
                                <td data-label="Amount" class="amount-expense"><?= number_format($category['total']) ?> RWF</td>
                                <td data-label="Share"><strong><?= number_format($share, 1) ?>%</strong></td>
                                <td data-label="Visual Comparison">
                                    <div class="category-bar-track">
                                        <div class="category-bar-fill" style="width: <?= number_format($share, 1, '.', '') ?>%"></div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="report-total-row">
                            <td data-label="Category"><strong>TOTAL</strong></td>
                            <td data-label="Amount"><strong><?= number_format($expenseGrandTotal) ?> RWF</strong></td>
                            <td data-label="Share"><strong>100%</strong></td>
                            <td data-label="Visual Comparison"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php else: ?>
            <p class="empty-note">No expenses recorded in this period.</p>
        <?php endif; ?>
    </div>
</section>

<!-- ==================================================================
     TAB C - Account Statements (Cash / Bank Ledger)
     ================================================================== -->
<section class="report-panel <?= $tab === 'statements' ? 'active' : '' ?>" aria-label="Account statement">
    <?php if ($statement): ?>
        <div class="stat-banner stat-banner-blue">
            <span><?= htmlspecialchars($statement['account_name']) ?> Ledger Statement</span>
            <strong><?= number_format($statement['closing_balance']) ?> RWF</strong>
        </div>

        <div class="stat-grid">
            <div class="stat-card">
                <div class="stat-label">Opening Balance (<?= htmlspecialchars($from) ?>)</div>
                <div class="stat-value"><?= number_format($statement['opening_balance']) ?> RWF</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Total Debits</div>
                <div class="stat-value" style="color: var(--danger);"><?= number_format($statementDebits) ?> RWF</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Total Credits</div>
                <div class="stat-value" style="color: var(--success);"><?= number_format($statementCredits) ?> RWF</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Closing Balance (<?= htmlspecialchars($to) ?>)</div>
                <div class="stat-value"><?= number_format($statement['closing_balance']) ?> RWF</div>
            </div>
        </div>

        <div class="card">
            <div class="card-title report-card-head">
                <span><?= htmlspecialchars($statement['account_name']) ?> Ledger - Running Balance</span>
                <a class="btn btn-success btn-sm no-print" href="<?= htmlspecialchars(export_link($baseParams, 'statement'), ENT_QUOTES, 'UTF-8') ?>">
                    ⬇ Download CSV
                </a>
            </div>
            <div class="table-wrapper">
                <table class="app-table responsive-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Ref</th>
                            <th>Type</th>
                            <th>Description</th>
                            <th>Debit</th>
                            <th>Credit</th>
                            <th>Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="report-opening-row">
                            <td data-label="Date"><?= htmlspecialchars($from) ?></td>
                            <td data-label="Ref">—</td>
                            <td data-label="Type">OPENING BALANCE</td>
                            <td data-label="Description">Balance brought forward</td>
                            <td data-label="Debit">—</td>
                            <td data-label="Credit">—</td>
                            <td data-label="Balance"><strong><?= number_format($statement['opening_balance']) ?> RWF</strong></td>
                        </tr>
                        <?php if (!empty($statement['rows'])): ?>
                            <?php foreach ($statement['rows'] as $entry): ?>
                                <tr>
                                    <td data-label="Date"><?= htmlspecialchars($entry['entry_date']) ?></td>
                                    <td data-label="Ref"><?= htmlspecialchars($entry['ref_no']) ?></td>
                                    <td data-label="Type"><span class="badge badge-ACTIVE"><?= htmlspecialchars($entry['entry_type']) ?></span></td>
                                    <td data-label="Description"><?= htmlspecialchars($entry['description'] ?? '—') ?></td>
                                    <td data-label="Debit" class="amount-expense"><?= $entry['debit'] > 0 ? number_format($entry['debit']) : '—' ?></td>
                                    <td data-label="Credit" class="amount-income"><?= $entry['credit'] > 0 ? '+' . number_format($entry['credit']) : '—' ?></td>
                                    <td data-label="Balance"><strong><?= number_format($entry['balance']) ?> RWF</strong></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" class="empty-td" style="text-align: center; padding: 24px; color: var(--text-muted);">No account movements in this period.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr class="report-total-row">
                            <td data-label="Date"><?= htmlspecialchars($to) ?></td>
                            <td data-label="Ref">—</td>
                            <td data-label="Type">CLOSING BALANCE</td>
                            <td data-label="Description">Balance carried forward</td>
                            <td data-label="Debit"><strong><?= number_format($statementDebits) ?></strong></td>
                            <td data-label="Credit"><strong><?= number_format($statementCredits) ?></strong></td>
                            <td data-label="Balance"><strong><?= number_format($statement['closing_balance']) ?> RWF</strong></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    <?php else: ?>
        <div class="alert alert-error">No financial accounts have been configured yet.</div>
    <?php endif; ?>
</section>

<!-- ==================================================================
     TAB D - Loans Overview
     ================================================================== -->
<section class="report-panel <?= $tab === 'loans' ? 'active' : '' ?>" aria-label="Loans overview">
    <div class="stat-grid">
        <div class="stat-card">
            <div class="stat-label">Outstanding Loans</div>
            <div class="stat-value"><?= count($loans) ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Overdue Loans</div>
            <div class="stat-value" style="color: var(--danger);"><?= $overdueCount ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Total Due</div>
            <div class="stat-value"><?= number_format($loanDueTotal) ?> RWF</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Remaining to Collect</div>
            <div class="stat-value" style="color: var(--danger);"><?= number_format($remainingTotal) ?> RWF</div>
        </div>
    </div>

    <div class="card">
        <div class="card-title report-card-head">
            <span>Active &amp; Overdue Loans Issued in Period</span>
            <a class="btn btn-success btn-sm no-print" href="<?= htmlspecialchars(export_link($baseParams, 'loans'), ENT_QUOTES, 'UTF-8') ?>">
                ⬇ Download CSV
            </a>
        </div>
        <div class="table-wrapper">
            <table class="app-table responsive-table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Insurer</th>
                        <th>Principal</th>
                        <th>Total Due</th>
                        <th>Amount Paid</th>
                        <th>Remaining</th>
                        <th>Loan Date</th>
                        <th>Due Date</th>
                        <th>Status</th>
                        <th>Days Overdue</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($loans)): ?>
                        <?php foreach ($loans as $loan): ?>
                            <tr>
                                <td data-label="Member">
                                    <a href="member_statement.php?id=<?= (int)$loan['member_id'] ?>" style="color: var(--primary); font-weight: 600;">
                                        <?= htmlspecialchars($loan['full_name']) ?>
                                    </a>
                                </td>
                                <td data-label="Insurer"><?= $loan['insurer_name'] !== null ? htmlspecialchars($loan['insurer_name']) : '—' ?></td>
                                <td data-label="Principal"><?= number_format($loan['principal']) ?> RWF</td>
                                <td data-label="Total Due"><strong><?= number_format($loan['total_due']) ?> RWF</strong></td>
                                <td data-label="Amount Paid" class="amount-income"><?= number_format($loan['amount_paid']) ?> RWF</td>
                                <td data-label="Remaining" class="amount-expense"><strong><?= number_format($loan['remaining_balance']) ?> RWF</strong></td>
                                <td data-label="Loan Date"><?= htmlspecialchars($loan['loan_date']) ?></td>
                                <td data-label="Due Date"><?= htmlspecialchars($loan['due_date']) ?></td>
                                <td data-label="Status">
                                    <span class="badge badge-<?= htmlspecialchars($loan['status']) ?>"><?= htmlspecialchars($loan['status']) ?></span>
                                </td>
                                <td data-label="Days Overdue">
                                    <?= $loan['days_overdue'] > 0
                                        ? '<strong style="color: var(--danger);">' . (int)$loan['days_overdue'] . ' days</strong>'
                                        : '—' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="10" class="empty-td" style="text-align: center; padding: 28px; color: var(--text-muted);">No outstanding loans in this period.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
