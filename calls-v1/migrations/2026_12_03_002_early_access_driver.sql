-- calls-v1 · 002 · make sure the early-access driver 8637554387 exists (Ashish Mittal)
-- Run in phpMyAdmin on wizzride_wizzrnb5_dbtest. Safe to run more than once:
-- it adds the driver only if no driver row has this number yet. Undo: 002 undo file.
INSERT INTO driver_details (driver_fname, driver_lname, driver_contact, driver_Status)
SELECT 'Ashish', 'Mittal', '8637554387', 'ACTIVE' FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM driver_details WHERE driver_contact IN ('8637554387', '+918637554387')
);
