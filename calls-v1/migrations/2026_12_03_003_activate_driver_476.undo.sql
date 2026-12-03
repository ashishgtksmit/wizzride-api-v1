-- Undo for 003: puts driver 476 back to INACTIVE.
UPDATE driver_details SET driver_Status = 'INACTIVE' WHERE driver_id = 476 AND driver_contact = '8637554387';
