<?php
// ======================================================================
// F5 Import helpers (CSV/XLSX best-effort). No external libraries.
// ======================================================================

function import_allowed_types(): array {
    return ['members', 'member_shares', 'income', 'expenses', 'repayments'];
}

function import_type_label(string $type): string {
    $map = [
        'members' => 'Members',
        'member_shares' => 'Member Shares (Capital)',
        'income' => 'Income',
        'expenses' => 'Expenses',
        'repayments' => 'Repayments',
    ];
    return $map[$type] ?? $type;
}

function import_template_headers(string $type): array {
    switch ($type) {
        case 'members':
            return ['full_name', 'phone', 'notes'];
        case 'member_shares':
            return ['member_id', 'account_name', 'amount', 'share_date', 'share_type', 'notes'];
        case 'income':
            return ['source_name', 'account_name', 'member_id', 'amount', 'transaction_date', 'description'];
        case 'expenses':
            return ['category_name', 'account_name', 'amount', 'transaction_date', 'description'];
        case 'repayments':
            return ['loan_id', 'account_name', 'amount', 'payment_date', 'notes'];
        default:
            return [];
    }
}

function import_normalize_header(string $h): string {
    $h = trim((string)$h);
    $h = preg_replace('/^\xEF\xBB\xBF/', '', $h); // BOM
    $h = strtolower($h);
    $h = preg_replace('/[^a-z0-9_]+/', '_', $h);
    $h = trim($h, '_');
    return $h;
}

function import_read_csv(string $path): array {
    $fh = fopen($path, 'r');
    if (!$fh) {
        throw new RuntimeException('Unable to read CSV file.');
    }
    $headers = null;
    $rows = [];
    $lineNo = 0;
    while (($data = fgetcsv($fh)) !== false) {
        $lineNo++;
        if ($lineNo === 1) {
            $headers = array_map('import_normalize_header', $data);
            continue;
        }
        // skip empty lines
        $allEmpty = true;
        foreach ($data as $v) { if (trim((string)$v) !== '') { $allEmpty = false; break; } }
        if ($allEmpty) continue;
        $row = [];
        foreach ($headers as $i => $h) {
            if ($h === '') continue;
            $row[$h] = isset($data[$i]) ? trim((string)$data[$i]) : '';
        }
        $row['_line'] = $lineNo;
        $rows[] = $row;
    }
    fclose($fh);
    if (!$headers) {
        throw new RuntimeException('CSV file is empty or missing headers.');
    }
    return $rows;
}

function import_xlsx_col_index(string $cellRef): int {
    if (!preg_match('/([A-Z]+)/', strtoupper($cellRef), $m)) return 0;
    $letters = $m[1];
    $num = 0;
    $len = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $num = $num * 26 + (ord($letters[$i]) - 64);
    }
    return $num - 1;
}

function import_read_xlsx(string $path): array {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('XLSX import needs ZipArchive, which is not available. Save the file as CSV and import it.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('Unable to open XLSX file. Save the file as CSV and import it.');
    }

    $shared = [];
    $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($sharedXml !== false) {
        $sx = @simplexml_load_string($sharedXml);
        if ($sx && isset($sx->si)) {
            foreach ($sx->si as $si) {
                if (isset($si->t)) {
                    $shared[] = (string)$si->t;
                } else {
                    // rich text
                    $text = '';
                    if (isset($si->r)) {
                        foreach ($si->r as $r) { $text .= (string)$r->t; }
                    }
                    $shared[] = $text;
                }
            }
        }
    }

    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    if ($sheetXml === false) {
        // try first sheet found
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (preg_match('#xl/worksheets/sheet.*\.xml$#', $name)) { $sheetXml = $zip->getFromName($name); break; }
        }
    }
    $zip->close();
    if ($sheetXml === false) {
        throw new RuntimeException('Could not read worksheet from XLSX. Save the file as CSV and import it.');
    }
    $sx = @simplexml_load_string($sheetXml);
    if (!$sx || !isset($sx->sheetData)) {
        throw new RuntimeException('Could not parse XLSX worksheet. Save the file as CSV and import it.');
    }

    $rows = [];
    $headers = null;
    $lineNo = 0;
    foreach ($sx->sheetData->row as $row) {
        $lineNo++;
        $cells = [];
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            $idx = import_xlsx_col_index($ref);
            $type = (string)$c['t'];
            $val = '';
            if ($type === 's') {
                $si = (int)((string)$c->v);
                $val = $shared[$si] ?? '';
            } elseif ($type === 'inlineStr') {
                $val = isset($c->is->t) ? (string)$c->is->t : '';
            } else {
                $val = isset($c->v) ? (string)$c->v : '';
            }
            $cells[$idx] = trim((string)$val);
        }
        if (empty($cells)) continue;
        ksort($cells);
        $max = max(array_keys($cells));
        $flat = [];
        for ($i = 0; $i <= $max; $i++) $flat[$i] = $cells[$i] ?? '';

        if ($headers === null) {
            $headers = array_map('import_normalize_header', $flat);
            continue;
        }
        $allEmpty = true;
        foreach ($flat as $v) { if (trim((string)$v) !== '') { $allEmpty = false; break; } }
        if ($allEmpty) continue;
        $assoc = [];
        foreach ($headers as $i => $h) {
            if ($h === '') continue;
            $assoc[$h] = $flat[$i] ?? '';
        }
        $assoc['_line'] = $lineNo;
        $rows[] = $assoc;
    }
    if (!$headers) {
        throw new RuntimeException('XLSX file is empty or missing headers. Save the file as CSV and import it.');
    }
    return $rows;
}

function import_read_file(string $path, string $originalName): array {
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if ($ext === 'csv') return import_read_csv($path);
    if ($ext === 'xlsx') return import_read_xlsx($path);
    throw new RuntimeException('Unsupported file type. Please upload a CSV or XLSX file.');
}

function import_parse_decimal($value): ?float {
    $v = trim((string)$value);
    if ($v === '') return null;
    $v = str_replace([',', ' '], ['', ''], $v);
    if (!is_numeric($v)) return null;
    return round((float)$v, 2);
}

function import_parse_date($value): ?string {
    $v = trim((string)$value);
    if ($v === '') return null;
    // Excel serial date number
    if (is_numeric($v) && (float)$v > 20000 && (float)$v < 80000) {
        $days = (int)floor((float)$v);
        $dt = new DateTime('1899-12-30');
        $dt->modify('+' . $days . ' days');
        return $dt->format('Y-m-d');
    }
    $dt = DateTime::createFromFormat('Y-m-d', $v);
    if ($dt && $dt->format('Y-m-d') === $v) return $v;
    $dt2 = DateTime::createFromFormat('d/m/Y', $v);
    if ($dt2 && $dt2->format('d/m/Y') === $v) return $dt2->format('Y-m-d');
    $dt3 = DateTime::createFromFormat('m/d/Y', $v);
    if ($dt3 && $dt3->format('m/d/Y') === $v) return $dt3->format('Y-m-d');
    return null;
}

function import_lookup_account(mysqli $conn, string $name): ?int {
    $name = trim($name);
    if ($name === '') return null;
    $stmt = $conn->prepare("SELECT id FROM financial_accounts WHERE LOWER(TRIM(account_name)) = LOWER(TRIM(?)) LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (int)$row['id'] : null;
}

function import_lookup_source(mysqli $conn, string $name): ?int {
    $name = trim($name);
    if ($name === '') return null;
    $stmt = $conn->prepare("SELECT id FROM income_sources WHERE LOWER(TRIM(source_name)) = LOWER(TRIM(?)) LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (int)$row['id'] : null;
}

function import_lookup_category(mysqli $conn, string $name): ?int {
    $name = trim($name);
    if ($name === '') return null;
    $stmt = $conn->prepare("SELECT id FROM expense_categories WHERE LOWER(TRIM(category_name)) = LOWER(TRIM(?)) LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (int)$row['id'] : null;
}

function import_lookup_member(mysqli $conn, $memberIdOrName): ?int {
    $v = trim((string)$memberIdOrName);
    if ($v === '') return null;
    if (ctype_digit($v)) {
        $id = (int)$v;
        $stmt = $conn->prepare("SELECT id FROM members WHERE id = ? LIMIT 1");
        if (!$stmt) return null;
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? (int)$row['id'] : null;
    }
    $stmt = $conn->prepare("SELECT id FROM members WHERE LOWER(TRIM(full_name)) = LOWER(TRIM(?)) LIMIT 1");
    if (!$stmt) return null;
    $stmt->bind_param('s', $v);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (int)$row['id'] : null;
}

function import_validate_rows(string $type, array $rows, mysqli $conn): array {
    $valid = [];
    $errors = [];
    $seen = [];

    foreach ($rows as $i => $row) {
        $line = (int)($row['_line'] ?? ($i + 2));
        $rowErrors = [];
        $clean = ['_line' => $line];

        if ($type === 'members') {
            $fullName = trim((string)($row['full_name'] ?? ''));
            $phone = trim((string)($row['phone'] ?? ''));
            $notes = trim((string)($row['notes'] ?? ''));
            if ($fullName === '') $rowErrors[] = 'full_name is required.';
            if ($phone !== '' && !preg_match('/^[0-9]{9,15}$/', $phone)) $rowErrors[] = 'phone must be 9-15 digits (or empty).';
            $key = strtolower($fullName . '|' . $phone);
            if ($fullName !== '' && isset($seen[$key])) $rowErrors[] = 'Duplicate member row in file.';
            $seen[$key] = true;
            $clean += ['full_name' => $fullName, 'phone' => $phone, 'notes' => $notes];
        }
        elseif ($type === 'member_shares') {
            $memberId = import_lookup_member($conn, $row['member_id'] ?? ($row['member_name'] ?? ''));
            $accountId = import_lookup_account($conn, (string)($row['account_name'] ?? ''));
            $amount = import_parse_decimal($row['amount'] ?? '');
            $date = import_parse_date($row['share_date'] ?? ($row['date'] ?? ''));
            $shareType = trim((string)($row['share_type'] ?? 'Ordinary'));
            $notes = trim((string)($row['notes'] ?? ''));
            if (!$memberId) $rowErrors[] = 'member not found (use member_id or existing name).';
            if (!$accountId) $rowErrors[] = 'account_name not found.';
            if ($amount === null || $amount <= 0) $rowErrors[] = 'amount must be greater than 0.';
            if ($date === null) $rowErrors[] = 'share_date is invalid (use YYYY-MM-DD).';
            $clean += ['member_id'=>$memberId,'account_id'=>$accountId,'amount'=>$amount,'share_date'=>$date,'share_type'=>$shareType,'notes'=>$notes];
        }
        elseif ($type === 'income') {
            $sourceId = import_lookup_source($conn, (string)($row['source_name'] ?? ''));
            $accountId = import_lookup_account($conn, (string)($row['account_name'] ?? ''));
            $memberId = trim((string)($row['member_id'] ?? '')) === '' ? null : import_lookup_member($conn, $row['member_id']);
            $amount = import_parse_decimal($row['amount'] ?? '');
            $date = import_parse_date($row['transaction_date'] ?? ($row['date'] ?? ''));
            $desc = trim((string)($row['description'] ?? ''));
            if (!$sourceId) $rowErrors[] = 'source_name not found.';
            if (!$accountId) $rowErrors[] = 'account_name not found.';
            if (trim((string)($row['member_id'] ?? '')) !== '' && !$memberId) $rowErrors[] = 'member_id not found.';
            if ($amount === null || $amount <= 0) $rowErrors[] = 'amount must be greater than 0.';
            if ($date === null) $rowErrors[] = 'transaction_date is invalid (use YYYY-MM-DD).';
            $clean += ['source_id'=>$sourceId,'account_id'=>$accountId,'member_id'=>$memberId,'amount'=>$amount,'transaction_date'=>$date,'description'=>$desc];
        }
        elseif ($type === 'expenses') {
            $categoryId = import_lookup_category($conn, (string)($row['category_name'] ?? ''));
            $accountId = import_lookup_account($conn, (string)($row['account_name'] ?? ''));
            $amount = import_parse_decimal($row['amount'] ?? '');
            $date = import_parse_date($row['transaction_date'] ?? ($row['date'] ?? ''));
            $desc = trim((string)($row['description'] ?? ''));
            if (!$categoryId) $rowErrors[] = 'category_name not found.';
            if (!$accountId) $rowErrors[] = 'account_name not found.';
            if ($amount === null || $amount <= 0) $rowErrors[] = 'amount must be greater than 0.';
            if ($date === null) $rowErrors[] = 'transaction_date is invalid (use YYYY-MM-DD).';
            $clean += ['expense_category_id'=>$categoryId,'account_id'=>$accountId,'amount'=>$amount,'transaction_date'=>$date,'description'=>$desc];
        }
        elseif ($type === 'repayments') {
            $loanId = trim((string)($row['loan_id'] ?? ''));
            $loanId = ctype_digit($loanId) ? (int)$loanId : 0;
            $accountId = import_lookup_account($conn, (string)($row['account_name'] ?? ''));
            $amount = import_parse_decimal($row['amount'] ?? '');
            $date = import_parse_date($row['payment_date'] ?? ($row['date'] ?? ''));
            $notes = trim((string)($row['notes'] ?? ''));
            if ($loanId <= 0) $rowErrors[] = 'loan_id is required.';
            if (!$accountId) $rowErrors[] = 'account_name not found.';
            if ($amount === null || $amount <= 0) $rowErrors[] = 'amount must be greater than 0.';
            if ($date === null) $rowErrors[] = 'payment_date is invalid (use YYYY-MM-DD).';
            // DB checks for loan existence/remaining done at confirm time too (transaction-safe)
            $clean += ['loan_id'=>$loanId,'account_id'=>$accountId,'amount'=>$amount,'payment_date'=>$date,'notes'=>$notes];
        }
        else {
            $rowErrors[] = 'Unsupported import type.';
        }

        if (!empty($rowErrors)) {
            $errors[] = ['line' => $line, 'errors' => $rowErrors, 'row' => $row];
        } else {
            $valid[] = $clean;
        }
    }

    return ['valid' => $valid, 'errors' => $errors];
}
