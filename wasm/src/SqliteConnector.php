<?php

declare(strict_types=1);

namespace WpasmPhp\Wasm;

use WP_MySQL_Proxy\MySQL_Authentication;
use WP_MySQL_Proxy\MySQL_Protocol;
use WP_MySQL_Proxy\MySQL_Session;
use WpasmPhp\Linux\DatabaseConnector;
use WpasmPhp\Linux\Fd\FileDescription;

/**
 * In-process MySQL server for the guest, backed by SQLite through the Playground translator.
 * All sessions share one driver (SQL mode, LAST_INSERT_ID, transactions): fine while the guest's
 * connections are sequential, as WPASM's are.
 */
final class SqliteConnector implements DatabaseConnector
{
    private int $connections = 0;
    public readonly SqliteAdapter $adapter;
    public readonly ShimLogger $logger;
    private readonly MySQL_Authentication $auth;

    public function __construct(string $sqlitePath, string $user, string $password)
    {
        $this->adapter = new SqliteAdapter(wasm_open_sqlite($sqlitePath));
        $this->logger = new ShimLogger();
        $this->auth = new MySQL_Authentication($user, $password, MySQL_Protocol::AUTH_PLUGIN_MYSQL_NATIVE_PASSWORD);
    }

    public function connect(): FileDescription
    {
        return new MysqlShimFd(new MySQL_Session($this->adapter, ++$this->connections, $this->auth, $this->logger));
    }
}
