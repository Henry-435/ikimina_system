<?php
// ======================================================================
// Phase 3 - Shared Report Data Helpers
// ----------------------------------------------------------------------
// Every query in this file ignores voided records (is_void = 0) and uses
// inline SQL instead of database views, so it works on shared hosting
// accounts that deny CREATE VIEW (e.g. InfinityFree).
// No external libraries. PHP 8.0+ / procedural-style mysqli objects.
// ======================================================================

/**
 * Strictly parse a Y-m-d value, returning a safe fallback when invalid.
 */
function rp_parse_date(string $raw, string $fallback): string {
    $raw = trim($raw);
    if ($raw === '') {
        return $fallback;
    }
    $date = DateTime::createFromFormat('Y-m-d', $raw);
    return ($date && $date->format('Y-m-d') === $raw) ? $raw : $fallback;
}

/**
 * Resolve a report date range from GET-style input.
 * Defaults to the current month and swaps reversed ranges automatically.
 *
 * @param array<string,mixed> $input
 * @return array{0:string,1:string} [from_date, to_date]
 */
function rp_resolve_range(array $input): array {
    $from = rp_parse_date((string)($input['from_date'] ?? ''), date('Y-m-01'));
    $to   = rp_parse_date((string)($input['to_date'] ?? ''), date('Y-m-d'));

    if ($from > $to) {
        $swap = $from;
        $from = $to;
        $to = $swap;
    }
    return [$from, $to];
}

/**
 * List of financial accounts (normally Cash and Bank).
 *
 * @return array<int,array<string,mixed>>
 */
function rp_get_accounts(mysqli $conn): array {
    $result = $conn->query("
        SELECT id, account_name, opening_balance
        FROM financial_accounts
        ORDER BY id ASC
    ");
    $accounts = [];
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $row['id'] = (int)$row['id'];
            $row['opening_balance'] = (float)$row['opening_balance'];
            $accounts[] = $row;
        }
    }
    return $accounts;
}

/**
 * Find one account by id, or null when it does not exist.
 *
 * @param array<int,array<string,mixed>> $accounts
 * @return array<string,mixed>|null
 */
function rp_find_account(array $accounts, int $accountId): ?array {
    foreach ($accounts as $account) {
        if ((int)$account['id'] === $accountId) {
            return $account;
        }
    }
    return null;
}

/**
 * Balance carried into a date range: opening balance plus every non-void
 * movement strictly BEFORE the start date.
 * Member capital shares are equity (not income) and increase account balance.
 */
function rp_get_account_opening_balance(mysqli $conn, int $accountId, string $beforeDate): float {
    $stmt = $conn->prepare("
        SELECT a.opening_balance
            + COALESCE((SELECT SUM(t.amount) FROM transactions t
                WHERE t.account_id = a.id AND t.transaction_type = 'INCOME'
                  AND t.is_void = 0 AND t.transaction_date < ?), 0)
            - COALESCE((SELECT SUM(t.amount) FROM transactions t
                WHERE t.account_id = a.id AND t.transaction_type = 'EXPENSE'
                  AND t.is_void = 0 AND t.transaction_date < ?), 0)
            - COALESCE((SELECT SUM(tr.amount) FROM transfers tr
                WHERE tr.from_account_id = a.id
                  AND tr.is_void = 0 AND tr.transfer_date < ?), 0)
            + COALESCE((SELECT SUM(tr.amount) FROM transfers tr
                WHERE tr.to_account_id = a.id
                  AND tr.is_void = 0 AND tr.transfer_date < ?), 0)
            - COALESCE((SELECT SUM(l.principal) FROM loans l
                WHERE l.disbursement_account_id = a.id
                  AND l.is_void = 0 AND l.loan_date < ?), 0)
            + COALESCE((SELECT SUM(r.amount) FROM repayments r
                WHERE r.account_id = a.id
                  AND r.is_void = 0 AND r.payment_date < ?), 0)
            + COALESCE((SELECT SUM(ms.amount) FROM member_shares ms
                WHERE ms.account_id = a.id
                  AND ms.is_void = 0 AND ms.share_date < ?), 0)
            AS opening_balance
        FROM financial_accounts a
        WHERE a.id = ?
    ");
    if (!$stmt) {
        log_app_error('rp_get_account_opening_balance: ' . $conn->error);
        return 0.00;
    }
    $stmt->bind_param(
        'sssssssi',
        $beforeDate, $beforeDate, $beforeDate,
        $beforeDate, $beforeDate, $beforeDate,
        $beforeDate,
        $accountId
    );
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return round((float)($row['opening_balance'] ?? 0), 2);
}

/**
 * All non-void money movements in a period, from every account and source.
 * Transfers appear twice (one row per side) so that each account ledger can
 * show its own debit/credit leg. Callers that want a global activity feed
 * should skip the 'Transfer In' rows to avoid showing a transfer twice.
 *
 * Member capital shares are equity (not income) and appear as cash-in entries.
 *
 * @return array<int,array<string,mixed>>
 */
function rp_get_ledger_entries(mysqli $conn, string $from, string $to): array {
    $sql = "
        SELECT entry_date, ref_no, entry_type, description,
               debit, credit, account_id, account_name,
               counter_account_name, sort_no
        FROM (
            SELECT t.transaction_date AS entry_date,
                   CONCAT('TX-', t.id) AS ref_no,
                   'Income' AS entry_type,
                   COALESCE(s.source_name, 'Income') AS description,
                   0.00 AS debit,
                   t.amount AS credit,
                   t.account_id AS account_id,
                   a.account_name AS account_name,
                   NULL AS counter_account_name,
                   t.id AS sort_no
            FROM transactions t
            LEFT JOIN income_sources s ON t.source_id = s.id
            LEFT JOIN financial_accounts a ON t.account_id = a.id
            WHERE t.transaction_type = 'INCOME' AND t.is_void = 0
              AND t.transaction_date BETWEEN ? AND ?

            UNION ALL
            SELECT t.transaction_date, CONCAT('TX-', t.id), 'Expense',
                   COALESCE(c.category_name, 'Expense'), t.amount, 0.00,
                   t.account_id, a.account_name, NULL, t.id
            FROM transactions t
            LEFT JOIN expense_categories c ON t.expense_category_id = c.id
            LEFT JOIN financial_accounts a ON t.account_id = a.id
            WHERE t.transaction_type = 'EXPENSE' AND t.is_void = 0
              AND t.transaction_date BETWEEN ? AND ?

            UNION ALL
            SELECT tr.transfer_date, CONCAT('TR-', tr.id), 'Transfer Out',
                   CONCAT('To ', COALESCE(a2.account_name, 'account')), tr.amount, 0.00,
                   tr.from_account_id, a1.account_name, a2.account_name, tr.id
            FROM transfers tr
            LEFT JOIN financial_accounts a1 ON tr.from_account_id = a1.id
            LEFT JOIN financial_accounts a2 ON tr.to_account_id = a2.id
            WHERE tr.is_void = 0 AND tr.transfer_date BETWEEN ? AND ?

            UNION ALL
            SELECT tr.transfer_date, CONCAT('TR-', tr.id), 'Transfer In',
                   CONCAT('From ', COALESCE(a1.account_name, 'account')), 0.00, tr.amount,
                   tr.to_account_id, a2.account_name, a1.account_name, tr.id
            FROM transfers tr
            LEFT JOIN financial_accounts a1 ON tr.from_account_id = a1.id
            LEFT JOIN financial_accounts a2 ON tr.to_account_id = a2.id
            WHERE tr.is_void = 0 AND tr.transfer_date BETWEEN ? AND ?

            UNION ALL
            SELECT l.loan_date, CONCAT('LN-', l.id), 'Loan Payout',
                   CONCAT('Loan #', l.id, COALESCE(CONCAT(' - ', m.full_name), '')),
                   l.principal, 0.00,
                   l.disbursement_account_id, a.account_name, NULL, l.id
            FROM loans l
            LEFT JOIN members m ON l.member_id = m.id
            LEFT JOIN financial_accounts a ON l.disbursement_account_id = a.id
            WHERE l.is_void = 0 AND l.loan_date BETWEEN ? AND ?

            UNION ALL
            SELECT r.payment_date, CONCAT('RP-', r.id), 'Repayment',
                   CONCAT('Loan #', r.loan_id, COALESCE(CONCAT(' - ', m.full_name), '')),
                   0.00, r.amount,
                   r.account_id, a.account_name, NULL, r.id
            FROM repayments r
            LEFT JOIN loans l ON r.loan_id = l.id
            LEFT JOIN members m ON l.member_id = m.id
            LEFT JOIN financial_accounts a ON r.account_id = a.id
            WHERE r.is_void = 0 AND r.payment_date BETWEEN ? AND ?

            UNION ALL
            SELECT ms.share_date, CONCAT('SH-', ms.id), 'Share Capital',
                   CONCAT('Capital share (', ms.share_type, ') - ', COALESCE(m.full_name, 'Member')),
                   0.00, ms.amount,
                   ms.account_id, a.account_name, NULL, ms.id
            FROM member_shares ms
            LEFT JOIN members m ON ms.member_id = m.id
            LEFT JOIN financial_accounts a ON ms.account_id = a.id
            WHERE ms.is_void = 0 AND ms.share_date BETWEEN ? AND ?
        ) AS ledger
        ORDER BY entry_date ASC, sort_no ASC, ref_no ASC
    ";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        log_app_error('rp_get_ledger_entries: ' . $conn->error);
        return [];
    }
    $stmt->bind_param(
        str_repeat('ss', 7),
        $from, $to, $from, $to, $from, $to,
        $from, $to, $from, $to, $from, $to,
        $from, $to
    );
    $stmt->execute();
    $result = $stmt->get_result();

    $entries = [];
    while ($row = $result->fetch_assoc()) {
        $row['debit'] = (float)$row['debit'];
        $row['credit'] = (float)$row['credit'];
        $row['sort_no'] = (int)$row['sort_no'];
        $row['account_id'] = $row['account_id'] === null ? 0 : (int)$row['account_id'];
        $entries[] = $row;
    }
    $stmt->close();
    return $entries;
}

/**
 * A single Cash/Bank ledger statement with running balances.
 *
 * @return array<string,mixed>|null
 */
function rp_get_account_statement(mysqli $conn, int $accountId, string $from, string $to): ?array {
    $accounts = rp_get_accounts($conn);
    $account = rp_find_account($accounts, $accountId);
    if (!$account) {
        return null;
    }

    $opening = rp_get_account_opening_balance($conn, $accountId, $from);
    $balance = $opening;
    $rows = [];

    foreach (rp_get_ledger_entries($conn, $from, $to) as $entry) {
        if ($entry['account_id'] !== $accountId) {
            continue;
        }
        $balance += $entry['credit'] - $entry['debit'];
        $entry['balance'] = round($balance, 2);
        $rows[] = $entry;
    }

    return [
        'account_id'      => $accountId,
        'account_name'    => (string)$account['account_name'],
        'from'            => $from,
        'to'              => $to,
        'opening_balance' => round($opening, 2),
        'rows'            => $rows,
        'closing_balance' => round($balance, 2),
    ];
}

/**
 * Recent movements for the meeting summary feed (transfer shown once).
 *
 * @return array<int,array<string,mixed>>
 */
function rp_get_recent_activity(mysqli $conn, string $from, string $to, int $limit = 10): array {
    $entries = [];
    foreach (rp_get_ledger_entries($conn, $from, $to) as $entry) {
        if ($entry['entry_type'] === 'Transfer In') {
            continue;
        }
        $entries[] = $entry;
    }

    usort($entries, function (array $a, array $b): int {
        $byDate = strcmp((string)$b['entry_date'], (string)$a['entry_date']);
        return $byDate !== 0 ? $byDate : ($b['sort_no'] <=> $a['sort_no']);
    });

    return array_slice($entries, 0, max(1, $limit));
}

/**
 * Interest received (cash actually received) in a period.
 * Option 1: uses repayments.interest_part only (MONTHLY allocation split).
 */
function rp_get_interest_received(mysqli $conn, string $from, string $to): float {
    $stmt = $conn->prepare("
        SELECT COALESCE(SUM(r.interest_part), 0) AS interest_received
        FROM repayments r
        INNER JOIN loans l ON l.id = r.loan_id
        WHERE r.is_void = 0 AND l.is_void = 0
          AND r.payment_date BETWEEN ? AND ?
    ");
    if (!$stmt) {
        log_app_error('rp_get_interest_received: ' . $conn->error);
        return 0.0;
    }
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return round((float)($row['interest_received'] ?? 0), 2);
}

/**
 * Interest due but unpaid (recorded monthly schedule rows due on/before today).
 */
function rp_get_interest_due_unpaid(mysqli $conn): float {
    $result = $conn->query("
        SELECT COALESCE(SUM(GREATEST(lis.interest_due - lis.interest_paid, 0)), 0) AS interest_due_unpaid
        FROM loan_interest_schedule lis
        INNER JOIN loans l ON l.id = lis.loan_id
        WHERE l.is_void = 0 AND l.interest_model = 'MONTHLY' AND lis.due_date <= CURDATE()
    ");
    $row = $result ? $result->fetch_assoc() : null;
    return round((float)($row['interest_due_unpaid'] ?? 0), 2);
}

/**
 * Monthly cash flow: income, expenses, loan payouts and repayments received.
 * Member capital shares are included as a separate equity/capital-in bucket
 * (NOT income). Net cash movement includes shares because they are real cash in.
 * Months with no activity inside the range are still returned (zero-filled).
 *
 * @return array<string,array<string,mixed>> keyed by YYYY-MM
 */
function rp_get_monthly_cashflow(mysqli $conn, string $from, string $to): array {
    $sql = "
        SELECT ym, kind, amount
        FROM (
            SELECT DATE_FORMAT(transaction_date, '%Y-%m') AS ym, 'INCOME' AS kind, amount
              FROM transactions
             WHERE transaction_type = 'INCOME' AND is_void = 0
               AND transaction_date BETWEEN ? AND ?
            UNION ALL
            SELECT DATE_FORMAT(transaction_date, '%Y-%m'), 'EXPENSE', amount
              FROM transactions
             WHERE transaction_type = 'EXPENSE' AND is_void = 0
               AND transaction_date BETWEEN ? AND ?
            UNION ALL
            SELECT DATE_FORMAT(loan_date, '%Y-%m'), 'PAYOUT', principal
              FROM loans
             WHERE is_void = 0 AND loan_date BETWEEN ? AND ?
            UNION ALL
            SELECT DATE_FORMAT(payment_date, '%Y-%m'), 'REPAYMENT', amount
              FROM repayments
             WHERE is_void = 0 AND payment_date BETWEEN ? AND ?
            UNION ALL
            SELECT DATE_FORMAT(share_date, '%Y-%m'), 'SHARE', amount
              FROM member_shares
             WHERE is_void = 0 AND share_date BETWEEN ? AND ?
        ) AS flows
    ";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        log_app_error('rp_get_monthly_cashflow: ' . $conn->error);
        return [];
    }
    $stmt->bind_param(
        str_repeat('ss', 5),
        $from, $to, $from, $to, $from, $to, $from, $to, $from, $to
    );
    $stmt->execute();
    $result = $stmt->get_result();

    $months = [];
    $cursor = new DateTime($from . ' 00:00:00');
    $last = new DateTime($to . ' 00:00:00');
    $guard = 0;
    while ($cursor <= $last && $guard < 120) {
        $key = $cursor->format('Y-m');
        $months[$key] = [
            'key'        => $key,
            'label'      => $cursor->format('F Y'),
            'income'     => 0.0,
            'expenses'   => 0.0,
            'payouts'    => 0.0,
            'repayments' => 0.0,
            'shares'     => 0.0,
            'net'        => 0.0,
        ];
        $cursor->modify('+1 month');
        $guard++;
    }

    $map = [
        'INCOME'    => 'income',
        'EXPENSE'   => 'expenses',
        'PAYOUT'    => 'payouts',
        'REPAYMENT' => 'repayments',
        'SHARE'     => 'shares',
    ];
    while ($row = $result->fetch_assoc()) {
        $key = (string)$row['ym'];
        $field = $map[$row['kind']] ?? null;
        if ($field === null) {
            continue;
        }
        if (!isset($months[$key])) {
            $start = DateTime::createFromFormat('!Y-m', $key);
            $months[$key] = [
                'key'        => $key,
                'label'      => $start ? $start->format('F Y') : $key,
                'income'     => 0.0,
                'expenses'   => 0.0,
                'payouts'    => 0.0,
                'repayments' => 0.0,
                'shares'     => 0.0,
                'net'        => 0.0,
            ];
        }
        $months[$key][$field] += (float)$row['amount'];
    }
    $stmt->close();

    ksort($months);
    foreach ($months as &$month) {
        $month['net'] = round(
            $month['income'] - $month['expenses'] - $month['payouts'] + $month['repayments'] + $month['shares'],
            2
        );
    }
    unset($month);

    return $months;
}

/**
 * Expense totals by category for a date range, with grand total added by
 * the caller. Categories with no spending are returned with a zero total.
 *
 * @return array<int,array<string,mixed>>
 */
function rp_get_expense_breakdown(mysqli $conn, string $from, string $to): array {
    $stmt = $conn->prepare("
        SELECT COALESCE(c.category_name, 'Uncategorised') AS category_name,
               COALESCE(SUM(t.amount), 0) AS total
        FROM transactions t
        LEFT JOIN expense_categories c ON t.expense_category_id = c.id
        WHERE t.transaction_type = 'EXPENSE' AND t.is_void = 0
          AND t.transaction_date BETWEEN ? AND ?
        GROUP BY COALESCE(c.category_name, 'Uncategorised')
        ORDER BY total DESC, category_name ASC
    ");
    if (!$stmt) {
        log_app_error('rp_get_expense_breakdown: ' . $conn->error);
        return [];
    }
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $result = $stmt->get_result();

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $row['total'] = round((float)$row['total'], 2);
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}

/**
 * Outstanding (ACTIVE or OVERDUE) loans issued inside the date range.
 *
 * @return array<int,array<string,mixed>>
 */
function rp_get_loans_overview(mysqli $conn, string $from, string $to): array {
    $stmt = $conn->prepare("
        SELECT l.id, l.member_id, m.full_name, im.full_name AS insurer_name,
               l.principal, l.total_due, l.loan_date, l.due_date,
               COALESCE(r.paid, 0) AS amount_paid,
               GREATEST(l.total_due - COALESCE(r.paid, 0), 0) AS remaining_balance
        FROM loans l
        INNER JOIN members m ON l.member_id = m.id
        LEFT JOIN members im ON l.insurer_member_id = im.id
        LEFT JOIN (
            SELECT loan_id, SUM(amount) AS paid
            FROM repayments
            WHERE is_void = 0
            GROUP BY loan_id
        ) r ON l.id = r.loan_id
        WHERE l.is_void = 0
          AND l.loan_date BETWEEN ? AND ?
        HAVING remaining_balance > 0
        ORDER BY l.due_date ASC, l.id ASC
    ");
    if (!$stmt) {
        log_app_error('rp_get_loans_overview: ' . $conn->error);
        return [];
    }
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $result = $stmt->get_result();

    $today = new DateTime(date('Y-m-d') . ' 00:00:00');
    $loans = [];
    while ($row = $result->fetch_assoc()) {
        $due = DateTime::createFromFormat('Y-m-d', (string)$row['due_date']);
        $daysOverdue = ($due && $due < $today) ? (int)$today->diff($due)->format('%a') : 0;
        $row['days_overdue'] = $daysOverdue;
        $row['status'] = $daysOverdue > 0 ? 'OVERDUE' : 'ACTIVE';
        $row['principal'] = round((float)$row['principal'], 2);
        $row['total_due'] = round((float)$row['total_due'], 2);
        $row['amount_paid'] = round((float)$row['amount_paid'], 2);
        $row['remaining_balance'] = round((float)$row['remaining_balance'], 2);
        $loans[] = $row;
    }
    $stmt->close();
    return $loans;
}

/**
 * Member contributions (Umugabane / member-tagged income) for a range.
 *
 * @return array<int,array<string,mixed>>
 */
function rp_get_member_contributions(mysqli $conn, string $from, string $to): array {
    $stmt = $conn->prepare("
        SELECT t.id, t.transaction_date, t.amount, t.description,
               COALESCE(m.full_name, 'Untagged') AS member_name,
               COALESCE(s.source_name, 'Income') AS source_name,
               COALESCE(a.account_name, 'Unknown') AS account_name
        FROM transactions t
        LEFT JOIN members m ON t.member_id = m.id
        LEFT JOIN income_sources s ON t.source_id = s.id
        LEFT JOIN financial_accounts a ON t.account_id = a.id
        WHERE t.transaction_type = 'INCOME' AND t.is_void = 0
          AND (t.member_id IS NOT NULL OR s.source_name = 'Umugabane')
          AND t.transaction_date BETWEEN ? AND ?
        ORDER BY t.transaction_date ASC, t.id ASC
    ");
    if (!$stmt) {
        log_app_error('rp_get_member_contributions: ' . $conn->error);
        return [];
    }
    $stmt->bind_param('ss', $from, $to);
    $stmt->execute();
    $result = $stmt->get_result();

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $row['amount'] = round((float)$row['amount'], 2);
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}
