<?php

/**
 * Copy to local.production.php on the server (same folder) and edit there.
 * local.production.php is never committed to git. Both calls-v1 and captain-v1 read it.
 */

return [
    'flags' => [
        'captain_app' => false, // true = the new driver app API is open to every driver
    ],
    // Real driver_id values that can use the new app before launch (while captain_app is false)
    'early_access_driver_ids' => [],
];
