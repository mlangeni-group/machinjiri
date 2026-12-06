<?php

namespace Mlangeni\Machinjiri\Core\Database\Connection;

use \PDO;
use \PDOException;
use \PDOStatement;
use Mlangeni\Machinjiri\Core\Exceptions\DatabaseException;
use Mlangeni\Machinjiri\Core\Artisans\Events\Factory;
use Mlangeni\Machinjiri\Core\Performance\Insight\Insight;

/**
 * Runs prepared statements and emits the query event.
 */
final class PdoQueryRunner
{
    public function run(PDO $connection, string $sql, array $params): PDOStatement
    {
        $startedAt = hrtime(true);
        $successful = false;

        try {
            $stmt = $connection->prepare($sql);
            $stmt->execute($params);
            $successful = true;

            Factory::database('query.executed', [
                'query'  => $sql,
                'params' => $params,
            ]);
            return $stmt;
        } catch (PDOException $e) {
            throw DatabaseException::QueryError("Query execution failed: " . $e->getMessage());
        } finally {
            $durationMs = (hrtime(true) - $startedAt) / 1_000_000;
            Insight::current()?->recordQuery($durationMs, $successful);
        }
    }
}