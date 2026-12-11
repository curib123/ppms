<?php

declare(strict_types=1);

namespace App\Database\UtcMySQLi;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\MySQLi\Builder;
use CodeIgniter\Database\MySQLi\Connection as MySQLiConnection;
use CodeIgniter\Database\MySQLi\PreparedQuery;
use CodeIgniter\Database\MySQLi\Result;
use mysqli_sql_exception;

// CodeIgniter resolves these from the connection class's namespace.
class_alias(Builder::class, __NAMESPACE__ . '\\Builder');
class_alias(PreparedQuery::class, __NAMESPACE__ . '\\PreparedQuery');
class_alias(Result::class, __NAMESPACE__ . '\\Result');

final class Connection extends MySQLiConnection
{
    public function __construct(array $params)
    {
        // The framework's builder, forge and utilities still use MySQLi.
        $params['DBDriver'] = 'MySQLi';
        parent::__construct($params);
    }

    public function connect(bool $persistent = false)
    {
        $connection = parent::connect($persistent);
        if ($connection === false) {
            return false;
        }

        try {
            $connection->query("SET SESSION time_zone = '+00:00'");
        } catch (mysqli_sql_exception $error) {
            $connection->close();
            throw new DatabaseException('Could not set the database session time zone to UTC.', 0, $error);
        }
        return $connection;
    }
}
