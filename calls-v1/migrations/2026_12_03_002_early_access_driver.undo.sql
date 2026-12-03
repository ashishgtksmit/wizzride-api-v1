-- Undo for 002. Removes the driver row ONLY if 002 created it (no car linked, no trips yet).
DELETE d FROM driver_details d
WHERE d.driver_contact = '8637554387' AND d.driver_fname = 'Ashish' AND d.driver_lname = 'Mittal'
  AND NOT EXISTS (SELECT 1 FROM car_details c WHERE c.driver_id = d.driver_id);
