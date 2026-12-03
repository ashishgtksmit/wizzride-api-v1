# Deploying calls-v1 and captain-v1

Both folders are uploaded by SFTP next to the existing API, in `public_html/app/api/`:

    app/api/sightseeing-v2/   (already there; its Response and dbcon parser are reused)
    app/api/dbcon.php         (already there; credentials are read from it, never copied)
    app/api/calls-v1/         ← upload
    app/api/captain-v1/       ← upload

Nothing in the old API is edited.

## Item 1 (foundation), first upload

1. **Database backup.** phpMyAdmin → `wizzride_wizzrnb5_dbtest` → Export (quick, SQL). Keep the file.
2. **Migration.** phpMyAdmin → `wizzride_wizzrnb5_dbtest` → SQL → paste
   `calls-v1/migrations/2026_12_03_001_app_test_entities.sql` → Go. It only creates the table `app_test_entities`.
   (Undo: `…001_app_test_entities.undo.sql`.)
3. **Upload** `calls-v1/` and `captain-v1/` into `app/api/`. Don't upload `tests/`, `docs/`, `migrations/` or `.git`.
4. **Config.** On the server, copy `calls-v1/config/local.example.php` to `calls-v1/config/local.production.php`.
   Leave every flag `false` for now.
5. **Check.** Open in a browser:
   - https://wizzride.com/app/api/calls-v1/health
   - https://wizzride.com/app/api/captain-v1/health

   Both should show `"success":true`. `DATABASE_UNAVAILABLE` means `dbcon.php` wasn't found next to the folders.

## Every later upload

- Run any new file in `migrations/` first (backup before), in date order.
- Re-upload only the files listed in that item's notes.
- Feature switches: edit `calls-v1/config/local.production.php` on the server.

## Local tests

    php calls-v1/tests/run.php
