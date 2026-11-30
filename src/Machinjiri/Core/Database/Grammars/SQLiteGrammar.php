<?php

namespace Mlangeni\Machinjiri\Core\Database\Grammars;

use InvalidArgumentException;

class SQLiteGrammar extends Grammar
{
    use WrapsIdentifiers;

    protected function identifierSeparator(): string
    {
        return '.';
    }

    protected function quoteIdentifier(string $segment): string
    {
        return '"' . str_replace('"', '""', $segment) . '"';
    }

    public function wrapTable(string $table): string
    {
        // SQLite has no cross-schema semantics; treat the prefix as part of the name.
        return $this->wrapIdentifier($this->tablePrefix . $table);
    }

    public function wrapColumn(string $column): string
    {
        return $this->wrapIdentifier($column);
    }

    public function compileAutoIncrement(): string
    {
        return 'AUTOINCREMENT';
    }

    public function compileColumnType(string $type, array $parameters = []): string
    {
        $type = strtoupper($type);

        return match ($type) {
            'INTEGER', 'INT', 'BIGINT', 'SMALLINT', 'TINYINT' => 'INTEGER',
            'BOOLEAN', 'BOOL' => 'INTEGER',
            'STRING'         => $this->compileStringType($parameters),
            'TEXT'           => 'TEXT',
            'FLOAT', 'DOUBLE', 'REAL', 'DECIMAL' => 'REAL',
            'DATE'           => 'TEXT',
            'TIME'           => 'TEXT',
            'DATETIME', 'TIMESTAMP' => 'TEXT',
            'JSON'           => 'TEXT',
            'UUID'           => 'TEXT',
            'BINARY'         => 'BLOB',
            default => throw new InvalidArgumentException(
                "Unsupported SQLite column type: {$type}"
            )
        };
    }

    public function compileTruncateTable(
        string $table,
        bool $cascade = false,
        bool $restartIdentity = false
    ): string {
        if ($cascade || $restartIdentity) {
            throw new InvalidArgumentException(
                'SQLite does not support CASCADE or RESTART IDENTITY on TRUNCATE'
            );
        }
        return "DELETE FROM {$this->wrapTable($table)}";
    }

    protected function compileModifyColumn(string $name, string $definition): string
    {
        // SQLite cannot modify columns in place. Callers must rebuild the table.
        throw new \RuntimeException(
            'SQLite does not support ALTER COLUMN; use table rebuild strategy'
        );
    }

    protected function compileStringType(array $parameters): string
    {
        $length = $parameters[0] ?? 255;
        if (is_string($length) && preg_match('/^[1-9][0-9]*$/', $length)) {
            $length = (int) $length;
        }
        if (!is_int($length) || $length < 1 || $length > 10485760) {
            throw new InvalidArgumentException('Invalid SQLite string length');
        }
        return "VARCHAR({$length})";
    }

    public function compileCreateTable(
        string $table,
        array $columns,
        array $options = [],
        bool $ifNotExists = true
    ): string {
        // SQLite silently ignores most CREATE TABLE options. Reject unknown keys
        // so callers don't assume a feature was applied.
        $allowed = ['without_rowid', 'strict', 'temporary'];
        foreach ($options as $key => $value) {
            $key = strtolower((string) $key);
            if (!in_array($key, $allowed, true)) {
                throw new InvalidArgumentException(
                    "Unsupported SQLite table option: {$key}"
                );
            }
        }

        $sql = parent::compileCreateTable($table, $columns, [], $ifNotExists);

        $suffix = [];
        if (!empty($options['without_rowid'])) {
            $suffix[] = 'WITHOUT ROWID';
        }
        if (!empty($options['strict'])) {
            $suffix[] = 'STRICT';
        }
        return $sql . ($suffix ? ' ' . implode(', ', $suffix) : '');
    }
}