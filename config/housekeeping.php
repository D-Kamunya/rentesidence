<?php

/*
 | Disk housekeeping (housekeeping:files, hourly). Every file the app writes has a bound.
 */
return [
    'logs' => [
        'path'          => storage_path('logs'),
        'days'          => (int) env('LOG_DAILY_DAYS', 14),      // dated logs older than this are deleted
        'file_max_mb'   => (int) env('LOG_FILE_MAX_MB', 50),     // any single log above this is cut down…
        'file_keep_mb'  => (int) env('LOG_FILE_KEEP_MB', 5),     // …to its last N MB
        'total_max_mb'  => (int) env('LOG_TOTAL_MAX_MB', 500),   // hard ceiling for the whole folder
    ],
    'debugbar' => [
        'path'  => storage_path('debugbar'),
        'hours' => 24,
    ],
    'backups' => [
        'path'        => base_path('database/backups'),
        'keep_days'   => (int) env('BACKUP_KEEP_DAYS', 14),     // every nightly backup for 2 weeks
        'keep_months' => (int) env('BACKUP_KEEP_MONTHS', 6),    // + the first backup of each month for 6 months
    ],
];
