<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('GOOGLE_SIGN_IN_ENABLED', false),
    'tenant_id' => env('GOOGLE_SIGN_IN_TENANT_ID'),
    'server_client_id' => env('GOOGLE_SIGN_IN_SERVER_CLIENT_ID'),
    'android_client_id' => env('GOOGLE_SIGN_IN_ANDROID_CLIENT_ID'),
    'additional_android_client_ids' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('GOOGLE_SIGN_IN_ADDITIONAL_ANDROID_CLIENT_IDS', '')),
    ))),
    'ios_client_id' => env('GOOGLE_SIGN_IN_IOS_CLIENT_ID'),
];
