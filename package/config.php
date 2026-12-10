<?php

// WPASM-PHP configuration. Every key can also be set with a WPASM_* environment variable.
return [
    'binary' => 'guest/wp-fcgi',          // the unmodified WPASM executable (relative to app/)
    'docroot' => 'guest/static',          // WPASM static files (WP_ABSPATH inside the guest)
    'db_host' => '127.0.0.1',             // MySQL/MariaDB host (IPv4 or hostname)
    'db_port' => 3306,
    // 'db_socket' => '/var/run/mysqld/mysqld.sock', // use a Unix socket instead of TCP
    'db_user' => 'wp',
    'db_pass' => 'change-me',
    'db_name' => 'wordpress',
    'table_prefix' => 'wp_',
    'time_limit' => 60,                   // seconds of emulation per request
];
