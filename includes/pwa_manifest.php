<?php
// ======================================================================
// PWA manifest generated inside the page as a Blob URL.
//
// InfinityFree free hosting enforces a "Browser Security System" that
// replaces direct requests for manifest files (manifest.json,
// manifest.webmanifest, and even PHP manifest endpoints) with an HTML
// JavaScript challenge. Chrome then reports:
//   "Manifest: Line: 1, column: 1, Syntax error."
//
// Building the manifest in the page itself avoids that server request
// entirely, so install works on InfinityFree while localhost/PWA still
// behaves the same way.
// ======================================================================
?>
<script id="ikimina-manifest-placeholder"></script>
<script>
(function () {
  var origin = window.location.origin;
  var path = window.location.pathname;
  var basePath = path.substring(0, path.lastIndexOf('/') + 1);
  if (basePath.charAt(basePath.length - 1) !== '/') basePath += '/';

  var manifestData = {
    name: 'Ikimina Management System',
    short_name: 'Ikimina',
    description: 'Ikimina savings group management system',
    start_url: origin + basePath + 'index.php',
    scope: origin + basePath,
    display: 'standalone',
    background_color: '#f5f7fb',
    theme_color: '#166534',
    orientation: 'any',
    icons: [
      {
        src: origin + basePath + 'assets/icons/icon-original.png?v=4',
        sizes: '192x192',
        type: 'image/png',
        purpose: 'any maskable'
      },
      {
        src: origin + basePath + 'assets/icons/icon-512.png?v=4',
        sizes: '512x512',
        type: 'image/png',
        purpose: 'any maskable'
      }
    ]
  };

  var blob = new Blob([JSON.stringify(manifestData)], { type: 'application/manifest+json' });
  var manifestUrl = URL.createObjectURL(blob);
  var link = document.createElement('link');
  link.rel = 'manifest';
  link.href = manifestUrl;
  document.head.appendChild(link);
})();
</script>
