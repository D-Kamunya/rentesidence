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
    // Database rows (housekeeping:records, daily). Agreed with the user 2026-12-08. Money, tenancy
    // and legal records are NEVER here: invoices, orders, payments, wallets/commissions, credit
    // ledgers, agreements + their history, tenants.
    'records' => [
        'sms_history_months'         => (int) env('KEEP_SMS_HISTORY_MONTHS', 12), // owners may question SMS charges
        'mail_history_months'        => (int) env('KEEP_MAIL_HISTORY_MONTHS', 6),
        'notifications_read_days'    => (int) env('KEEP_READ_NOTIFICATIONS_DAYS', 90),
        'notifications_unread_months'=> (int) env('KEEP_UNREAD_NOTIFICATIONS_MONTHS', 12),
        'incidents_resolved_months'  => (int) env('KEEP_RESOLVED_INCIDENTS_MONTHS', 12), // open ones are never deleted
        'batch'                      => 2000,  // rows per delete, so the tables never lock for long
        'max_batches'                => 250,   // per table per run (500k rows); the rest goes next night
    ],
];
