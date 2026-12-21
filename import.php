<?php
// ======================================================================
// F5 - Import from file (CSV/XLSX best-effort)
// Preview first, then explicit confirm. No hard deletes. Undo = void.
// ======================================================================

$pageTitle = 'Import Data - Ikimina';
$activePage = 'import';

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/import_helpers.php';
require_once __DIR__ . '/includes/loan_interest.php';

require_admin();
$currentUser = current_user();

$message = '';
$messageType = '';

$maxRows = 500;
$maxFileSize = 2 * 1024 * 1024; // 2MB

// Template download
$template = (string)($_GET['template'] ?? '');
if ($template !== '') {
    if (!in_array($template, import_allowed_types(), true)) {
        http_response_code(400);
        echo 'Invalid template type.';
        exit;
    }
    $headers = import_template_headers($template);
    $filename = 'ikimina_import_template_' . $template . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers);
    // sample row
    $samples = [
        'members' => ['John Doe', '0788000000', 'Optional note'],
        'member_shares' => ['1', 'Cash', '5000', date('Y-m-d'), 'Ordinary', 'Optional note'],
        'income' => ['Member contribution', 'Cash', '1', '10000', date('Y-m-d'), 'Optional description'],
        'expenses' => ['Transport', 'Cash', '2500', date('Y-m-d'), 'Optional description'],
        'repayments' => ['1', 'Cash', '5000', date('Y-m-d'), 'Optional note'],
    ];
    if (isset($samples[$template])) fputcsv($out, $samples[$template]);
    fclose($out);
    exit;
}

function import_preview_key(string $token): string { return 'import_preview_' . $token; }

if (isset($_GET['cancel_preview'])) {
    $tok = preg_replace('/[^a-f0-9]/', '', (string)$_GET['cancel_preview']);
    if ($tok !== '') unset($_SESSION[import_preview_key($tok)]);
    header('Location: import.php');
    exit;
}

// Undo batch (void imported rows)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['undo_batch'])) {
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf_token($token)) {
        $message = 'Security verification failed. Please try again.';
        $messageType = 'error';
    } else {
        $batchId = filter_input(INPUT_POST, 'batch_id', FILTER_VALIDATE_INT);
        $reason = trim((string)($_POST['undo_reason'] ?? ''));
        if (!$batchId || $reason === '') {
            $message = 'Batch and reason are required to undo an import.';
            $messageType = 'error';
        } else {
            try {
                $conn->begin_transaction();
                $bStmt = $conn->prepare("SELECT id, import_type, status FROM import_batches WHERE id = ? FOR UPDATE");
                if (!$bStmt) throw new Exception('Unable to read batch.');
                $bStmt->bind_param('i', $batchId);
                $bStmt->execute();
                $batch = $bStmt->get_result()->fetch_assoc();
                $bStmt->close();
                if (!$batch) throw new Exception('Import batch not found.');
                if (($batch['status'] ?? '') === 'ROLLED_BACK') throw new Exception('This batch is already undone.');
                $type = (string)$batch['import_type'];
                $userId = (int)$currentUser['id'];

                if ($type === 'members') {
                    throw new Exception('Members import cannot be auto-undone in this version. Remove unused members manually if needed.');
                }

                $affected = 0;
                if ($type === 'income' || $type === 'expenses') {
                    $up = $conn->prepare("UPDATE transactions SET is_void=1, void_reason=?, voided_by=?, voided_at=NOW() WHERE import_batch_id=? AND is_void=0");
                    $up->bind_param('sii', $reason, $userId, $batchId);
                    $up->execute(); $affected = $up->affected_rows; $up->close();
                } elseif ($type === 'member_shares') {
                    $up = $conn->prepare("UPDATE member_shares SET is_void=1, void_reason=?, voided_by=?, voided_at=NOW() WHERE import_batch_id=? AND is_void=0");
                    $up->bind_param('sii', $reason, $userId, $batchId);
                    $up->execute(); $affected = $up->affected_rows; $up->close();
                } elseif ($type === 'repayments') {
                    // Void repayments one by one to reverse monthly interest schedule safely.
                    $rStmt = $conn->prepare("SELECT id FROM repayments WHERE import_batch_id=? AND is_void=0 ORDER BY id DESC");
                    $rStmt->bind_param('i', $batchId);
                    $rStmt->execute();
                    $res = $rStmt->get_result();
                    $ids = [];
                    while ($rw = $res->fetch_assoc()) $ids[] = (int)$rw['id'];
                    $rStmt->close();
                    foreach ($ids as $repId) {
                        $lock = $conn->prepare("SELECT id, loan_id, amount, interest_part, is_void FROM repayments WHERE id=? FOR UPDATE");
                        $lock->bind_param('i', $repId);
                        $lock->execute();
                        $rep = $lock->get_result()->fetch_assoc();
                        $lock->close();
                        if (!$rep || (int)$rep['is_void'] === 1) continue;
                        $loanId = (int)$rep['loan_id'];
                        $lStmt = $conn->prepare("SELECT id, total_due, due_date, interest_model FROM loans WHERE id=? FOR UPDATE");
                        $lStmt->bind_param('i', $loanId);
                        $lStmt->execute();
                        $loan = $lStmt->get_result()->fetch_assoc();
                        $lStmt->close();
                        $up = $conn->prepare("UPDATE repayments SET is_void=1, void_reason=?, voided_by=?, voided_at=NOW() WHERE id=? AND is_void=0");
                        $up->bind_param('sii', $reason, $userId, $repId);
                        $up->execute();
                        $affected += $up->affected_rows;
                        $up->close();
                        if ($loan) {
                            $model = loan_interest_normalize_model($loan['interest_model'] ?? 'UPFRONT');
                            $interestPart = round((float)($rep['interest_part'] ?? 0), 2);
                            if ($model === 'MONTHLY' && $interestPart > 0) {
                                loan_interest_reverse_payment($conn, $loanId, $interestPart);
                            }
                            $sumStmt = $conn->prepare("SELECT COALESCE(SUM(amount),0) AS paid FROM repayments WHERE loan_id=? AND is_void=0");
                            $sumStmt->bind_param('i', $loanId);
                            $sumStmt->execute();
                            $newPaid = round((float)$sumStmt->get_result()->fetch_assoc()['paid'], 2);
                            $sumStmt->close();
                            $newStatus = loan_interest_new_status((float)$loan['total_due'], $newPaid, (string)$loan['due_date']);
                            $upL = $conn->prepare("UPDATE loans SET status=? WHERE id=?");
                            $upL->bind_param('si', $newStatus, $loanId);
                            $upL->execute(); $upL->close();
                        }
                    }
                } else {
                    throw new Exception('Unsupported batch type.');
                }

                $bUp = $conn->prepare("UPDATE import_batches SET status='ROLLED_BACK', notes = CONCAT(COALESCE(notes,''), ?) WHERE id=?");
                $note = "\n[UNDO " . date('Y-m-d H:i:s') . "] " . $reason . " (rows voided: " . $affected . ")";
                $bUp->bind_param('si', $note, $batchId);
                $bUp->execute();
                $bUp->close();

                $conn->commit();
                log_activity($conn, 'VOID', 'import_batch', $batchId, 'Undo import batch: ' . $reason . ' (affected ' . $affected . ')');
                $message = 'Import batch undone. Rows voided: ' . $affected . '.';
                $messageType = 'warning';
            } catch (Throwable $e) {
                $conn->rollback();
                log_app_error('Import undo failed: ' . $e->getMessage());
                $message = 'Unable to undo import batch. ' . htmlspecialchars($e->getMessage());
                $messageType = 'error';
            }
        }
    }
}

$preview = null;
$previewToken = '';

// Confirm import
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_import'])) {
    $token = $_POST['csrf_token'] ?? '';
    $previewToken = preg_replace('/[^a-f0-9]/', '', (string)($_POST['preview_token'] ?? ''));
    $key = import_preview_key($previewToken);
    $preview = $_SESSION[$key] ?? null;
    if (!verify_csrf_token($token) || !$preview) {
        $message = 'Import preview expired or security check failed. Please upload again.';
        $messageType = 'error';
        $preview = null;
    } else {
        $type = (string)$preview['type'];
        $rows = $preview['rows'];
        $filename = (string)$preview['filename'];
        $fileHash = (string)$preview['file_hash'];
        $userId = (int)$currentUser['id'];

        try {
            $conn->begin_transaction();

            // create batch (file hash warning shown at preview; still recorded)
            $rowCount = count($rows);
            $successCount = 0;
            $notes = 'Imported via web import';
            $bIns = $conn->prepare("INSERT INTO import_batches (import_type, file_name, file_hash, rows_total, rows_ok, rows_failed, status, imported_by, notes) VALUES (?,?,?,?,?,0,'IMPORTED',?,?)");
            if (!$bIns) throw new Exception('Unable to create import batch.');
            // types: type(s), file_name(s), file_hash(s), rows_total(i), rows_ok(i), imported_by(i), notes(s)
            $bIns->bind_param('sssiiis', $type, $filename, $fileHash, $rowCount, $rowCount, $userId, $notes);
            if (!$bIns->execute()) { $err=$conn->error; $bIns->close(); throw new Exception('Unable to save import batch. '.$err); }
            $batchId = (int)$bIns->insert_id;
            $bIns->close();

            foreach ($rows as $r) {
                if ($type === 'members') {
                    $stmt = $conn->prepare("INSERT INTO members (full_name, phone, notes, import_batch_id) VALUES (?,?,?,?)");
                    if (!$stmt) throw new Exception('Unable to prepare member import.');
                    $stmt->bind_param('sssi', $r['full_name'], $r['phone'], $r['notes'], $batchId);
                    if (!$stmt->execute()) { $err=$conn->error; $stmt->close(); throw new Exception('Unable to import member row (line '.$r['_line'].'): '.$err); }
                    $stmt->close();
                }
                elseif ($type === 'member_shares') {
                    $stmt = $conn->prepare("INSERT INTO member_shares (member_id, account_id, amount, share_type, share_date, notes, created_by, is_void, import_batch_id) VALUES (?,?,?, ?,?,?,?,0,?)");
                    if (!$stmt) throw new Exception('Unable to prepare share import.');
                    $memberId=(int)$r['member_id']; $accountId=(int)$r['account_id']; $amount=(float)$r['amount']; $shareType=(string)$r['share_type']; $shareDate=(string)$r['share_date']; $notesR=(string)$r['notes'];
                    $stmt->bind_param('iidsssii', $memberId, $accountId, $amount, $shareType, $shareDate, $notesR, $userId, $batchId);
                    if (!$stmt->execute()) { $err=$conn->error; $stmt->close(); throw new Exception('Unable to import share row (line '.$r['_line'].'): '.$err); }
                    $stmt->close();
                }
                elseif ($type === 'income') {
                    $stmt = $conn->prepare("INSERT INTO transactions (transaction_type, source_id, account_id, member_id, amount, transaction_date, description, created_by, is_void, import_batch_id) VALUES ('INCOME',?,?,?,?,?,?,?,?,?)");
                    if (!$stmt) throw new Exception('Unable to prepare income import.');
                    $sourceId=(int)$r['source_id']; $accountId=(int)$r['account_id']; $memberId = $r['member_id'] !== null ? (int)$r['member_id'] : null; $amount=(float)$r['amount']; $tDate=(string)$r['transaction_date']; $desc=(string)$r['description'];
                    $stmt->bind_param('iiidssii', $sourceId, $accountId, $memberId, $amount, $tDate, $desc, $userId, $batchId);
                    if (!$stmt->execute()) { $err=$conn->error; $stmt->close(); throw new Exception('Unable to import income row (line '.$r['_line'].'): '.$err); }
                    $stmt->close();
                }
                elseif ($type === 'expenses') {
                    $stmt = $conn->prepare("INSERT INTO transactions (transaction_type, expense_category_id, account_id, amount, transaction_date, description, created_by, is_void, import_batch_id) VALUES ('EXPENSE',?,?,?,?,?,?,0,?)");
                    if (!$stmt) throw new Exception('Unable to prepare expense import.');
                    $catId=(int)$r['expense_category_id']; $accountId=(int)$r['account_id']; $amount=(float)$r['amount']; $tDate=(string)$r['transaction_date']; $desc=(string)$r['description'];
                    $stmt->bind_param('iidssii', $catId, $accountId, $amount, $tDate, $desc, $userId, $batchId);
                    if (!$stmt->execute()) { $err=$conn->error; $stmt->close(); throw new Exception('Unable to import expense row (line '.$r['_line'].'): '.$err); }
                    $stmt->close();
                }
                elseif ($type === 'repayments') {
                    // lock loan and validate remaining at import time
                    $loanId=(int)$r['loan_id']; $accountId=(int)$r['account_id']; $amount=(float)$r['amount']; $pDate=(string)$r['payment_date']; $notesR=(string)$r['notes'];
                    $loanStmt = $conn->prepare("SELECT id, total_due, due_date, is_void, interest_model, principal FROM loans WHERE id = ? FOR UPDATE");
                    if (!$loanStmt) throw new Exception('Unable to read loan for repayment import.');
                    $loanStmt->bind_param('i', $loanId);
                    $loanStmt->execute();
                    $loan = $loanStmt->get_result()->fetch_assoc();
                    $loanStmt->close();
                    if (!$loan || (int)$loan['is_void'] === 1) throw new Exception('Loan not found/voided for row line '.$r['_line'].'.');
                    $paidStmt = $conn->prepare("SELECT COALESCE(SUM(amount),0) AS paid FROM repayments WHERE loan_id=? AND is_void=0");
                    $paidStmt->bind_param('i', $loanId); $paidStmt->execute();
                    $paid = round((float)$paidStmt->get_result()->fetch_assoc()['paid'],2); $paidStmt->close();
                    $remaining = round(((float)$loan['total_due']) - $paid, 2);
                    if ($amount > $remaining) throw new Exception('Repayment exceeds remaining for loan #'.$loanId.' (line '.$r['_line'].'). Remaining: '.number_format($remaining,2));
                    $interestModel = loan_interest_normalize_model($loan['interest_model'] ?? 'UPFRONT');
                    $interestPart = 0.00; $principalPart = round($amount,2); $allocMethod='ACTUAL';
                    if ($interestModel === 'MONTHLY') {
                        $alloc = loan_interest_allocate_payment($conn, $loanId, $amount);
                        $interestPart = round((float)$alloc['interest_part'],2);
                        $principalPart = round((float)$alloc['principal_part'],2);
                    }
                    $ins = $conn->prepare("INSERT INTO repayments (loan_id, amount, payment_date, notes, account_id, created_by, is_void, interest_part, principal_part, allocation_method, import_batch_id) VALUES (?,?,?,?,?,?,0,?,?,?,?)");
                    if (!$ins) throw new Exception('Unable to prepare repayment import.');
                    $ins->bind_param('idssiiddsi', $loanId, $amount, $pDate, $notesR, $accountId, $userId, $interestPart, $principalPart, $allocMethod, $batchId);
                    if (!$ins->execute()) { $err=$conn->error; $ins->close(); throw new Exception('Unable to import repayment row (line '.$r['_line'].'): '.$err); }
                    $ins->close();
                    $newPaid = round($paid + $amount, 2);
                    $newStatus = loan_interest_new_status((float)$loan['total_due'], $newPaid, (string)$loan['due_date']);
                    $upL = $conn->prepare("UPDATE loans SET status=? WHERE id=?");
                    $upL->bind_param('si', $newStatus, $loanId); $upL->execute(); $upL->close();
                }
                $successCount++;
            }

            // update success count
            $u = $conn->prepare("UPDATE import_batches SET rows_ok=? WHERE id=?");
            $u->bind_param('ii', $successCount, $batchId); $u->execute(); $u->close();

            $conn->commit();
            unset($_SESSION[$key]);
            log_activity($conn, 'IMPORT', 'import_batch', $batchId, 'Imported '.$type.' rows: '.$successCount.' from '.$filename);
            $message = 'Import completed successfully. Rows imported: ' . $successCount . '.';
            $messageType = 'success';
            $preview = null;
        } catch (Throwable $e) {
            $conn->rollback();
            log_app_error('Import failed: ' . $e->getMessage());
            $message = 'Import failed. No rows were saved. ' . htmlspecialchars($e->getMessage());
            $messageType = 'error';
        }
    }
}

// Upload & preview
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_import'])) {
    $token = $_POST['csrf_token'] ?? '';
    $type = (string)($_POST['import_type'] ?? '');
    if (!verify_csrf_token($token)) {
        $message = 'Security verification failed. Please try again.';
        $messageType = 'error';
    } elseif (!in_array($type, import_allowed_types(), true)) {
        $message = 'Please select a valid import type.';
        $messageType = 'error';
    } elseif (!isset($_FILES['import_file']) || ($_FILES['import_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $message = 'Please choose a file to upload.';
        $messageType = 'error';
    } else {
        $file = $_FILES['import_file'];
        $origName = (string)$file['name'];
        $size = (int)$file['size'];
        $tmp = (string)$file['tmp_name'];
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'xlsx'], true)) {
            $message = 'Unsupported file type. Please upload CSV or XLSX.';
            $messageType = 'error';
        } elseif ($size <= 0 || $size > $maxFileSize) {
            $message = 'File is too large. Maximum size is 2MB.';
            $messageType = 'error';
        } else {
            try {
                $rows = import_read_file($tmp, $origName);
                if (count($rows) === 0) {
                    throw new RuntimeException('No data rows found in file.');
                }
                if (count($rows) > $maxRows) {
                    throw new RuntimeException('Too many rows (' . count($rows) . '). Maximum is ' . $maxRows . ' rows per import.');
                }
                $validated = import_validate_rows($type, $rows, $conn);
                $fileHash = hash_file('sha256', $tmp) ?: '';
                $dupWarning = '';
                if ($fileHash !== '') {
                    $d = $conn->prepare("SELECT id, imported_at, status FROM import_batches WHERE file_hash = ? AND import_type = ? ORDER BY id DESC LIMIT 1");
                    if ($d) {
                        $d->bind_param('ss', $fileHash, $type);
                        $d->execute();
                        $dup = $d->get_result()->fetch_assoc();
                        $d->close();
                        if ($dup) {
                            $dupWarning = 'Warning: this file was already imported before (Batch #' . (int)$dup['id'] . ', ' . $dup['status'] . ', ' . $dup['imported_at'] . '). Check before confirming.';
                        }
                    }
                }
                $previewToken = bin2hex(random_bytes(16));
                $_SESSION[import_preview_key($previewToken)] = [
                    'type' => $type,
                    'filename' => $origName,
                    'file_hash' => $fileHash,
                    'rows' => $validated['valid'],
                    'errors' => $validated['errors'],
                    'total_rows' => count($rows),
                    'created_at' => date('Y-m-d H:i:s'),
                    'duplicate_warning' => $dupWarning,
                ];
                $preview = $_SESSION[import_preview_key($previewToken)];
                if (!empty($validated['errors'])) {
                    $message = 'Preview ready, but some rows have errors. Fix the file and upload again. No data was saved.';
                    $messageType = 'error';
                } else {
                    $message = 'Preview ready. Review the rows, then click Confirm Import.' . ($dupWarning ? ' ' . $dupWarning : '');
                    $messageType = $dupWarning ? 'warning' : 'success';
                }
            } catch (Throwable $e) {
                log_app_error('Import preview failed: ' . $e->getMessage());
                $message = 'Unable to read this file. ' . htmlspecialchars($e->getMessage());
                $messageType = 'error';
            }
        }
    }
}

// Load preview from token (GET)
if ($preview === null) {
    $pt = preg_replace('/[^a-f0-9]/', '', (string)($_GET['preview_token'] ?? ''));
    if ($pt !== '' && isset($_SESSION[import_preview_key($pt)])) {
        $preview = $_SESSION[import_preview_key($pt)];
        $previewToken = $pt;
    }
}

// Batch list
$batches = $conn->query("SELECT b.*, u.full_name AS created_by_name FROM import_batches b LEFT JOIN users u ON u.id=b.imported_by ORDER BY b.id DESC LIMIT 50");

require_once __DIR__ . '/includes/header.php';
?>

<?php if ($message !== ''): ?>
    <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-title"><span>Import Data from File</span></div>
    <p style="color:var(--text-muted);font-size:13px;margin-bottom:14px;">
        Upload a <strong>CSV</strong> file (recommended for InfinityFree) or a simple <strong>XLSX</strong> file. The system will preview rows first — nothing is saved until you confirm.
    </p>
    <div class="alert alert-info" style="margin-bottom:14px;">
        <strong>Tips:</strong> Use the template for the correct columns. For Excel, if XLSX fails, use <em>Save As → CSV</em> and import the CSV.
        Members import has no auto-undo (review carefully).
    </div>

    <form method="POST" action="import.php" enctype="multipart/form-data" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="upload_import" value="1">

        <div class="form-group">
            <label for="import_type">Import Type <span class="required">*</span></label>
            <select id="import_type" name="import_type" required>
                <option value="">Select type</option>
                <?php foreach (import_allowed_types() as $t): ?>
                    <option value="<?= htmlspecialchars($t) ?>" <?= ((string)($_POST['import_type'] ?? ($preview['type'] ?? '')) === $t) ? 'selected' : '' ?>><?= htmlspecialchars(import_type_label($t)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="import_file">File (CSV or XLSX) <span class="required">*</span></label>
            <input type="file" id="import_file" name="import_file" accept=".csv,.xlsx" required>
            <span class="input-hint">Max 2MB, max <?= (int)$maxRows ?> rows.</span>
        </div>

        <div class="form-group col-span-2" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;">
            <button type="submit" class="btn btn-primary">Upload & Preview</button>
            <a class="btn btn-secondary btn-sm" href="import.php?template=members">Members Template</a>
            <a class="btn btn-secondary btn-sm" href="import.php?template=member_shares">Shares Template</a>
            <a class="btn btn-secondary btn-sm" href="import.php?template=income">Income Template</a>
            <a class="btn btn-secondary btn-sm" href="import.php?template=expenses">Expenses Template</a>
            <a class="btn btn-secondary btn-sm" href="import.php?template=repayments">Repayments Template</a>
        </div>
    </form>
</div>

<?php if ($preview): ?>
<div class="card">
    <div class="card-title">
        <span>Preview: <?= htmlspecialchars(import_type_label((string)$preview['type'])) ?> (<?= (int)$preview['total_rows'] ?> row(s))</span>
        <a href="import.php?cancel_preview=<?= urlencode($previewToken) ?>" class="btn btn-secondary btn-sm">Cancel Preview</a>
    </div>

    <?php if (!empty($preview['duplicate_warning'])): ?>
        <div class="alert alert-warning"><strong>Possible duplicate:</strong> <?= htmlspecialchars((string)$preview['duplicate_warning']) ?></div>
    <?php endif; ?>
    <?php if (!empty($preview['errors'])): ?>
        <div class="alert alert-error">
            <strong>Found <?= count($preview['errors']) ?> row(s) with errors.</strong> No data was saved. Fix the file and upload again.
        </div>
        <div class="table-wrapper" style="margin-bottom:16px;">
            <table class="app-table responsive-table">
                <thead><tr><th>Line</th><th>Errors</th></tr></thead>
                <tbody>
                    <?php foreach (array_slice($preview['errors'], 0, 50) as $err): ?>
                        <tr>
                            <td data-label="Line"><?= (int)$err['line'] ?></td>
                            <td data-label="Errors" style="color:var(--danger);"><?= htmlspecialchars(implode(' ', $err['errors'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="alert alert-warning">
            <strong>Ready to import <?= count($preview['rows']) ?> row(s).</strong> Please review before confirming. This will save data to the database.
            <?php if (($preview['type'] ?? '') === 'members'): ?>
                <br><strong>Note:</strong> Members import cannot be auto-undone in this version.
            <?php endif; ?>
        </div>

        <div class="table-wrapper" style="margin-bottom:16px;">
            <table class="app-table responsive-table">
                <thead>
                    <tr>
                        <?php $cols = array_keys($preview['rows'][0] ?? []); foreach ($cols as $c): if ($c === '_line') continue; ?>
                            <th><?= htmlspecialchars($c) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($preview['rows'], 0, 50) as $r): ?>
                        <tr>
                            <?php foreach ($r as $k => $v): if ($k === '_line') continue; ?>
                                <td data-label="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars((string)$v) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (count($preview['rows']) > 50): ?><p style="color:var(--text-muted);font-size:12px;">Showing first 50 rows.</p><?php endif; ?>

        <form method="POST" action="import.php">
            <?= csrf_field() ?>
            <input type="hidden" name="confirm_import" value="1">
            <input type="hidden" name="preview_token" value="<?= htmlspecialchars($previewToken) ?>">
            <button type="submit" class="btn btn-success" onclick="return confirm('Confirm import? This will save <?= count($preview['rows']) ?> row(s) to the database.');">Confirm Import</button>
        </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-title"><span>Import Batches</span></div>
    <div class="table-wrapper">
        <table class="app-table responsive-table">
            <thead><tr><th>ID</th><th>Type</th><th>File</th><th>Rows</th><th>Status</th><th>By</th><th>Date</th><th>Action</th></tr></thead>
            <tbody>
            <?php if ($batches && $batches->num_rows > 0): while ($b = $batches->fetch_assoc()): ?>
                <tr style="<?= (($b['status'] ?? '') === 'ROLLED_BACK') ? 'opacity:0.65;background:#fafafa;' : '' ?>">
                    <td data-label="ID">#<?= (int)$b['id'] ?></td>
                    <td data-label="Type"><?= htmlspecialchars(import_type_label((string)$b['import_type'])) ?></td>
                    <td data-label="File"><?= htmlspecialchars((string)$b['file_name']) ?></td>
                    <td data-label="Rows"><?= (int)$b['rows_ok'] ?> / <?= (int)$b['rows_total'] ?></td>
                    <td data-label="Status"><span class="badge <?= (($b['status'] ?? '') === 'ROLLED_BACK') ? 'badge-VOIDED' : 'badge-COMPLETED' ?>"><?= htmlspecialchars((string)$b['status']) ?></span></td>
                    <td data-label="By"><?= htmlspecialchars((string)($b['created_by_name'] ?? 'System')) ?></td>
                    <td data-label="Date"><?= htmlspecialchars((string)$b['imported_at']) ?></td>
                    <td data-label="Action">
                        <?php if (($b['status'] ?? '') !== 'ROLLED_BACK' && ($b['import_type'] ?? '') !== 'members'): ?>
                            <form method="POST" action="import.php" style="display:inline;" onsubmit="return confirm('Undo this import batch? Imported rows will be voided (not deleted).');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="undo_batch" value="1">
                                <input type="hidden" name="batch_id" value="<?= (int)$b['id'] ?>">
                                <input type="hidden" name="undo_reason" value="Undo import batch #<?= (int)$b['id'] ?>">
                                <button type="submit" class="btn btn-danger btn-sm">Undo</button>
                            </form>
                        <?php elseif (($b['import_type'] ?? '') === 'members'): ?>
                            <span style="color:var(--text-muted);font-size:12px;">No auto-undo</span>
                        <?php else: ?>
                            <span style="color:var(--text-muted);font-size:12px;">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endwhile; else: ?>
                <tr><td colspan="8" class="empty-td" style="text-align:center;padding:28px;color:var(--text-muted);">No import batches yet.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
