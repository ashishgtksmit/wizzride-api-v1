# Deploying calls-v1 and captain-v1

Both folders are uploaded by SFTP next to the existing API, in `public_html/app/api/`:

    app/api/sightseeing-v2/   (already there; its Response and dbcon parser are reused)
    app/api/dbcon.php         (already there; credentials are read from it, never copied)
    app/api/calls-v1/         ← upload
    app/api/captain-v1/       ← upload

Nothing in the old API is edited.

## Item 1 (foundation), first upload

No database changes in this item.

1. **Upload** `calls-v1/` and `captain-v1/` into `app/api/`. Don't upload `tests/`, `docs/` or `.git`.
2. **Config.** On the server, copy `calls-v1/config/local.example.php` to `calls-v1/config/local.production.php`.
   Leave `captain_app` as `false`.
3. **Check.** Open in a browser:
   - https://wizzride.com/app/api/calls-v1/health
   - https://wizzride.com/app/api/captain-v1/health

   Both should show `"success":true`. `DATABASE_UNAVAILABLE` means `dbcon.php` wasn't found next to the folders.
4. **Early-access driver (8637554387).** phpMyAdmin → `wizzride_wizzrnb5_dbtest` → SQL:

       SELECT driver_id, driver_fname, driver_lname, driver_Status
       FROM driver_details WHERE driver_contact = '8637554387';

   - One row with `driver_Status` = `ACTIVE`: nothing to do.
   - No row: add the driver (it appears in the old admin's driver list like any driver):

         INSERT INTO driver_details (driver_fname, driver_lname, driver_contact, driver_Status)
         VALUES ('Ashish', 'Mittal', '8637554387', 'ACTIVE');

   The phone is already in `early_access_phones` in the config file from step 2.

## Every later upload

- Run any new file in `migrations/` first (backup before), in date order.
- Re-upload only the files listed in that item's notes.
- Feature switches: edit `calls-v1/config/local.production.php` on the server.

## Local tests

    php calls-v1/tests/run.php
