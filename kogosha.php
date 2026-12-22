<?php
// ======================================================================
// F4 - Kogosha Tracking (per member/class/period, instalment payments)
// No hard deletes. Instalments are recorded as INCOME transactions linked
// to kogosha_collection_id (cash received increases account balance).
// ======================================================================

$pageTitle = 'Kogosha - Ikimina';
$activePage = 'kogosha';

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

require_login();
$currentUser = current_user();

$message = '';
$messageType = '';

if (isset($_GET['saved'])) {
    $message = 'Kogosha collection saved successfully.';
    $messageType = 'success';
} elseif (isset($_GET['collection_updated'])) {
    $message = 'Kogosha collection updated successfully.';
    $messageType = 'success';
} elseif (isset($_GET['instalment_saved'])) {
    $message = 'Kogosha instalment recorded successfully.';
    $messageType = 'success';
} elseif (isset($_GET['instalment_updated'])) {
    $message = 'Kogosha instalment updated successfully.';
    $messageType = 'success';
} elseif (isset($_GET['voided'])) {
    $message = 'Record voided successfully.';
    $messageType = 'warning';
}

function kogosha_get_or_create_source(mysqli $conn): int {
    $stmt = $conn->prepare("SELECT id FROM income_sources WHERE LOWER(TRIM(source_name)) = LOWER('Kogosha') LIMIT 1");
    if ($stmt) {
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row && (int)$row['id'] > 0) {
            return (int)$row['id'];
        }
    }
    $ins = $conn->prepare("INSERT INTO income_sources (source_name) VALUES ('Kogosha')");
    if (!$ins) {
        throw new Exception('Unable to prepare Kogosha income source.');
    }
    if (!$ins->execute()) {
        $err = $conn->error;
        $ins->close();
        // If duplicate due to race, re-select
        $stmt2 = $conn->prepare("SELECT id FROM income_sources WHERE LOWER(TRIM(source_name)) = LOWER('Kogosha') LIMIT 1");
        if ($stmt2) {
            $stmt2->execute();
            $row2 = $stmt2->get_result()->fetch_assoc();
            $stmt2->close();
            if ($row2 && (int)$row2['id'] > 0) return (int)$row2['id'];
        }
        throw new Exception('Unable to create Kogosha income source. ' . $err);
    }
    $id = (int)$ins->insert_id;
    $ins->close();
    return $id;
}

// POST: create collection
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_collection'])) {
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf_token($token)) {
        $message = 'Security verification failed. Please try again.';
        $messageType = 'error';
    } else {
        $isMember = (int)($_POST['is_member'] ?? 1) === 0 ? 0 : 1;
        $memberId = filter_input(INPUT_POST, 'member_id', FILTER_VALIDATE_INT);
        $receiverName = trim((string)($_POST['receiver_name'] ?? ''));
        $className = trim((string)($_POST['class_name'] ?? ''));
        $periodLabel = trim((string)($_POST['period_label'] ?? ''));
        $studentsCount = filter_input(INPUT_POST, 'students_count', FILTER_VALIDATE_INT);
        $rawExpected = filter_input(INPUT_POST, 'expected_amount', FILTER_VALIDATE_FLOAT);
        $expectedAmount = ($rawExpected !== false) ? round((float)$rawExpected, 2) : false;
        $notes = trim((string)($_POST['notes'] ?? ''));

        if ($className === '' || $periodLabel === '' || !$studentsCount || $studentsCount < 1 || $expectedAmount === false || $expectedAmount <= 0) {
            $message = 'Please enter valid Kogosha details. All required fields are needed.';
            $messageType = 'error';
        } elseif ($isMember === 1 && !$memberId) {
            $message = 'Please select the member who receives this Kogosha collection.';
            $messageType = 'error';
        } elseif ($isMember === 0 && $receiverName === '') {
            $message = 'Please enter the receiver name (the receiver is not an Ikimina member).';
            $messageType = 'error';
        } else {
            $memberRow = null;
            $storedMemberId = null;
            $receiverLabel = $receiverName;

            if ($isMember === 1) {
                // Verify member exists
                $mStmt = $conn->prepare("SELECT id, full_name FROM members WHERE id = ?");
                if ($mStmt) {
                    $mStmt->bind_param('i', $memberId);
                    $mStmt->execute();
                    $memberRow = $mStmt->get_result()->fetch_assoc();
                    $mStmt->close();
                }
                if (!$memberRow) {
                    $message = 'Selected member was not found.';
                    $messageType = 'error';
                } else {
                    $storedMemberId = (int)$memberRow['id'];
                    $receiverLabel = (string)$memberRow['full_name'];
                }
            }

            if ($message === '') {
                $createdBy = (int)$currentUser['id'];
                $ins = $conn->prepare("INSERT INTO kogosha_collections (member_id, is_member, receiver_name, class_name, period_label, students_count, expected_amount, notes, created_by, is_void) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)");
                if (!$ins) {
                    $message = 'Unable to save Kogosha collection. Please try again.';
                    $messageType = 'error';
                } else {
                    $emptyName = null;
                    $storedIsMember = $isMember;
                    $storedReceiver = $isMember === 0 ? $receiverName : $emptyName;
                    $ins->bind_param('iisssidsi', $storedMemberId, $storedIsMember, $storedReceiver, $className, $periodLabel, $studentsCount, $expectedAmount, $notes, $createdBy);
                    if ($ins->execute()) {
                        $newId = (int)$ins->insert_id;
                        $ins->close();
                        log_activity($conn, 'CREATE', 'kogosha_collection', $newId, 'Kogosha collection: ' . $receiverLabel . ' / ' . $className . ' / ' . $periodLabel . ' expected ' . number_format($expectedAmount, 2));
                        header('Location: kogosha.php?saved=1');
                        exit;
                    }
                    $ins->close();
                    $message = 'Unable to save Kogosha collection.';
                    $messageType = 'error';
                }
            }
        }
    }
}

// POST: record instalment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_instalment'])) {
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf_token($token)) {
        $message = 'Security verification failed. Please try again.';
        $messageType = 'error';
    } else {
        $collectionId = filter_input(INPUT_POST, 'collection_id', FILTER_VALIDATE_INT);
        $accountId = filter_input(INPUT_POST, 'account_id', FILTER_VALIDATE_INT);
        $rawAmount = filter_input(INPUT_POST, 'amount', FILTER_VALIDATE_FLOAT);
        $amount = ($rawAmount !== false) ? round((float)$rawAmount, 2) : false;
        $paymentDate = $_POST['payment_date'] ?? '';
        $notes = trim((string)($_POST['notes'] ?? ''));
        $dateObj = DateTime::createFromFormat('Y-m-d', $paymentDate);
        $validDate = $dateObj && $dateObj->format('Y-m-d') === $paymentDate;

        if (!$collectionId || !$accountId || $amount === false || $amount <= 0 || !$validDate) {
            $message = 'Please enter valid instalment details.';
            $messageType = 'error';
        } else {
            try {
                $conn->begin_transaction();

                $cStmt = $conn->prepare("SELECT kc.id, kc.member_id, kc.is_member, kc.receiver_name, kc.class_name, kc.period_label, kc.expected_amount, kc.is_void, m.full_name,
                                                 COALESCE(m.full_name, kc.receiver_name) AS receiver_label
                                         FROM kogosha_collections kc LEFT JOIN members m ON m.id = kc.member_id WHERE kc.id = ? FOR UPDATE");
                if (!$cStmt) throw new Exception('Unable to read collection.');
                $cStmt->bind_param('i', $collectionId);
                $cStmt->execute();
                $collection = $cStmt->get_result()->fetch_assoc();
                $cStmt->close();
                if (!$collection || (int)$collection['is_void'] === 1) {
                    throw new Exception('Kogosha collection not found or voided.');
                }

                $aStmt = $conn->prepare("SELECT id, account_name FROM financial_accounts WHERE id = ?");
                if (!$aStmt) throw new Exception('Unable to verify account.');
                $aStmt->bind_param('i', $accountId);
                $aStmt->execute();
                $account = $aStmt->get_result()->fetch_assoc();
                $aStmt->close();
                if (!$account) {
                    throw new Exception('Invalid account.');
                }

                $paidStmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) AS paid FROM transactions WHERE kogosha_collection_id = ? AND transaction_type = 'INCOME' AND is_void = 0");
                if (!$paidStmt) throw new Exception('Unable to read instalments.');
                $paidStmt->bind_param('i', $collectionId);
                $paidStmt->execute();
                $paid = round((float)($paidStmt->get_result()->fetch_assoc()['paid'] ?? 0), 2);
                $paidStmt->close();

                $expected = round((float)$collection['expected_amount'], 2);
                $remaining = round($expected - $paid, 2);
                if ($remaining <= 0) {
                    throw new Exception('This Kogosha collection is already fully paid.');
                }
                if ($amount > $remaining) {
                    throw new Exception('Instalment of ' . number_format($amount, 2) . ' RWF exceeds remaining balance of ' . number_format($remaining, 2) . ' RWF.');
                }

                $sourceId = kogosha_get_or_create_source($conn);
                // Only tag the income transaction with a member when the receiver is an Ikimina member.
                $memberId = ((int)$collection['is_member'] === 1 && !empty($collection['member_id']))
                    ? (int)$collection['member_id']
                    : null;
                $createdBy = (int)$currentUser['id'];
                $desc = 'Kogosha instalment: ' . $collection['class_name'] . ' / ' . $collection['period_label'];
                if ($notes !== '') {
                    $desc .= ' - ' . $notes;
                }

                $ins = $conn->prepare("INSERT INTO transactions (transaction_type, source_id, account_id, member_id, amount, transaction_date, description, created_by, is_void, kogosha_collection_id) VALUES ('INCOME', ?, ?, ?, ?, ?, ?, ?, 0, ?)");
                if (!$ins) throw new Exception('Unable to prepare instalment.');
                $ins->bind_param('iiidssii', $sourceId, $accountId, $memberId, $amount, $paymentDate, $desc, $createdBy, $collectionId);
                if (!$ins->execute()) {
                    $err = $conn->error;
                    $ins->close();
                    throw new Exception('Unable to save instalment. ' . $err);
                }
                $txId = (int)$ins->insert_id;
                $ins->close();

                $conn->commit();
                log_activity($conn, 'CREATE', 'transaction', $txId, 'Kogosha instalment: ' . ($collection['receiver_label'] ?? '') . ' / ' . $collection['period_label'] . ' amount ' . number_format($amount, 2));
                header('Location: kogosha.php?instalment_saved=1');
                exit;
            } catch (Throwable $e) {
                $conn->rollback();
                log_app_error('Kogosha instalment save failed: ' . $e->getMessage());
                $message = 'Unable to record Kogosha instalment. ' . htmlspecialchars($e->getMessage());
                $messageType = 'error';
            }
        }
    }
}

// Filters
$search = trim((string)($_GET['search'] ?? ''));
$where = "1=1";
$params = [];
$types = '';
if ($search !== '') {
    $where .= " AND (COALESCE(m.full_name, kc.receiver_name) LIKE ? OR kc.class_name LIKE ? OR kc.period_label LIKE ?)";
    $like = '%' . $search . '%';
    $params[] = $like; $params[] = $like; $params[] = $like;
    $types .= 'sss';
}

// Collections list with paid/remaining
$sql = "
    SELECT kc.*, m.full_name, COALESCE(m.full_name, kc.receiver_name) AS receiver_label,
           COALESCE(p.paid, 0) AS amount_paid,
           GREATEST(kc.expected_amount - COALESCE(p.paid, 0), 0) AS remaining_balance,
           CASE
             WHEN kc.is_void = 1 THEN 'VOIDED'
             WHEN COALESCE(p.paid, 0) >= kc.expected_amount THEN 'PAID'
             WHEN COALESCE(p.paid, 0) > 0 THEN 'PARTIAL'
             ELSE 'PENDING'
           END AS pay_status
    FROM kogosha_collections kc
    LEFT JOIN members m ON m.id = kc.member_id
    LEFT JOIN (
        SELECT kogosha_collection_id, SUM(amount) AS paid
        FROM transactions
        WHERE transaction_type='INCOME' AND is_void = 0 AND kogosha_collection_id IS NOT NULL
        GROUP BY kogosha_collection_id
    ) p ON p.kogosha_collection_id = kc.id
    WHERE $where
    ORDER BY kc.created_at DESC, kc.id DESC
    LIMIT 200
";
$collections = false;
$stmt = $conn->prepare($sql);
if ($stmt) {
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $collections = $stmt->get_result();
    $stmt->close();
}

// Form data
$members = $conn->query("SELECT id, full_name FROM members ORDER BY full_name ASC");
$accounts = $conn->query("SELECT id, account_name FROM financial_accounts ORDER BY account_name ASC");

// Open collections for instalment dropdown
$openCollections = $conn->query("
    SELECT kc.id, kc.class_name, kc.period_label, kc.expected_amount, m.full_name,
           COALESCE(m.full_name, kc.receiver_name) AS receiver_label,
           COALESCE(p.paid,0) AS paid,
           GREATEST(kc.expected_amount - COALESCE(p.paid,0),0) AS remaining
    FROM kogosha_collections kc
    LEFT JOIN members m ON m.id = kc.member_id
    LEFT JOIN (
        SELECT kogosha_collection_id, SUM(amount) AS paid
        FROM transactions
        WHERE transaction_type='INCOME' AND is_void = 0 AND kogosha_collection_id IS NOT NULL
        GROUP BY kogosha_collection_id
    ) p ON p.kogosha_collection_id = kc.id
    WHERE kc.is_void = 0 AND kc.expected_amount > COALESCE(p.paid,0)
    ORDER BY COALESCE(m.full_name, kc.receiver_name) ASC, kc.id DESC
");

// Recent instalments
$instalments = $conn->query("
    SELECT t.id, t.amount, t.transaction_date, t.description, t.is_void, t.void_reason,
           m.full_name, COALESCE(m.full_name, kc.receiver_name) AS receiver_label,
           kc.class_name, kc.period_label, a.account_name, u.full_name AS recorder_name
    FROM transactions t
    INNER JOIN kogosha_collections kc ON kc.id = t.kogosha_collection_id
    LEFT JOIN members m ON m.id = kc.member_id
    LEFT JOIN financial_accounts a ON a.id = t.account_id
    LEFT JOIN users u ON u.id = t.created_by
    WHERE t.transaction_type='INCOME' AND t.kogosha_collection_id IS NOT NULL
    ORDER BY t.transaction_date DESC, t.id DESC
    LIMIT 100
");

$totalExpected = 0.0;
$totalPaid = 0.0;
$totalRemaining = 0.0;
$rowsForSummary = [];
if ($collections) {
    while ($r = $collections->fetch_assoc()) {
        $rowsForSummary[] = $r;
        if ((int)$r['is_void'] === 0) {
            $totalExpected += (float)$r['expected_amount'];
            $totalPaid += (float)$r['amount_paid'];
            $totalRemaining += (float)$r['remaining_balance'];
        }
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<?php if ($message !== ''): ?>
    <div class="alert alert-<?= htmlspecialchars($messageType) ?>">
        <?= htmlspecialchars($message) ?>
    </div>
<?php endif; ?>

<div class="stat-grid" style="margin-bottom: 20px;">
    <div class="stat-banner" style="margin-bottom:0; background:#f3effa; border:1px solid #d8cfee;">
        <span class="stat-label">Expected Kogosha (Active)</span>
        <span class="stat-amount" style="color:#6541a5;"><?= number_format($totalExpected) ?> RWF</span>
    </div>
    <div class="stat-banner stat-banner-green" style="margin-bottom:0;">
        <span class="stat-label" style="color:#fff;">Paid Instalments (Active)</span>
        <span class="stat-amount" style="color:var(--yellow);"><?= number_format($totalPaid) ?> RWF</span>
    </div>
    <div class="stat-banner" style="margin-bottom:0; background:#fff8e8; border:1px solid #f0e2b8;">
        <span class="stat-label">Remaining (Active)</span>
        <span class="stat-amount" style="color:#b45309;"><?= number_format($totalRemaining) ?> RWF</span>
    </div>
</div>

<div class="card">
    <div class="card-title">
        <span>+ Create Kogosha Collection</span>
    </div>
    <p style="color: var(--text-muted); font-size: 13px; margin-bottom: 14px;">
        Create a Kogosha collection for an Ikimina member or a non-member receiver. Instalments can be paid in parts.
    </p>
    <form method="POST" action="kogosha.php" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="save_collection" value="1">

        <div class="form-group">
            <label for="is_member">Receiver <span class="required">*</span></label>
            <select id="is_member" name="is_member" required onchange="kogoshaToggleReceiver()">
                <option value="1">Ikimina member</option>
                <option value="0">Not a member</option>
            </select>
            <span class="input-hint">Choose “Not a member” if the receiver is outside Ikimina.</span>
        </div>

        <div class="form-group" id="kogosha_member_field">
            <label for="member_id">Member <span class="required">*</span></label>
            <select id="member_id" name="member_id" required>
                <option value="">Select member</option>
                <?php if ($members): while ($m = $members->fetch_assoc()): ?>
                    <option value="<?= (int)$m['id'] ?>"><?= htmlspecialchars($m['full_name']) ?> (#<?= (int)$m['id'] ?>)</option>
                <?php endwhile; endif; ?>
            </select>
        </div>

        <div class="form-group" id="kogosha_name_field" style="display:none;">
            <label for="receiver_name">Receiver Name <span class="required">*</span></label>
            <input type="text" id="receiver_name" name="receiver_name" maxlength="150" placeholder="Enter the receiver's full name">
        </div>

        <div class="form-group">
            <label for="class_name">Class / Group Name <span class="required">*</span></label>
            <input type="text" id="class_name" name="class_name" required maxlength="150" placeholder="e.g. P6 A">
        </div>

        <div class="form-group">
            <label for="period_label">Period / Term <span class="required">*</span></label>
            <input type="text" id="period_label" name="period_label" required maxlength="100" placeholder="e.g. 2026 Term 1">
        </div>

        <div class="form-group">
            <label for="students_count">Number of Students <span class="required">*</span></label>
            <input type="number" id="students_count" name="students_count" min="1" step="1" required placeholder="e.g. 25">
        </div>

        <div class="form-group">
            <label for="expected_amount">Expected Amount (RWF) <span class="required">*</span></label>
            <input type="number" id="expected_amount" name="expected_amount" min="0.01" step="0.01" required placeholder="e.g. 50000">
        </div>

        <div class="form-group">
            <label for="collection_notes">Notes (optional)</label>
            <input type="text" id="collection_notes" name="notes" maxlength="255" placeholder="Any note">
        </div>

        <div class="form-group col-span-2">
            <button type="submit" class="btn btn-primary">Save Kogosha Collection</button>
        </div>
    </form>
    <script>
    function kogoshaToggleReceiver() {
        var isMember = document.getElementById('is_member');
        var memberField = document.getElementById('kogosha_member_field');
        var nameField = document.getElementById('kogosha_name_field');
        var memberSelect = document.getElementById('member_id');
        var nameInput = document.getElementById('receiver_name');
        if (!isMember || !memberField || !nameField) return;
        var nonMember = isMember.value === '0';
        memberField.style.display = nonMember ? 'none' : '';
        nameField.style.display = nonMember ? '' : 'none';
        if (memberSelect) memberSelect.required = !nonMember;
        if (nameInput) nameInput.required = nonMember;
    }
    kogoshaToggleReceiver();
    </script>
</div>

<div class="card">
    <div class="card-title">
        <span>+ Record Kogosha Instalment</span>
    </div>
    <p style="color: var(--text-muted); font-size: 13px; margin-bottom: 14px;">
        Record money received now. This saves an income transaction and updates the collection balance.
    </p>
    <form method="POST" action="kogosha.php" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="save_instalment" value="1">

        <div class="form-group col-span-2">
            <label for="collection_id">Kogosha Collection <span class="required">*</span></label>
            <select id="collection_id" name="collection_id" required>
                <option value="">Select collection</option>
                <?php if ($openCollections && $openCollections->num_rows > 0): while ($c = $openCollections->fetch_assoc()): ?>
                    <option value="<?= (int)$c['id'] ?>">
                        #<?= (int)$c['id'] ?> — <?= htmlspecialchars($c['receiver_label'] ?? '') ?> / <?= htmlspecialchars($c['class_name']) ?> / <?= htmlspecialchars($c['period_label']) ?> (Remaining <?= number_format((float)$c['remaining']) ?> RWF)
                    </option>
                <?php endwhile; else: ?>
                    <option value="" disabled>No open Kogosha collections</option>
                <?php endif; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="account_id">Receiving Account <span class="required">*</span></label>
            <select id="account_id" name="account_id" required>
                <option value="">Select account</option>
                <?php if ($accounts): while ($a = $accounts->fetch_assoc()): ?>
                    <option value="<?= (int)$a['id'] ?>"><?= htmlspecialchars($a['account_name']) ?></option>
                <?php endwhile; endif; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="amount">Instalment Amount (RWF) <span class="required">*</span></label>
            <input type="number" id="amount" name="amount" min="0.01" step="0.01" required placeholder="e.g. 10000">
        </div>

        <div class="form-group">
            <label for="payment_date">Payment Date <span class="required">*</span></label>
            <input type="date" id="payment_date" name="payment_date" required value="<?= date('Y-m-d') ?>">
        </div>

        <div class="form-group">
            <label for="instalment_notes">Notes (optional)</label>
            <input type="text" id="instalment_notes" name="notes" maxlength="255" placeholder="Any note">
        </div>

        <div class="form-group col-span-2">
            <button type="submit" class="btn btn-success">Save Instalment</button>
        </div>
    </form>
</div>

<div class="card">
    <div class="card-title">
        <span>Kogosha Collections</span>
    </div>
    <form method="GET" action="kogosha.php" class="search-bar">
        <input type="text" name="search" class="search-input" placeholder="Search receiver, class, or period..." value="<?= htmlspecialchars($search) ?>">
        <button type="submit" class="btn btn-primary btn-sm">Search</button>
        <?php if ($search !== ''): ?><a href="kogosha.php" class="btn btn-secondary btn-sm">Clear</a><?php endif; ?>
    </form>

    <div class="table-wrapper">
        <table class="app-table responsive-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Receiver</th>
                    <th>Class</th>
                    <th>Period</th>
                    <th>Students</th>
                    <th>Expected</th>
                    <th>Paid</th>
                    <th>Remaining</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($rowsForSummary)): ?>
                    <?php foreach ($rowsForSummary as $r): $isVoided = ((int)$r['is_void'] === 1); $status = $r['pay_status']; ?>
                        <tr style="<?= $isVoided ? 'opacity:0.65;background:#fafafa;' : '' ?>">
                            <td data-label="ID">#<?= (int)$r['id'] ?></td>
                            <td data-label="Receiver"><strong><?= htmlspecialchars($r['receiver_label'] ?? '') ?></strong>
                                <?php if ((int)($r['is_member'] ?? 1) === 0): ?><small style="display:block;color:var(--text-muted);">Not a member</small><?php endif; ?>
                            </td>
                            <td data-label="Class"><?= htmlspecialchars($r['class_name']) ?></td>
                            <td data-label="Period"><?= htmlspecialchars($r['period_label']) ?></td>
                            <td data-label="Students"><?= (int)$r['students_count'] ?></td>
                            <td data-label="Expected"><?= number_format((float)$r['expected_amount']) ?> RWF</td>
                            <td data-label="Paid" style="color:var(--success);font-weight:600;"><?= number_format((float)$r['amount_paid']) ?> RWF</td>
                            <td data-label="Remaining" style="color:<?= ((float)$r['remaining_balance'] > 0) ? '#b45309' : 'var(--success)' ?>;font-weight:600;"><?= number_format((float)$r['remaining_balance']) ?> RWF</td>
                            <td data-label="Status">
                                <?php
                                $badge = 'badge-pending';
                                if ($status === 'PAID') $badge = 'badge-COMPLETED';
                                elseif ($status === 'PARTIAL') $badge = 'badge-ACTIVE';
                                elseif ($status === 'VOIDED') $badge = 'badge-VOIDED';
                                ?>
                                <span class="badge <?= $badge ?>"><?= htmlspecialchars($status) ?></span>
                                <?php if ($isVoided && !empty($r['void_reason'])): ?>
                                    <small style="display:block;color:var(--danger);">Reason: <?= htmlspecialchars($r['void_reason']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td data-label="Actions">
                                <?php if (!$isVoided && is_admin()): ?>
                                    <span style="display:inline-flex;gap:6px;flex-wrap:wrap;">
                                        <a href="edit_kogosha_collection.php?id=<?= (int)$r['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
                                        <a href="void_record.php?type=kogosha_collection&id=<?= (int)$r['id'] ?>&return=kogosha.php" class="btn btn-danger btn-sm">Void</a>
                                    </span>
                                <?php elseif (!$isVoided): ?>
                                    <span style="color:var(--text-muted);font-size:12px;">—</span>
                                <?php else: ?>
                                    <span class="badge badge-VOIDED">Voided</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="10" class="empty-td" style="text-align:center;padding:28px;color:var(--text-muted);">No Kogosha collections found.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-title">
        <span>Recent Kogosha Instalments</span>
    </div>
    <div class="table-wrapper">
        <table class="app-table responsive-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Date</th>
                    <th>Receiver</th>
                    <th>Class / Period</th>
                    <th>Amount</th>
                    <th>Account</th>
                    <th>Recorded By</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($instalments && $instalments->num_rows > 0): ?>
                    <?php while ($it = $instalments->fetch_assoc()): $isVoided = ((int)$it['is_void'] === 1); ?>
                        <tr style="<?= $isVoided ? 'opacity:0.65;background:#fafafa;' : '' ?>">
                            <td data-label="ID">#<?= (int)$it['id'] ?></td>
                            <td data-label="Date"><?= htmlspecialchars($it['transaction_date']) ?></td>
                            <td data-label="Receiver"><strong><?= htmlspecialchars($it['receiver_label'] ?? '') ?></strong></td>
                            <td data-label="Class / Period"><?= htmlspecialchars($it['class_name']) ?> / <?= htmlspecialchars($it['period_label']) ?></td>
                            <td data-label="Amount" style="color:<?= $isVoided ? 'var(--text-muted)' : 'var(--success)' ?>;font-weight:600;"><?= $isVoided ? '' : '+' ?> <?= number_format((float)$it['amount']) ?> RWF</td>
                            <td data-label="Account"><?= htmlspecialchars($it['account_name'] ?? '—') ?></td>
                            <td data-label="Recorded By"><?= htmlspecialchars($it['recorder_name'] ?? 'System') ?></td>
                            <td data-label="Status">
                                <?php if ($isVoided): ?>
                                    <span class="badge badge-VOIDED">VOIDED</span>
                                    <small style="display:block;color:var(--danger);">Reason: <?= htmlspecialchars($it['void_reason'] ?? '') ?></small>
                                <?php else: ?>
                                    <span class="badge badge-ACTIVE">ACTIVE</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Actions">
                                <?php if (!$isVoided && is_admin()): ?>
                                    <span style="display:inline-flex;gap:6px;flex-wrap:wrap;">
                                        <a href="edit_kogosha_instalment.php?id=<?= (int)$it['id'] ?>" class="btn btn-secondary btn-sm">Edit</a>
                                        <a href="void_record.php?type=transaction&id=<?= (int)$it['id'] ?>&return=kogosha.php" class="btn btn-danger btn-sm">Void</a>
                                    </span>
                                <?php else: ?>
                                    <span style="color:var(--text-muted);font-size:12px;">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr><td colspan="9" class="empty-td" style="text-align:center;padding:28px;color:var(--text-muted);">No Kogosha instalments recorded yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
