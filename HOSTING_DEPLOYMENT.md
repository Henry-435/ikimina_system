# Ikimina Hosting Deployment Guide â€” December 2026

This guide covers the safe hosting update for the 2026-12 features:
capital shares, manual monthly loan interest, interest income, Kogosha, CSV/XLSX import, PWA install,
non-member Kogosha receivers, optional loan insurers, and Kogosha instalment edits.

## Ready-made upload package

A prepared archive is included:

- `ikimina_hosting_update_2026-12.zip`
- `ikimina_hosting_update_2026-12.zip.sha256`

Extract it and upload the contents, preserving folder structure. The package includes the InfinityFree-safe
no-redirect `.htaccess`. It excludes local `config/`, `logs/`, `.git/`, unused manifest files, the local DB dump,
and rollback/legacy upgrade SQL. Check the SHA-256 sidecar before uploading.

## Golden rules

1. **Back up the live database and files first.**
2. **Do not overwrite the hosted `config/database.php`** with the local XAMPP version.
3. **Do not run `rollback_2026_12.sql` on live.** It is a local rollback aid and removes new tables/columns.
4. **Do not import `ikimina_db.sql` over an existing live database.** It is a local dump with test data.
5. On InfinityFree free hosting, **do not use `hosting_import.sql` or `upgrade_2026_12.sql` directly** if the
   database user lacks `CREATE VIEW`. Use the no-view files listed below.

---

## Option A â€” Existing hosted database (most likely)

Use this when your hosted Ikimina database already exists and has members/transactions.

### 1. Backup

- Download a full database export from phpMyAdmin.
- Download a copy of the current hosted files, especially `config/database.php`.

### 2. Apply SQL in phpMyAdmin

In the correct hosted database, run these files **in order**:

1. `upgrade_2026_12_hosting.sql`
   - Skip only if you already applied the F1â€“F6 hosting migration earlier.
   - Adds shares, monthly interest, interest reporting support, Kogosha collections, and import batches.
   - Contains **no `CREATE VIEW`** statements.

2. `upgrade_2026_12b_additions.sql`
   - Adds non-member Kogosha receiver fields.
   - Allows `kogosha_collections.member_id` to be `NULL` without changing existing values.
   - Adds `loans.insurer_member_id`.
   - Contains **no `CREATE VIEW`** statements.

Both files are idempotent, so re-running them is safe.

### 3. Confirm the schema

Run these in phpMyAdmin SQL:

```sql
SHOW COLUMNS FROM kogosha_collections LIKE 'receiver_name';
SHOW COLUMNS FROM kogosha_collections LIKE 'is_member';
SHOW COLUMNS FROM loans LIKE 'insurer_member_id';
SHOW TABLES LIKE 'member_shares';
SHOW TABLES LIKE 'import_batches';
```

All five should return a row.

---

## Option B â€” Fresh empty hosted database

Use this only when creating a brand-new database.

1. Import `hosting_import_no_views.sql`.
   - This is `hosting_import.sql` with the three `CREATE VIEW` statements removed.
   - The PHP application uses inline SQL and does **not** require those views.
2. Create the first Admin account using your existing admin setup method.
   - This package does not include `setup_admin.php`.
3. Apply `upgrade_2026_12_hosting.sql`.
4. Apply `upgrade_2026_12b_additions.sql`.
5. Set the hosted database credentials in `config/config.php` or the file your installation uses.

Do **not** use `hosting_import.sql` itself on InfinityFree free hosting if `CREATE VIEW` is denied.

---

## Files to upload

Upload all changed/new application files. Exclude `.git/`, `logs/`, local config files, and rollback SQL unless you
intentionally keep a private backup copy outside the public web root.

### Root files

- `.htaccess` â€” use the supplied no-redirect version on InfinityFree
- `index.php`
- `activity_log.php`
- `app_install.php`
- `delete_member.php`
- `edit_kogosha_collection.php`
- `edit_kogosha_instalment.php`
- `edit_loan.php`
- `edit_member.php`
- `edit_repayment.php`
- `edit_transaction.php`
- `edit_transfer.php`
- `expenses.php`
- `export_csv.php`
- `import.php`
- `income.php`
- `kogosha.php`
- `loans.php`
- `member_statement.php`
- `members.php`
- `print_summary.php`
- `repayments.php`
- `reports.php`
- `transfers.php`
- `users.php`
- `void_record.php`

### Includes

- `includes/auth.php`
- `includes/footer.php`
- `includes/header.php`
- `includes/import_helpers.php`
- `includes/loan_interest.php`
- `includes/pwa_manifest.php`
- `includes/reports_data.php`

### Assets and PWA

- `assets/style.css`
- `assets/web.js` if it is not already on hosting
- `assets/icons/`
- `sw.js`
- `offline.html`

`manifest.php` and `manifest.webmanifest` are no longer used by the app. You may omit them. The active manifest is
generated in-page as a blob URL by `includes/pwa_manifest.php`, which avoids InfinityFree's Browser Security System
HTML challenge.

### SQL files

Upload these for reference or future use, but only apply the ones described above:

- `upgrade_2026_12_hosting.sql`
- `upgrade_2026_12b_additions.sql`
- `hosting_import_no_views.sql` for fresh installs only

---

## Post-upload smoke test

1. Log in and open the dashboard.
   - Account balances must load without a database error.
2. Open **Kogosha**.
   - Create a collection with **Not a member** selected.
   - Record an instalment.
   - Use **Edit** on that instalment and correct the cash amount.
   - Confirm a too-large amount is rejected.
3. Open **Loans**.
   - Create or edit a loan with an insurer.
   - Confirm the insurer must differ from the borrower.
   - Confirm the insurer appears in the loan list.
4. Open **Reports** and **Print Summary**.
   - Confirm the `Insurer` column appears.
5. Export the loans CSV.
   - Confirm `Insurer` is the last column.
6. Open **Import**.
   - Preview, confirm, and undo a test CSV.
   - No â€œUnable to create import batchâ€ error should appear.
7. Open **Install App**.
   - Use the install button if the browser offers it.
   - Otherwise follow the manual Android/iPhone/computer instructions.
   - In Chrome DevTools â†’ Application â†’ Manifest, confirm the manifest URL is a `blob:` URL with no syntax error.

---

## Known error shortcuts

| Symptom | Cause | Fix |
|---|---|---|
| `#1142 CREATE VIEW command denied` | Wrong SQL file used | Use `upgrade_2026_12_hosting.sql` / `upgrade_2026_12b_additions.sql`, or `hosting_import_no_views.sql` for fresh DB |
| `Manifest: Line: 1, column: 1, Syntax error` with `Content-Type: text/html` | Old direct manifest URL still cached or used | Hard refresh; use the blob manifest from `includes/pwa_manifest.php` |
| `Unable to create import batch` | Old `import.php` still on hosting | Re-upload the fixed `import.php` |
| Every URL redirects to `errors.infinityfree.net/errors/403/` | HTTPS `RewriteRule` in root `.htaccess` | Upload the supplied no-redirect `.htaccess`; if needed, rename the old one to `.htaccess.bak` first |
| Root works but `sw.js` or `offline.html` still shows 403 | InfinityFree cached the old 302 for 30 days | Open with a cache-buster such as `?v=20261222a`, or clear site data; the app now registers `sw.js?v=20261222a` |
| Install button never appears | Browser does not offer `beforeinstallprompt` | Use the manual install steps on the Install App page; HTTPS is required |

---

## Local verification already completed

- Fresh no-view base import + both upgrade files applied successfully on a clean local database.
- Both upgrade files re-applied successfully (idempotency confirmed).
- Verification database contained **0 views**.
- New columns and tables were present after apply.
- Temporary verification database was removed.

