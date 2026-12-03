-- calls-v1 · 003 · reactivate Ashish's existing driver record (driver_id 476, 8637554387) for early access.
-- Run in phpMyAdmin on wizzride_wizzrnb5_dbtest. Undo: 003 undo file.
UPDATE driver_details SET driver_Status = 'ACTIVE'
WHERE driver_id = 476 AND driver_contact = '8637554387' AND driver_Status = 'INACTIVE';
