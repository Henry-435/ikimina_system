<?php
// ======================================================================
// Phase 3 - CSV / Excel-compatible Report Exports
// ----------------------------------------------------------------------
// Server-side CSV generation only. No libraries, no external calls.
// Read-only GET endpoint; every value is escaped before fputcsv().
// ======================================================================

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/reports_data.php';

require_login();

$type = (string)($_GET['type'] ?? '');
$allowedTypes = ['cashflow', 'expenses', 'statement', 'loans', 'contributions', 'interest'];

if (!in_array($type, $allowedTypes, true)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Invalid report export requested.';
    exit;
}

[$from, $to] = rp_resolve_range($_GET);

$accounts = rp_get_accounts($conn);
$accountId = filter_input(INPUT_GET, 'account_id', FILTER_VALIDATE_INT);
$accountId = ($accountId && rp_find_account($accounts, (int)$accountId))
    ? (int)$accountId
    : (int)($accounts[0]['id'] ?? 0);

/**
 * Escape a text cell so spreadsheet applications never evaluate it as a
 * formula (CSV injection protection for user-entered descriptions).
 */
function csv_text($value): string {
    $text = (string)$value;
    if ($text !== '' && strpos("=+-@\t\r", $text[0]) !== false) {
        $text = "'" . $text;
    }
    return $text;
}

/** Money as a plain decimal number that Excel can sum directly. */
function csv_money($value): string {
    return number_format((float)$value, 2, '.', '');
}

/** Whole number as plain text. */
function csv_int($value): string {
    return (string)(int)$value;
}

/** Safe download filename. */
function csv_filename(string $name): string {
    return preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) ?: 'ikimina_export.csv';
}

$headers = [];
$rows = [];

switch ($type) {
    case 'cashflow':
        $months = rp_get_monthly_cashflow($conn, $from, $to);
        $headers = [
            'Month',
            'Income (RWF)',
            'Expenses (RWF)',
            'Loan Payouts (RWF)',
            'Repayments Received (RWF)',
            'Capital Shares Equity (RWF)',
            'Net Cash Movement (RWF)',
        ];
        $sum = ['income' => 0.0, 'expenses' => 0.0, 'payouts' => 0.0, 'repayments' => 0.0, 'shares' => 0.0, 'net' => 0.0];
        foreach ($months as $month) {
            foreach ($sum as $key => $unused) {
                $sum[$key] += (float)($month[$key] ?? 0);
            }
            $rows[] = [
                csv_text($month['label']),
                csv_money($month['income']),
                csv_money($month['expenses']),
                csv_money($month['payouts']),
                csv_money($month['repayments']),
                csv_money($month['shares'] ?? 0),
                csv_money($month['net']),
            ];
        }
        $rows[] = [
            'TOTAL',
            csv_money($sum['income']),
            csv_money($sum['expenses']),
            csv_money($sum['payouts']),
            csv_money($sum['repayments']),
            csv_money($sum['shares']),
            csv_money($sum['net']),
        ];
        break;

    case 'expenses':
        $categories = rp_get_expense_breakdown($conn, $from, $to);
        $headers = ['Expense Category', 'Total (RWF)', 'Share of Expenses (%)'];
        $grandTotal = 0.0;
        foreach ($categories as $category) {
            $grandTotal += (float)$category['total'];
        }
        foreach ($categories as $category) {
            $share = $grandTotal > 0 ? ((float)$category['total'] / $grandTotal) * 100 : 0.0;
            $rows[] = [
                csv_text($category['category_name']),
                csv_money($category['total']),
                number_format($share, 2, '.', ''),
            ];
        }
        $rows[] = ['TOTAL', csv_money($grandTotal), $grandTotal > 0 ? '100.00' : '0.00'];
        break;

    case 'statement':
        $statement = rp_get_account_statement($conn, $accountId, $from, $to);
        if (!$statement) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Invalid account selected.';
            exit;
        }
        $headers = [
            'Date', 'Reference', 'Type', 'Description',
            'Debit (RWF)', 'Credit (RWF)', 'Balance (RWF)', 'Account',
        ];
        $rows[] = [
            '', '', 'OPENING BALANCE', 'Balance brought forward for ' . $from,
            '', '', csv_money($statement['opening_balance']), csv_text($statement['account_name']),
        ];
        foreach ($statement['rows'] as $entry) {
            $rows[] = [
                csv_text($entry['entry_date']),
                csv_text($entry['ref_no']),
                csv_text($entry['entry_type']),
                csv_text($entry['description']),
                csv_money($entry['debit']),
                csv_money($entry['credit']),
                csv_money($entry['balance']),
                csv_text($statement['account_name']),
            ];
        }
        $rows[] = [
            '', '', 'CLOSING BALANCE', 'Balance carried forward to ' . $to,
            '', '', csv_money($statement['closing_balance']), csv_text($statement['account_name']),
        ];
        break;

    case 'loans':
        $loans = rp_get_loans_overview($conn, $from, $to);
        $headers = [
            'Member', 'Principal (RWF)', 'Total Due (RWF)', 'Amount Paid (RWF)',
            'Remaining (RWF)', 'Loan Date', 'Due Date', 'Status', 'Days Overdue',
            'Insurer',
        ];
        foreach ($loans as $loan) {
            $rows[] = [
                csv_text($loan['full_name']),
                csv_money($loan['principal']),
                csv_money($loan['total_due']),
                csv_money($loan['amount_paid']),
                csv_money($loan['remaining_balance']),
                csv_text($loan['loan_date']),
                csv_text($loan['due_date']),
                csv_text($loan['status']),
                csv_int($loan['days_overdue']),
                csv_text($loan['insurer_name'] ?? ''),
            ];
        }
        break;

    case 'contributions':
        $contributions = rp_get_member_contributions($conn, $from, $to);
        $headers = [
            'Transaction ID', 'Date', 'Member', 'Source',
            'Amount (RWF)', 'Account', 'Description',
        ];
        foreach ($contributions as $contribution) {
            $rows[] = [
                csv_text('#' . $contribution['id']),
                csv_text($contribution['transaction_date']),
                csv_text($contribution['member_name']),
                csv_text($contribution['source_name']),
                csv_money($contribution['amount']),
                csv_text($contribution['account_name']),
                csv_text($contribution['description'] ?? ''),
            ];
        }
        break;

    case 'interest':
        $interestReceived = rp_get_interest_received($conn, $from, $to);
        $interestDueUnpaid = rp_get_interest_due_unpaid($conn);
        $headers = ['Metric', 'Amount (RWF)', 'Notes'];
        $rows[] = [
            'Interest Received (Cash)',
            csv_money($interestReceived),
            csv_text('Sum of repayments.interest_part for non-void repayments in period (MONTHLY loan split).'),
        ];
        $rows[] = [
            'Interest Due but Unpaid',
            csv_money($interestDueUnpaid),
            csv_text('Recorded monthly interest schedule due on/before today but not yet paid.'),
        ];
        break;
}

log_activity(
    $conn,
    'EXPORT',
    'report',
    0,
    'CSV ' . $type . ' (' . $from . ' to ' . $to . ')'
);

$filename = csv_filename('ikimina_' . $type . '_' . $from . '_to_' . $to . '.csv');

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');

$output = fopen('php://output', 'w');
if ($output === false) {
    http_response_code(500);
    exit;
}

// UTF-8 BOM makes accented names open correctly in desktop Excel.
fwrite($output, "\xEF\xBB\xBF");
fputcsv($output, $headers);
foreach ($rows as $row) {
    fputcsv($output, $row);
}
fclose($output);
exit;
