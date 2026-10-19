<?php

return [
    'encryption_key' => env('BACKUP_ENCRYPTION_KEY'),
    'offsite_path' => env('BACKUP_OFFSITE_PATH'),
    'alert_email' => env('BACKUP_ALERT_EMAIL'),
    'mysqldump_path' => env('BACKUP_MYSQLDUMP_PATH'),
];
