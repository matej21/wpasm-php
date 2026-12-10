<?php

declare(strict_types=1);

// Loads the emulator, the Playground translator and MySQL wire-protocol session, and the shim.
require_once __DIR__ . '/../src/autoload.php';
require_once __DIR__ . '/sqlite-seed.php';
$proxy = __DIR__ . '/../vendor-src/sqlite-database-integration/packages/mysql-proxy/src';
require_once $proxy . '/exceptions.php';
require_once $proxy . '/class-logger.php';
require_once $proxy . '/class-mysql-result.php';
require_once $proxy . '/class-mysql-protocol.php';
require_once $proxy . '/class-mysql-authentication.php';
require_once $proxy . '/Adapter/class-adapter.php';
require_once $proxy . '/class-mysql-session.php';
require_once __DIR__ . '/src/SqliteAdapter.php';
require_once __DIR__ . '/src/ShimLogger.php';
require_once __DIR__ . '/src/MysqlShimFd.php';
require_once __DIR__ . '/src/SqliteConnector.php';
