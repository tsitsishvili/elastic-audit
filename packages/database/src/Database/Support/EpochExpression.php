<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * SQL for a datetime column as whole seconds since the Unix epoch, for grouping rows by time in the database.
 *
 * The stores keep UTC wall time in a datetime column without a zone, so each expression reads the column as UTC and
 * ignores the session's time zone. Fractions of a second are dropped, never rounded, so a row at 10:59:59.700 stays
 * in the second, and the hour, it happened in.
 */
final class EpochExpression
{
    public static function for(ConnectionInterface $connection, string $column): string
    {
        if (! $connection instanceof Connection) {
            throw new InvalidArgumentException('Epoch expressions need an Illuminate\Database\Connection.');
        }

        $column = $connection->getQueryGrammar()->wrap($column);

        return match ($connection->getDriverName()) {
            'mysql', 'mariadb' => "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', {$column})",
            // A cast alone would round the fraction to the nearest second.
            'pgsql'  => "CAST(FLOOR(EXTRACT(EPOCH FROM {$column})) AS BIGINT)",
            'sqlite' => "CAST(strftime('%s', {$column}) AS INTEGER)",
            default  => throw new InvalidArgumentException(
                "The database driver [{$connection->getDriverName()}] is not supported; use MySQL, MariaDB, PostgreSQL or SQLite.",
            ),
        };
    }
}
