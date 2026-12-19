<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Database connection
    |--------------------------------------------------------------------------
    |
    | The connection that holds the audit tables. Null uses the application's
    | default connection. Supported: MySQL 8+, MariaDB 10.6+, PostgreSQL 13+ and
    | SQLite 3.35+ (SQLite is for tests and small apps).
    |
    */
    'connection' => env('AUDIT_DB_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Tables
    |--------------------------------------------------------------------------
    */
    'tables' => [
        'http_logs'     => 'audit_http_logs',
        'activity_logs' => 'audit_activity_logs',
    ],
];
