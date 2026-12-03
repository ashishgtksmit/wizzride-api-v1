<?php

/**
 * Copy to local.production.php on the server (same folder) and edit there.
 * local.production.php is never committed to git. Both calls-v1 and captain-v1 read it.
 */

return [
    'flags' => [
        'captain_app' => false, // true = the new driver app API is open to every driver
    ],
    // driver_id values that can use the new app while captain_app is false (TEST- accounts)
    'test_driver_ids' => [],
];
