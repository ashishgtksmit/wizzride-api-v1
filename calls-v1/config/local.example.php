<?php

/**
 * Copy to local.production.php on the server (same folder) and edit there.
 * local.production.php is never committed to git. Both calls-v1 and captain-v1 read it.
 */

return [
    'flags' => [
        'captain_app' => false, // true = the new driver app API is open to every driver
    ],
    // Driver phone numbers (driver_details.driver_contact) that can use the new app before launch
    'early_access_phones' => ['8637554387'],
];
