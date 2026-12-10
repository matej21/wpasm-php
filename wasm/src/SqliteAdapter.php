<?php

declare(strict_types=1);

namespace WpasmPhp\Wasm;

use PDO;
use PDOException;
use WP_MySQL_On_SQLite;
use WP_MySQL_Proxy\Adapter\Adapter;
use WP_MySQL_Proxy\MySQL_Protocol;
use WP_MySQL_Proxy\MySQL_Result;

/**
 * Runs the guest's queries through the Playground MySQL-to-SQLite translator. Same as the proxy's
 * SQLite_Adapter, but on an already open driver (database `wordpress`, non-strict sql_mode).
 */
final class SqliteAdapter implements Adapter
{
    private const TYPES = [
        'DECIMAL' => MySQL_Protocol::FIELD_TYPE_DECIMAL,
        'TINY' => MySQL_Protocol::FIELD_TYPE_TINY,
        'SHORT' => MySQL_Protocol::FIELD_TYPE_SHORT,
        'LONG' => MySQL_Protocol::FIELD_TYPE_LONG,
        'FLOAT' => MySQL_Protocol::FIELD_TYPE_FLOAT,
        'DOUBLE' => MySQL_Protocol::FIELD_TYPE_DOUBLE,
        'NULL' => MySQL_Protocol::FIELD_TYPE_NULL,
        'TIMESTAMP' => MySQL_Protocol::FIELD_TYPE_TIMESTAMP,
        'LONGLONG' => MySQL_Protocol::FIELD_TYPE_LONGLONG,
        'INT24' => MySQL_Protocol::FIELD_TYPE_INT24,
        'DATE' => MySQL_Protocol::FIELD_TYPE_DATE,
        'TIME' => MySQL_Protocol::FIELD_TYPE_TIME,
        'DATETIME' => MySQL_Protocol::FIELD_TYPE_DATETIME,
        'YEAR' => MySQL_Protocol::FIELD_TYPE_YEAR,
        'NEWDATE' => MySQL_Protocol::FIELD_TYPE_NEWDATE,
        'VARCHAR' => MySQL_Protocol::FIELD_TYPE_VARCHAR,
        'BIT' => MySQL_Protocol::FIELD_TYPE_BIT,
        'NEWDECIMAL' => MySQL_Protocol::FIELD_TYPE_NEWDECIMAL,
        'ENUM' => MySQL_Protocol::FIELD_TYPE_ENUM,
        'SET' => MySQL_Protocol::FIELD_TYPE_SET,
        'TINY_BLOB' => MySQL_Protocol::FIELD_TYPE_TINY_BLOB,
        'MEDIUM_BLOB' => MySQL_Protocol::FIELD_TYPE_MEDIUM_BLOB,
        'LONG_BLOB' => MySQL_Protocol::FIELD_TYPE_LONG_BLOB,
        'BLOB' => MySQL_Protocol::FIELD_TYPE_BLOB,
        'VAR_STRING' => MySQL_Protocol::FIELD_TYPE_VAR_STRING,
        'STRING' => MySQL_Protocol::FIELD_TYPE_STRING,
        'GEOMETRY' => MySQL_Protocol::FIELD_TYPE_GEOMETRY,
    ];

    public float $querySeconds = 0.0;
    public int $queries = 0;

    public function __construct(private readonly WP_MySQL_On_SQLite $driver)
    {
        $driver->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    }

    public function handle_query(string $query): MySQL_Result
    {
        $t = hrtime(true);
        $this->queries++;
        try {
            $st = $this->driver->query($query, PDO::FETCH_NUM);
            $insertId = (int) $this->driver->lastInsertId();
            if ($st->columnCount() === 0) {
                return MySQL_Result::from_data($st->rowCount(), $insertId, [], []);
            }
            $rows = $st->fetchAll();
            $columns = [];
            for ($i = 0; $i < $st->columnCount(); $i++) {
                $meta = $st->getColumnMeta($i);
                if ($meta === false || !isset(self::TYPES[$meta['native_type']])) {
                    throw new \UnexpectedValueException("unknown column type in result of: $query");
                }
                $columns[] = [
                    'name' => $meta['name'],
                    'length' => $meta['len'],
                    'type' => self::TYPES[$meta['native_type']],
                    'flags' => 129,
                    'decimals' => $meta['precision'],
                ];
            }
            return MySQL_Result::from_data(0, $insertId, $columns, $rows);
        } catch (PDOException $e) {
            $info = $e->errorInfo;
            if (!is_array($info) || !isset($info[0], $info[1], $info[2]) || self::isInternalError($e)) {
                throw $e; // the session logs it and sends a generic error, without internal details
            }
            return MySQL_Result::from_error((string) $info[0], (int) $info[1], (string) $info[2]);
        } finally {
            $this->querySeconds += (hrtime(true) - $t) / 1e9;
        }
    }

    /** A PHP Error the driver wrapped as a query error is a bug, and its message may hold host paths. */
    private static function isInternalError(PDOException $e): bool
    {
        for ($cause = $e->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \Error) {
                return true;
            }
        }
        return false;
    }
}
