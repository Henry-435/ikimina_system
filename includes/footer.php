        </main> <!-- /.page-body -->
    </div> <!-- /.app-main -->

    <!-- Mobile Bottom Navigation Bar (< 640px) -->
    <nav class="mobile-bottom-nav">
        <a href="index.php" class="bottom-nav-item <?= ($activePage ?? '') === 'dashboard' ? 'active' : '' ?>">
            <span class="nav-icon">📊</span>
            <span>Home</span>
        </a>
        <a href="income.php" class="bottom-nav-item <?= ($activePage ?? '') === 'income' ? 'active' : '' ?>">
            <span class="nav-icon">💰</span>
            <span>Income</span>
        </a>
        <a href="expenses.php" class="bottom-nav-item <?= ($activePage ?? '') === 'expenses' ? 'active' : '' ?>">
            <span class="nav-icon">💸</span>
            <span>Expenses</span>
        </a>
        <a href="loans.php" class="bottom-nav-item <?= ($activePage ?? '') === 'loans' ? 'active' : '' ?>">
            <span class="nav-icon">📑</span>
            <span>Loans</span>
        </a>
        <a href="#" id="bottomNavMore" class="bottom-nav-item">
            <span class="nav-icon">☰</span>
            <span>More</span>
        </a>
    </nav>
</div> <!-- /.app-container -->

<script src="assets/web.js"></script>
<script>
// Capture the PWA install prompt so the Install App button can use it later.
window.ikiminaInstallPrompt = null;
window.addEventListener('beforeinstallprompt', function (event) {
  event.preventDefault();
  window.ikiminaInstallPrompt = event;
  window.dispatchEvent(new Event('ikiminaInstallReady'));
});
window.addEventListener('appinstalled', function () {
  window.ikiminaInstallPrompt = null;
  window.dispatchEvent(new Event('ikiminaInstallHidden'));
});

if ('serviceWorker' in navigator) {
  window.addEventListener('load', function () {
    // Versioned URL avoids a stale InfinityFree 302 cached for the bare sw.js path.
    navigator.serviceWorker.register('./sw.js?v=20261221a').catch(function () {
      // Silent fail: app still works without PWA install/offline support.
    });
  });
}
</script>
</body>
</html>
