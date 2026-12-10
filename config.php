<?php

// Local development configuration (tools/db/setup.sh starts MariaDB on 127.0.0.1:33325).
// Every key can be overridden with a WPASM_* environment variable (see src/Wpasm/Config.php).
return [
    'binary' => 'guest/wp-fcgi',
    'docroot' => 'guest/static',
    'db_host' => '127.0.0.1',
    'db_port' => 33325,
    'db_user' => 'wp',
    'db_pass' => 'wppass',
    'db_name' => 'wordpress',
];
