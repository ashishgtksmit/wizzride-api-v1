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
    // Exotel (same account as the old sendExotelSms in functions.php — copy the values from there)
    'exotel' => [
        'sid' => '',
        'api_key' => '',
        'api_token' => '',
        'subdomain' => 'api.exotel.com',
        'sender' => 'WZRIDE',
        'caller_id' => '', // the ExoPhone both sides see on masked calls, e.g. 03366XXXXXX
    ],
    // Old API the new modules call for trips (default shown)
    // 'legacy_api' => 'https://www.wizzride.com/app/api/getSrcDestPickDrop.php',
];
