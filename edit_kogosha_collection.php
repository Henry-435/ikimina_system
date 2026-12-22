<?php
// ======================================================================
// Edit Kogosha Collection (Admin Only)
// Corrects collection details without deleting records. Instalment
// transactions remain linked; their member tag is kept in sync.
// ======================================================================

$pageTitle = 'Edit Kogosha Collection - Ikimina';
$activePage = 'kogosha';

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

require_admin();

function kogosha_collection_fetch(mysqli $conn, int $id, bool $lock = false): ?array {
    $sql = "
        SELECT kc.id, kc.member_id, kc.is_member, kc.receiver_name,
               kc.class_name, kc.period_label, kc.students_count,
               kc.expected_amount, kc.notes, kc.is_void, kc.void_reason,
               COALESCE(m.full_name, kc.receiver_name) AS receiver_label
        FROM kogosha_collections kc
        LEFT JOIN members m ON m.id = kc.member_id
        WHERE kc.id = ?
    ";
    if ($lock) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) return null;
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function kogosha_collection_paid(mysqli $conn, int $collectionId, bool $lock = false): float {
    $sql = "
        SELECT COALESCE(SUM(amount), 0) AS paid
        FROM transactions
        WHERE kogosha_collection_id = ?
          AND transaction_type = 'INCOME'
          AND is_void = 0
    ";
    if ($lock) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) return 0.0;
    $stmt->bind_param('i', $collectionId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return round((float)($row['paid'] ?? 0), 2);
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    header('Location: kogosha.php');
    exit;
}

$collection = kogosha_collection_fetch($conn, (int)$id);
if (!$collection) {
    header('Location: kogosha.php');
    exit;
}

$blockedMessage = '';
if ((int)$collection['is_void'] === 1) {
    $blockedMessage = 'This Kogosha collection is voided and cannot be edited. Its record is preserved for audit purposes.';
}

$message = '';
$messageType = '';
$paidAmount = kogosha_collection_paid($conn, (int)$id);

$form = [
    'is_member'       => ((int)($collection['is_member'] ?? 1) === 0) ? '0' : '1',
    'member_id'       => (int)($collection['member_id'] ?? 0),
    'receiver_name'   => (string)($collection['receiver_name'] ?? ''),
    'class_name'      => (string)($collection['class_name'] ?? ''),
    'period_label'    => (string)($collection['period_label'] ?? ''),
    'students_count'  => (string)($collection['students_count'] ?? ''),
    'expected_amount' => number_format((float)($collection['expected_amount'] ?? 0), 2, '.', ''),
    'notes'           => (string)($collection['notes'] ?? ''),
];

if ($blockedMessage === '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $isMember = ((int)($_POST['is_member'] ?? 1) === 0) ? 0 : 1;
    $memberId = filter_input(INPUT_POST, 'member_id', FILTER_VALIDATE_INT);
    $receiverName = trim((string)($_POST['receiver_name'] ?? ''));
    $className = trim((string)($_POST['class_name'] ?? ''));
    $periodLabel = trim((string)($_POST['period_label'] ?? ''));
    $studentsCount = filter_input(INPUT_POST, 'students_count', FILTER_VALIDATE_INT);
    $rawExpected = filter_input(INPUT_POST, 'expected_amount', FILTER_VALIDATE_FLOAT);
    $expectedAmount = ($rawExpected !== false) ? round((float)$rawExpected, 2) : false;
    $notes = trim((string)($_POST['notes'] ?? ''));

    $form['is_member'] = $isMember === 0 ? '0' : '1';
    $form['member_id'] = (int)($memberId ?: 0);
    $form['receiver_name'] = $receiverName;
    $form['class_name'] = $className;
    $form['period_label'] = $periodLabel;
    $form['students_count'] = $studentsCount !== false ? (string)$studentsCount : (string)($_POST['students_count'] ?? '');
    $form['expected_amount'] = $rawExpected !== false ? number_format($expectedAmount, 2, '.', '') : (string)($_POST['expected_amount'] ?? '');
    $form['notes'] = $notes;

    if (!verify_csrf_token($token)) {
        $message = 'Security verification failed. Please try again.';
        $messageType = 'error';
    } elseif ($className === '' || $periodLabel === '' || !$studentsCount || $studentsCount < 1 || $expectedAmount === false || $expectedAmount <= 0) {
        $message = 'Please enter valid Kogosha details. All required fields are needed.';
        $messageType = 'error';
    } elseif (strlen($className) > 150 || strlen($periodLabel) > 100 || strlen($receiverName) > 150 || strlen($notes) > 255) {
        $message = 'One of the fields is too long. Please shorten it and try again.';
        $messageType = 'error';
    } elseif ($isMember === 1 && !$memberId) {
        $message = 'Please select the member who receives this Kogosha collection.';
        $messageType = 'error';
    } elseif ($isMember === 0 && $receiverName === '') {
        $message = 'Please enter the receiver name (the receiver is not an Ikimina member).';
        $messageType = 'error';
    } else {
        $txStarted = false;
        try {
            $conn->begin_transaction();
            $txStarted = true;

            $locked = kogosha_collection_fetch($conn, (int)$id, true);
            if (!$locked || (int)$locked['is_void'] === 1) {
                throw new Exception('This Kogosha collection can no longer be edited.');
            }

            $paidLocked = kogosha_collection_paid($conn, (int)$id, true);
            if ($expectedAmount < $paidLocked) {
                throw new Exception('Expected amount cannot be less than the amount already paid (' . number_format($paidLocked, 2) . ' RWF).');
            }

            $storedMemberId = null;
            $storedReceiver = null;
            $receiverLabel = $receiverName;

            if ($isMember === 1) {
                $mStmt = $conn->prepare("SELECT id, full_name FROM members WHERE id = ?");
                if (!$mStmt) throw new Exception('Unable to verify member.');
                $mStmt->bind_param('i', $memberId);
                $mStmt->execute();
                $memberRow = $mStmt->get_result()->fetch_assoc();
                $mStmt->close();
                if (!$memberRow) {
                    throw new Exception('Selected member was not found.');
                }
                $storedMemberId = (int)$memberRow['id'];
                $receiverLabel = (string)$memberRow['full_name'];
            }

            // For a member receiver, receiver_name stays NULL.
            if ($isMember === 0) {
                $storedReceiver = $receiverName;
            }

            $up = $conn->prepare("
                UPDATE kogosha_collections
                SET member_id = ?, is_member = ?, receiver_name = ?, class_name = ?,
                    period_label = ?, students_count = ?, expected_amount = ?, notes = ?
                WHERE id = ? AND is_void = 0
            ");
            if (!$up) throw new Exception('Unable to prepare update.');
            $up->bind_param(
                'iisssidsi',
                $storedMemberId,
                $isMember,
                $storedReceiver,
                $className,
                $periodLabel,
                $studentsCount,
                $expectedAmount,
                $notes,
                $id
            );
            if (!$up->execute()) {
                $up->close();
                throw new Exception('Unable to update Kogosha collection.');
            }
            $up->close();

            // Keep active instalment transaction member tags in sync with receiver.
            $txMemberId = ($isMember === 1) ? $storedMemberId : null;
            $sync = $conn->prepare("UPDATE transactions SET member_id = ? WHERE kogosha_collection_id = ? AND transaction_type = 'INCOME' AND is_void = 0");
            if (!$sync) throw new Exception('Unable to sync instalment receiver.');
            $sync->bind_param('ii', $txMemberId, $id);
            if (!$sync->execute()) {
                $sync->close();
                throw new Exception('Unable to sync instalment receiver.');
            }
            $sync->close();

            // If class/period changed, keep active instalment descriptions consistent.
            $oldClass = (string)($locked['class_name'] ?? '');
            $oldPeriod = (string)($locked['period_label'] ?? '');
            if ($oldClass !== $className || $oldPeriod !== $periodLabel) {
                $oldPrefix = 'Kogosha instalment: ' . $oldClass . ' / ' . $oldPeriod;
                $newPrefix = 'Kogosha instalment: ' . $className . ' / ' . $periodLabel;
                $txRows = $conn->prepare("SELECT id, description FROM transactions WHERE kogosha_collection_id = ? AND transaction_type = 'INCOME' AND is_void = 0");
                if ($txRows) {
                    $txRows->bind_param('i', $id);
                    $txRows->execute();
                    $res = $txRows->get_result();
                    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
                    $txRows->close();
                    $upDesc = $conn->prepare("UPDATE transactions SET description = ? WHERE id = ?");
                    if ($upDesc) {
                        foreach ($rows as $tr) {
                            $desc = (string)($tr['description'] ?? '');
                            if ($desc === $oldPrefix) {
                                $newDesc = $newPrefix;
                            } elseif (strpos($desc, $oldPrefix . ' - ') === 0) {
                                $newDesc = $newPrefix . substr($desc, strlen($oldPrefix));
                            } else {
                                continue; // Unknown format; leave as-is.
                            }
                            $txId = (int)$tr['id'];
                            $upDesc->bind_param('si', $newDesc, $txId);
                            $upDesc->execute();
                        }
                        $upDesc->close();
                    }
                }
            }

            $conn->commit();
            $txStarted = false;

            log_activity(
                $conn,
                'EDIT',
                'kogosha_collection',
                (int)$id,
                'Kogosha collection updated: ' . $receiverLabel . ' / ' . $className . ' / ' . $periodLabel . ' expected ' . number_format($expectedAmount, 2)
            );

            header('Location: kogosha.php?collection_updated=1');
            exit;
        } catch (Throwable $e) {
            if ($txStarted) {
                $conn->rollback();
            }
            log_app_error('Kogosha collection edit failed: ' . $e->getMessage());
            $msg = $e->getMessage();
            if (strpos($msg, 'Expected amount cannot be less') === 0 || strpos($msg, 'Selected member') === 0) {
                $message = $msg;
            } else {
                $message = 'Unable to update this Kogosha collection. Please check the details and try again.';
            }
            $messageType = 'error';
        }
    }
}

$members = $conn->query("SELECT id, full_name FROM members ORDER BY full_name ASC");

require_once __DIR__ . '/includes/header.php';

if ($blockedMessage !== ''): ?>
    <div class="alert alert-warning"><?= htmlspecialchars($blockedMessage) ?></div>
    <div class="card" style="max-width: 720px; margin: 0 auto;">
        <div class="card-title"><span>Kogosha Collection #<?= (int)$id ?></span></div>
        <p><a href="kogosha.php" class="btn btn-secondary">Back to Kogosha</a></p>
    </div>
    <?php require_once __DIR__ . '/includes/footer.php'; ?>
    <?php exit; ?>
<?php endif; ?>

<?php if ($message !== ''): ?>
    <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
<?php endif; ?>

<div class="card" style="max-width: 720px; margin: 0 auto;">
    <div class="card-title">
        <span>Edit Kogosha Collection #<?= (int)$id ?></span>
        <a href="kogosha.php" class="btn btn-secondary btn-sm">Cancel</a>
    </div>

    <div class="alert alert-info">
        <span>
            Current receiver: <strong><?= htmlspecialchars($collection['receiver_label'] ?? '') ?></strong><br>
            Amount already paid (active): <strong><?= number_format($paidAmount, 2) ?> RWF</strong>.
            Expected amount cannot be lower than the amount already paid.
        </span>
    </div>

    <form method="POST" action="edit_kogosha_collection.php?id=<?= (int)$id ?>" class="form-grid"
          onsubmit="return confirm('Save changes to this Kogosha collection?');">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="is_member">Receiver <span class="required">*</span></label>
            <select id="is_member" name="is_member" required onchange="kogoshaToggleReceiverEdit()">
                <option value="1" <?= $form['is_member'] === '1' ? 'selected' : '' ?>>Ikimina member</option>
                <option value="0" <?= $form['is_member'] === '0' ? 'selected' : '' ?>>Not a member</option>
            </select>
        </div>

        <div class="form-group" id="kogosha_member_field">
            <label for="member_id">Member <span class="required">*</span></label>
            <select id="member_id" name="member_id" <?= $form['is_member'] === '1' ? 'required' : '' ?>>
                <option value="">Select member</option>
                <?php if ($members): while ($m = $members->fetch_assoc()): ?>
                    <option value="<?= (int)$m['id'] ?>" <?= ((int)$form['member_id'] === (int)$m['id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($m['full_name']) ?> (#<?= (int)$m['id'] ?>)
                    </option>
                <?php endwhile; endif; ?>
            </select>
        </div>

        <div class="form-group" id="kogosha_name_field" style="<?= $form['is_member'] === '0' ? '' : 'display:none;' ?>">
            <label for="receiver_name">Receiver Name <span class="required">*</span></label>
            <input type="text" id="receiver_name" name="receiver_name" maxlength="150"
                   value="<?= htmlspecialchars($form['receiver_name'], ENT_QUOTES) ?>"
                   placeholder="Enter the receiver's full name" <?= $form['is_member'] === '0' ? 'required' : '' ?>>
        </div>

        <div class="form-group">
            <label for="class_name">Class / Group Name <span class="required">*</span></label>
            <input type="text" id="class_name" name="class_name" required maxlength="150"
                   value="<?= htmlspecialchars($form['class_name'], ENT_QUOTES) ?>">
        </div>

        <div class="form-group">
            <label for="period_label">Period / Term <span class="required">*</span></label>
            <input type="text" id="period_label" name="period_label" required maxlength="100"
                   value="<?= htmlspecialchars($form['period_label'], ENT_QUOTES) ?>">
        </div>

        <div class="form-group">
            <label for="students_count">Number of Students <span class="required">*</span></label>
            <input type="number" id="students_count" name="students_count" min="1" step="1" required
                   value="<?= htmlspecialchars($form['students_count'], ENT_QUOTES) ?>">
        </div>

        <div class="form-group">
            <label for="expected_amount">Expected Amount (RWF) <span class="required">*</span></label>
            <input type="number" id="expected_amount" name="expected_amount" min="0.01" step="0.01" required
                   value="<?= htmlspecialchars($form['expected_amount'], ENT_QUOTES) ?>">
            <span class="input-hint">Must be at least <?= number_format($paidAmount, 2) ?> RWF (already paid).</span>
        </div>

        <div class="form-group">
            <label for="notes">Notes (optional)</label>
            <input type="text" id="notes" name="notes" maxlength="255"
                   value="<?= htmlspecialchars($form['notes'], ENT_QUOTES) ?>">
        </div>

        <div class="form-group col-span-2" style="display: flex; gap: 12px; margin-top: 10px;">
            <button type="submit" class="btn btn-primary">Save Changes</button>
            <a href="kogosha.php" class="btn btn-secondary">Cancel</a>
        </div>
    </form>
</div>

<script>
function kogoshaToggleReceiverEdit() {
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
kogoshaToggleReceiverEdit();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
