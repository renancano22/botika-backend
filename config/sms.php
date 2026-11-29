<?php

/*
| Choose one SMS provider. There is no automatic fallback or retry.
| Keep credentials on the backend only. Missing credentials log instead of sending.
*/
return [
    // Docker runs a database queue worker in the existing web service.
    'queue_enabled' => env('SMS_QUEUE_ENABLED', true),
    'provider' => env('SMS_PROVIDER', 'semaphore'),
    'textbee' => [
        'api_key' => env('TEXTBEE_API_KEY'),
        'device_id' => env('TEXTBEE_DEVICE_ID'),
        'url' => env('TEXTBEE_URL', 'https://api.textbee.dev/api/v1/gateway'),
        // Optional, zero-based: 0 = SIM 1, 1 = SIM 2. Empty uses the phone's preferred SIM.
        'sim_slot_index' => env('TEXTBEE_SIM_SLOT_INDEX'),
    ],
    'semaphore' => [
        'api_key' => env('SEMAPHORE_API_KEY'),
        'sender_name' => env('SEMAPHORE_SENDER_NAME'),
        'url' => env('SEMAPHORE_URL', 'https://api.semaphore.co/api/v4/messages'),
    ],
];
