<?php
// ======================================================================
// Edit Kogosha Instalment (Admin Only)
// Corrects a recorded cash instalment without deleting or re-creating the
// income transaction. The original transaction ID is preserved for audit.
// ======================================================================

$pageTitle = 'Edit Kogosha Instalment - Ikimina';
$activePage = 'kogosha';

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';

require_admin();

function kogosha_instalment_fetch(mysqli $conn, int $id, bool $lock = false): ?array {
    $sql = "
        SELECT t.id, t.amount, t.transaction_date, t.description, t.account_id,
               t.member_id, t.is_void, t.kogosha_collection_id,
               kc.class_name, kc.period_label, kc.expected_amount,
               kc.is_void AS collection_is_void, kc.is_member,
               kc.member_id AS collection_member_id, kc.receiver_name,
               COALESCE(m.full_name, kc.receiver_name) AS receiver_label,
               a.account_name
        FROM transactions t
        INNER JOIN kogosha_collections kc ON kc.id = t.kogosha_collection_id
        LEFT JOIN members m ON m.id = kc.member_id
        LEFT JOIN financial_accounts a ON a.id = t.account_id
        WHERE t.id = ?
          AND t.transaction_type = 'INCOME'
          AND t.kogosha_collection_id IS NOT NULL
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

function kogosha_instalment_other_paid(mysqli $conn, int $collectionId, int $txId, bool $lock = false): float {
    $sql = "
        SELECT COALESCE(SUM(amount), 0) AS paid
        FROM transactions
        WHERE kogosha_collection_id = ?
          AND id <> ?
          AND transaction_type = 'INCOME'
          AND is_void = 0
    ";
    if ($lock) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $conn->prepare($sql);
    if (!$stmt) return 0.0;
    $stmt->bind_param('ii', $collectionId, $txId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return round((float)($row['paid'] ?? 0), 2);
}

function kogosha_instalment_extract_notes(string $description, string $className, string $periodLabel): string {
    $marker = 'Kogosha instalment: ' . $className . ' / ' . $periodLabel . ' - ';
    if (strpos($description, $marker) === 0) {
        return substr($description, strlen($marker));
    }
    return '';
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    header('Location: kogosha.php');
    exit;
}

$tx = kogosha_instalment_fetch($conn, (int)$id);
if (!$tx) {
    header('Location: kogosha.php');
    exit;
}

$blockedMessage = '';
if ((int)$tx['is_void'] === 1) {
    $blockedMessage = 'This instalment is voided and cannot be edited. Its record is preserved for audit purposes.';
} elseif ((int)$tx['collection_is_void'] === 1) {
    $blockedMessage = 'The Kogosha collection linked to this instalment is voided, so this instalment cannot be edited.';
}

$message = '';
$messageType = '';

$otherPaid = kogosha_instalment_other_paid($conn, (int)$tx['kogosha_collection_id'], (int)$tx['id']);
$maxAllowed = round((float)$tx['expected_amount'] - $otherPaid, 2);

$form = [
    'account_id'       => (int)$tx['account_id'],
    'amount'           => number_format((float)$tx['amount'], 2, '.', ''),
    'transaction_date' => (string)$tx['transaction_date'],
    'notes'            => kogosha_instalment_extract_notes(
        (string)($tx['description'] ?? ''),
        (string)$tx['class_name'],
        (string)$tx['period_label']
    ),
];

if ($blockedMessage === '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $accountId = filter_input(INPUT_POST, 'account_id', FILTER_VALIDATE_INT);
    $rawAmount = filter_input(INPUT_POST, 'amount', FILTER_VALIDATE_FLOAT);
    $paymentDate = (string)($_POST['payment_date'] ?? '');
    $notes = trim((string)($_POST['notes'] ?? ''));

    $form['account_id'] = (int)($accountId ?: 0);
    $form['amount'] = $rawAmount !== false
        ? number_format(round((float)$rawAmount, 2), 2, '.', '')
        : (string)($_POST['amount'] ?? '');
    $form['transaction_date'] = $paymentDate;
    $form['notes'] = $notes;

    $dateObj = DateTime::createFromFormat('!Y-m-d', $paymentDate);
    $validDate = ($dateObj && $dateObj->format('Y-m-d') === $paymentDate);
    $amount = ($rawAmount !== false) ? round((float)$rawAmount, 2) : false;

    if (!$accountId || $amount === false || $amount <= 0 || !$validDate) {
        $message = 'Please enter valid instalment details: account, cash given, and payment date are required.';
        $messageType = 'error';
    } elseif (strlen($notes) > 255) {
        $message = 'Notes are too long. Please use 255 characters or fewer.';
        $messageType = 'error';
    } else {
        $txStarted = false;
        try {
            $conn->begin_transaction();
            $txStarted = true;

            $lockedTx = kogosha_instalment_fetch($conn, (int)$id, true);
            if (!$lockedTx || (int)$lockedTx['is_void'] === 1 || (int)$lockedTx['collection_is_void'] === 1) {
                throw new Exception('This instalment can no longer be edited.');
            }

            $accountStmt = $conn->prepare('SELECT id, account_name FROM financial_accounts WHERE id = ?');
            if (!$accountStmt) throw new Exception('Unable to verify account.');
            $accountStmt->bind_param('i', $accountId);
            $accountStmt->execute();
            $account = $accountStmt->get_result()->fetch_assoc();
            $accountStmt->close();
            if (!$account) {
                throw new Exception('Invalid account.');
            }

            $otherPaidLocked = kogosha_instalment_other_paid(
                $conn,
                (int)$lockedTx['kogosha_collection_id'],
                (int)$lockedTx['id'],
                true
            );
            $allowed = round((float)$lockedTx['expected_amount'] - $otherPaidLocked, 2);
            if ($allowed <= 0) {
                throw new Exception('Other active instalments already reach the expected amount. Edit or void those instalments first.');
            }
            if ($amount > $allowed) {
                throw new Exception('Cash given cannot exceed the remaining expected amount of ' . number_format($allowed, 2) . ' RWF.');
            }

            $description = 'Kogosha instalment: ' . $lockedTx['class_name'] . ' / ' . $lockedTx['period_label'];
            if ($notes !== '') {
                $description .= ' - ' . $notes;
            }

            $up = $conn->prepare("
                UPDATE transactions
                SET account_id = ?, amount = ?, transaction_date = ?, description = ?
                WHERE id = ?
                  AND transaction_type = 'INCOME'
                  AND kogosha_collection_id = ?
            ");
            if (!$up) throw new Exception('Unable to prepare update.');
            $collectionId = (int)$lockedTx['kogosha_collection_id'];
            $up->bind_param('idssii', $accountId, $amount, $paymentDate, $description, $id, $collectionId);
            if (!$up->execute()) {
                $up->close();
                throw new Exception('Unable to update instalment.');
            }
            $up->close();

            $conn->commit();
            $txStarted = false;

            log_activity(
                $conn,
                'EDIT',
                'transaction',
                (int)$id,
                'Kogosha instalment corrected: ' . number_format((float)$lockedTx['amount'], 2) . ' -> ' . number_format($amount, 2)
                    . ' RWF; account ' . $account['account_name'] . '; date ' . $paymentDate
            );

            header('Location: kogosha.php?instalment_updated=1');
            exit;
        } catch (Throwable $e) {
            if ($txStarted) {
                $conn->rollback();
            }
            log_app_error('Kogosha instalment edit failed: ' . $e->getMessage());
            $message = 'Unable to update this instalment. Check the cash given and try again.';
            $messageType = 'error';
        }
    }
}

require_once __DIR__ . '/includes/header.php';

if ($blockedMessage !== ''): ?>
    <div class="alert alert-warning"><?= htmlspecialchars($blockedMessage) ?></div>
    <div class="card" style="max-width: 680px; margin: 0 auto;">
        <div class="card-title"><span>Kogosha Instalment #<?= (int)$id ?></span></div>
        <p><a href="kogosha.php" class="btn btn-secondary">Back to Kogosha</a></p>
    </div>
    <?php require_once __DIR__ . '/includes/footer.php'; ?>
    <?php exit; ?>
<?php endif; ?>

<?php if ($message !== ''): ?>
    <div class="alert alert-<?= htmlspecialchars($messageType) ?>"><?= htmlspecialchars($message) ?></div>
<?php endif; ?>

<div class="card" style="max-width: 680px; margin: 0 auto;">
    <div class="card-title">
        <span>Edit Kogosha Instalment #<?= (int)$id ?></span>
        <a href="kogosha.php" class="btn btn-secondary btn-sm">Cancel</a>
    </div>

    <div class="alert alert-info">
        <span>
            Receiver: <strong><?= htmlspecialchars($tx['receiver_label'] ?? '') ?></strong><br>
            Class / Period: <?= htmlspecialchars($tx['class_name']) ?> / <?= htmlspecialchars($tx['period_label']) ?><br>
            Expected: <?= number_format((float)$tx['expected_amount'], 2) ?> RWF |
            Other active instalments: <?= number_format($otherPaid, 2) ?> RWF |
            Maximum for this instalment: <strong><?= number_format($maxAllowed, 2) ?> RWF</strong>
        </span>
    </div>

    <form method="POST" action="edit_kogosha_instalment.php?id=<?= (int)$id ?>" class="form-grid"
          onsubmit="return confirm('Save this correction to the recorded Kogosha instalment?');">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="account_id">Account Received <span class="required">*</span></label>
            <select id="account_id" name="account_id" required>
                <option value="">Choose Cash or Bank</option>
                <?php
                $accounts = $conn->query('SELECT id, account_name FROM financial_accounts ORDER BY account_name ASC');
                if ($accounts): while ($a = $accounts->fetch_assoc()): ?>
                    <option value="<?= (int)$a['id'] ?>" <?= ((int)$form['account_id'] === (int)$a['id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($a['account_name']) ?>
                    </option>
                <?php endwhile; endif; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="amount">Cash Given (RWF) <span class="required">*</span></label>
            <input type="number" id="amount" name="amount" min="0.01" step="0.01" inputmode="decimal"
                   max="<?= htmlspecialchars(number_format($maxAllowed, 2, '.', '')) ?>"
                   value="<?= htmlspecialchars($form['amount'], ENT_QUOTES) ?>" required>
            <span class="input-hint">Enter the corrected amount actually received.</span>
        </div>

        <div class="form-group">
            <label for="payment_date">Payment Date <span class="required">*</span></label>
            <input type="date" id="payment_date" name="payment_date" required
                   value="<?= htmlspecialchars($form['transaction_date'], ENT_QUOTES) ?>">
        </div>

        <div class="form-group">
            <label for="notes">Notes (optional)</label>
            <input type="text" id="notes" name="notes" maxlength="255"
                   value="<?= htmlspecialchars($form['notes'], ENT_QUOTES) ?>" placeholder="Reason for correction">
            <span class="input-hint">Example: “Corrected from 5,000 to 4,500 after recount.”</span>
        </div>

        <div class="form-group col-span-2" style="display: flex; gap: 12px; margin-top: 10px;">
            <button type="submit" class="btn btn-primary">Save Correction</button>
            <a href="kogosha.php" class="btn btn-secondary">Cancel</a>
        </div>
    </form>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
