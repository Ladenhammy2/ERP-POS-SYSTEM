<?php

return [
    'log_body_retention_days' => (int) env('NTF_LOG_BODY_RETENTION_DAYS', 365),

    'fcm' => [
        // Firebase service-account JSON — keep it outside public/ and out of git.
        'credentials' => env('FCM_CREDENTIALS', 'storage/app/private/firebase-service-account.json'),
        'android_channel' => env('FCM_ANDROID_CHANNEL', 'sehacore_alerts'),
    ],
];
