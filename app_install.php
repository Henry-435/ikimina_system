<?php
// ======================================================================
// Install / Download Ikimina App
// Uses the browser's PWA install prompt when available. No APK is needed.
// ======================================================================

$pageTitle = 'Install App - Ikimina';
$activePage = 'install';

require_once __DIR__ . '/includes/header.php';

$isSecureContext = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')
    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
    || in_array(($_SERVER['HTTP_HOST'] ?? ''), ['localhost', '127.0.0.1'], true);
?>

<div class="card" style="max-width: 760px; margin: 0 auto;">
    <div class="card-title">
        <span>Install / Download Ikimina App</span>
        <a href="index.php" class="btn btn-secondary btn-sm">Back to Dashboard</a>
    </div>

    <p style="color: var(--text-muted); margin-bottom: 20px;">
        Use the button below to add Ikimina to your phone or computer. The app opens like a normal application,
        but it uses your existing Ikimina login and data.
    </p>

    <?php if (!$isSecureContext): ?>
        <div class="alert alert-warning">
            <span>
                App installation needs a secure address (HTTPS). Open this page using your HTTPS website address,
                or use <strong>localhost</strong> while testing on your computer.
            </span>
        </div>
    <?php endif; ?>

    <div id="installStatus" class="alert alert-info">
        <span>Checking whether this browser can install Ikimina...</span>
    </div>

    <div style="margin-bottom: 24px;">
        <button type="button" id="installAppBtn" class="btn btn-primary" style="display: none;">
            📲 Install / Download App
        </button>
    </div>

    <h3 style="font-size: 16px; color: var(--primary); margin-bottom: 10px;">If the button does not appear</h3>
    <ol style="line-height: 1.7; padding-left: 22px; margin-bottom: 22px;">
        <li><strong>Android / Chrome:</strong> open this page in Chrome, tap the three-dot menu, then choose
            <strong>Install app</strong> or <strong>Add to Home screen</strong>.</li>
        <li><strong>iPhone / Safari:</strong> open this page in Safari, tap the Share button, then choose
            <strong>Add to Home Screen</strong>.</li>
        <li><strong>Computer:</strong> look for the install icon in the address bar, or use the browser menu and
            choose <strong>Install Ikimina</strong>.</li>
    </ol>

    <div class="alert alert-success">
        <span>
            After installing, open Ikimina from your home screen or app menu. Your data stays on the Ikimina server;
            the installed app is only a shortcut with offline support.
        </span>
    </div>
</div>

<script>
(function () {
    var btn = document.getElementById('installAppBtn');
    var status = document.getElementById('installStatus');

    function showInstallable() {
        if (!btn || !status) return;
        btn.style.display = 'inline-block';
        status.className = 'alert alert-success';
        status.innerHTML = '<span>Your browser is ready. Tap the install button above.</span>';
    }

    function showManual() {
        if (!status) return;
        status.className = 'alert alert-warning';
        status.innerHTML = '<span>No automatic install prompt is available right now. Use the manual steps below.</span>';
    }

    if (window.ikiminaInstallPrompt) {
        showInstallable();
    } else {
        showManual();
    }

    window.addEventListener('ikiminaInstallReady', showInstallable);
    window.addEventListener('ikiminaInstallHidden', function () {
        if (btn) btn.style.display = 'none';
        if (status) {
            status.className = 'alert alert-success';
            status.innerHTML = '<span>Ikimina is installed. Open it from your home screen or app menu.</span>';
        }
    });

    if (btn) {
        btn.addEventListener('click', async function () {
            if (!window.ikiminaInstallPrompt) {
                showManual();
                return;
            }
            var promptEvent = window.ikiminaInstallPrompt;
            promptEvent.prompt();
            var choice = await promptEvent.userChoice;
            window.ikiminaInstallPrompt = null;
            btn.style.display = 'none';
            if (choice && choice.outcome === 'accepted') {
                status.className = 'alert alert-success';
                status.innerHTML = '<span>Ikimina is being installed. You can open it from your home screen or app menu.</span>';
            } else {
                showManual();
            }
        });
    }
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
