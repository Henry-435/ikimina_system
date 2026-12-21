<?php
// ======================================================================
// Loan interest helpers (F2 Monthly Loan Interest)
// - UPFRONT: existing behavior.
// - MONTHLY: interest amount is entered manually each month during loan period.
//   Repayment allocation: interest first, then principal.
// No external dependencies.
// ======================================================================

function loan_interest_normalize_model($model): string {
    $model = strtoupper(trim((string)$model));
    return in_array($model, ['UPFRONT', 'MONTHLY'], true) ? $model : 'UPFRONT';
}

function loan_interest_months_charged($termMonths): int {
    $n = (int)$termMonths;
    return $n >= 1 ? $n : 1;
}

function loan_interest_total(float $principal, float $monthlyRatePercent, int $termMonths): float {
    $months = loan_interest_months_charged($termMonths);
    return round($principal * ($monthlyRatePercent / 100.0) * $months, 2);
}

function loan_interest_due_date(string $loanDate, int $termMonths): string {
    $months = loan_interest_months_charged($termMonths);
    $dt = DateTime::createFromFormat('Y-m-d', $loanDate);
    if (!$dt) {
        return $loanDate;
    }
    $dt->modify('+' . $months . ' months');
    return $dt->format('Y-m-d');
}

/**
 * Build monthly schedule rows. Last row adjusted so sum matches total interest.
 * @return array<int,array{month_no:int,due_date:string,interest_due:float}>
 */
function loan_interest_build_schedule(float $principal, float $monthlyRatePercent, int $termMonths, string $loanDate): array {
    $months = loan_interest_months_charged($termMonths);
    $total = loan_interest_total($principal, $monthlyRatePercent, $months);
    $perMonth = round($principal * ($monthlyRatePercent / 100.0), 2);
    $rows = [];
    $sum = 0.0;
    $base = DateTime::createFromFormat('Y-m-d', $loanDate) ?: new DateTime($loanDate);
    for ($i = 1; $i <= $months; $i++) {
        $due = clone $base;
        $due->modify('+' . $i . ' months');
        $amount = ($i < $months) ? $perMonth : round($total - $sum, 2);
        if ($amount < 0) $amount = 0.00;
        $rows[] = [
            'month_no' => $i,
            'due_date' => $due->format('Y-m-d'),
            'interest_due' => round($amount, 2),
        ];
        $sum = round($sum + $amount, 2);
    }
    return $rows;
}

function loan_interest_insert_schedule(mysqli $conn, int $loanId, float $principal, float $monthlyRatePercent, int $termMonths, string $loanDate): void {
    $rows = loan_interest_build_schedule($principal, $monthlyRatePercent, $termMonths, $loanDate);
    $stmt = $conn->prepare("INSERT INTO loan_interest_schedule (loan_id, month_no, due_date, interest_due, interest_paid) VALUES (?, ?, ?, ?, 0.00)");
    if (!$stmt) {
        throw new Exception('Unable to prepare loan interest schedule.');
    }
    foreach ($rows as $r) {
        $monthNo = (int)$r['month_no'];
        $dueDate = (string)$r['due_date'];
        $interestDue = (float)$r['interest_due'];
        $stmt->bind_param('iisd', $loanId, $monthNo, $dueDate, $interestDue);
        if (!$stmt->execute()) {
            $err = $conn->error;
            $stmt->close();
            throw new Exception('Unable to save loan interest schedule. ' . $err);
        }
    }
    $stmt->close();
}

function loan_interest_delete_schedule(mysqli $conn, int $loanId): void {
    $stmt = $conn->prepare("DELETE FROM loan_interest_schedule WHERE loan_id = ?");
    if (!$stmt) {
        throw new Exception('Unable to prepare schedule cleanup.');
    }
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Add one manual monthly interest charge to a MONTHLY loan.
 * Must be called inside an open transaction.
 * @return array{schedule_id:int,month_no:int}
 */
function loan_interest_add_manual(mysqli $conn, int $loanId, string $dueDate, float $interestDue, ?string $note = null): array {
    $lock = $conn->prepare("SELECT id, principal, interest_amount, total_due, status, due_date, interest_model, is_void FROM loans WHERE id = ? FOR UPDATE");
    if (!$lock) throw new Exception('Unable to lock loan.');
    $lock->bind_param('i', $loanId);
    $lock->execute();
    $loan = $lock->get_result()->fetch_assoc();
    $lock->close();
    if (!$loan) throw new Exception('Loan not found.');
    if ((int)($loan['is_void'] ?? 0) === 1) {
        throw new Exception('Cannot add interest to a voided loan.');
    }
    if (loan_interest_normalize_model($loan['interest_model'] ?? 'UPFRONT') !== 'MONTHLY') {
        throw new Exception('Manual monthly interest can only be added to MONTHLY loans.');
    }
    if (strtoupper((string)($loan['status'] ?? '')) === 'COMPLETED') {
        throw new Exception('Cannot add interest to a completed loan.');
    }

    $nextStmt = $conn->prepare("SELECT COALESCE(MAX(month_no), 0) + 1 AS next_no FROM loan_interest_schedule WHERE loan_id = ? FOR UPDATE");
    if (!$nextStmt) throw new Exception('Unable to prepare schedule number.');
    $nextStmt->bind_param('i', $loanId);
    $nextStmt->execute();
    $nextRow = $nextStmt->get_result()->fetch_assoc();
    $nextStmt->close();
    $monthNo = (int)($nextRow['next_no'] ?? 1);
    if ($monthNo < 1) $monthNo = 1;

    $ins = $conn->prepare("INSERT INTO loan_interest_schedule (loan_id, month_no, due_date, interest_due, interest_paid) VALUES (?, ?, ?, ?, 0.00)");
    if (!$ins) throw new Exception('Unable to prepare interest schedule row.');
    $interestDue = round($interestDue, 2);
    $ins->bind_param('iisd', $loanId, $monthNo, $dueDate, $interestDue);
    if (!$ins->execute()) {
        $err = $conn->error;
        $ins->close();
        throw new Exception('Unable to save monthly interest. ' . $err);
    }
    $scheduleId = (int)$ins->insert_id;
    $ins->close();

    $newInterest = round(((float)$loan['interest_amount']) + $interestDue, 2);
    $newTotalDue = round(((float)$loan['principal']) + $newInterest, 2);

    // Keep loan due date as the latest due date entered (or existing if later)
    $loanDueDate = (string)$loan['due_date'];
    if ($dueDate > $loanDueDate) {
        $loanDueDate = $dueDate;
    }

    // Recalculate status from active repayments
    $paidStmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) AS paid FROM repayments WHERE loan_id = ? AND is_void = 0");
    if (!$paidStmt) throw new Exception('Unable to read repayments.');
    $paidStmt->bind_param('i', $loanId);
    $paidStmt->execute();
    $paid = round((float)($paidStmt->get_result()->fetch_assoc()['paid'] ?? 0), 2);
    $paidStmt->close();

    $newStatus = loan_interest_new_status($newTotalDue, $paid, $loanDueDate);

    $up = $conn->prepare("UPDATE loans SET interest_amount = ?, total_due = ?, due_date = ?, status = ? WHERE id = ?");
    if (!$up) throw new Exception('Unable to update loan totals.');
    $up->bind_param('ddssi', $newInterest, $newTotalDue, $loanDueDate, $newStatus, $loanId);
    if (!$up->execute()) {
        $err = $conn->error;
        $up->close();
        throw new Exception('Unable to update loan totals. ' . $err);
    }
    $up->close();

    return ['schedule_id' => $scheduleId, 'month_no' => $monthNo];
}

/**
 * Allocate a payment for a MONTHLY loan across unpaid interest schedule rows.
 * Must be called inside an open transaction.
 * @return array{interest_part:float,principal_part:float}
 */
function loan_interest_allocate_payment(mysqli $conn, int $loanId, float $amount): array {
    $remaining = round($amount, 2);
    $interestPart = 0.0;

    $stmt = $conn->prepare("SELECT id, interest_due, interest_paid FROM loan_interest_schedule WHERE loan_id = ? ORDER BY month_no ASC, id ASC FOR UPDATE");
    if (!$stmt) {
        throw new Exception('Unable to read loan interest schedule.');
    }
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();

    $upd = $conn->prepare("UPDATE loan_interest_schedule SET interest_paid = ? WHERE id = ?");
    if (!$upd) {
        throw new Exception('Unable to prepare schedule update.');
    }

    foreach ($rows as $row) {
        if ($remaining <= 0) break;
        $due = round((float)$row['interest_due'], 2);
        $paid = round((float)$row['interest_paid'], 2);
        $unpaid = round($due - $paid, 2);
        if ($unpaid <= 0) continue;
        $pay = min($remaining, $unpaid);
        $newPaid = round($paid + $pay, 2);
        $scheduleId = (int)$row['id'];
        $upd->bind_param('di', $newPaid, $scheduleId);
        if (!$upd->execute()) {
            $upd->close();
            throw new Exception('Unable to update loan interest schedule.');
        }
        $interestPart = round($interestPart + $pay, 2);
        $remaining = round($remaining - $pay, 2);
    }
    $upd->close();

    $principalPart = round($amount - $interestPart, 2);
    if ($principalPart < 0) $principalPart = 0.00;
    $diff = round($amount - ($interestPart + $principalPart), 2);
    if ($diff !== 0.00) {
        $principalPart = round($principalPart + $diff, 2);
    }
    return ['interest_part' => round($interestPart, 2), 'principal_part' => round($principalPart, 2)];
}

/**
 * Reverse a previously-allocated MONTHLY repayment's interest from schedule.
 * Must be called inside an open transaction.
 */
function loan_interest_reverse_payment(mysqli $conn, int $loanId, float $interestPart): void {
    $remaining = round($interestPart, 2);
    if ($remaining <= 0) return;

    $stmt = $conn->prepare("SELECT id, interest_paid FROM loan_interest_schedule WHERE loan_id = ? ORDER BY month_no DESC, id DESC FOR UPDATE");
    if (!$stmt) {
        throw new Exception('Unable to read loan interest schedule for reversal.');
    }
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) { $rows[] = $row; }
    $stmt->close();

    $upd = $conn->prepare("UPDATE loan_interest_schedule SET interest_paid = ? WHERE id = ?");
    if (!$upd) throw new Exception('Unable to prepare schedule reversal.');
    foreach ($rows as $row) {
        if ($remaining <= 0) break;
        $paid = round((float)$row['interest_paid'], 2);
        if ($paid <= 0) continue;
        $take = min($remaining, $paid);
        $newPaid = round($paid - $take, 2);
        $scheduleId = (int)$row['id'];
        $upd->bind_param('di', $newPaid, $scheduleId);
        if (!$upd->execute()) { $upd->close(); throw new Exception('Unable to reverse loan interest schedule.'); }
        $remaining = round($remaining - $take, 2);
    }
    $upd->close();
}

function loan_interest_new_status(float $totalDue, float $amountPaid, string $dueDate): string {
    $totalDue = round($totalDue, 2);
    $amountPaid = round($amountPaid, 2);
    if ($amountPaid >= $totalDue) return 'COMPLETED';
    if ($dueDate < date('Y-m-d')) return 'OVERDUE';
    return 'ACTIVE';
}

function loan_interest_format_money(float $amount): string {
    return number_format($amount, 2);
}
