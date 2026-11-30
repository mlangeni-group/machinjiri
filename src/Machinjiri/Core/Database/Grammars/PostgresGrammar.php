<?php

namespace Mlangeni\Machinjiri\Core\Database\Grammars;

use InvalidArgumentException;

class PostgresGrammar extends Grammar
{
    use WrapsIdentifiers;

    protected function quoteIdentifier(string $segment): string
    {
        return '"' . str_replace('"', '""', $segment) . '"';
    }

    public function wrapTable(string $table): string
    {
        return $this->wrapIdentifier($this->tablePrefix . $table);
    }

    public function wrapColumn(string $column): string
    {
        return $this->wrapIdentifier($column);
    }

    public function compileAutoIncrement(): string
    {
        // PostgreSQL uses SERIAL / IDENTITY / sequences, handled at the column
        // type level by the migration builder, not as a suffix.
        return '';
    }

    public function compileColumnType(string $type, array $parameters = []): string
    {
        $type = strtoupper($type);

        return match ($type) {
            'INTEGER', 'INT' => 'INTEGER',
            'BIGINT'         => 'BIGINT',
            'SMALLINT', 'TINYINT' => 'SMALLINT',
            'BOOLEAN', 'BOOL'=> 'BOOLEAN',
            'STRING'         => $this->compileStringType($parameters),
            'TEXT'           => 'TEXT',
            'FLOAT'          => $this->compileFloatType($parameters),
            'DOUBLE'         => 'DOUBLE PRECISION',
            'DECIMAL'        => $this->compileDecimalType($parameters),
            'DATE'           => 'DATE',
            'TIME'           => 'TIME',
            'DATETIME',
            'TIMESTAMP'      => 'TIMESTAMP',
            'JSON'           => 'JSONB',
            'UUID'           => 'UUID',
            'BINARY'         => 'BYTEA',
            default => throw new InvalidArgumentException(
                "Unsupported PostgreSQL column type: {$type}"
            )
        };
    }

    public function compileTruncateTable(
        string $table,
        bool $cascade = false,
        bool $restartIdentity = false
    ): string {
        $sql = "TRUNCATE TABLE {$this->wrapTable($table)}";
        if ($restartIdentity) {
            $sql .= ' RESTART IDENTITY';
        }
        if ($cascade) {
            $sql .= ' CASCADE';
        }
        return $sql;
    }

    protected function compileModifyColumn(string $name, string $definition): string
    {
        return "ALTER COLUMN {$this->wrapColumn($name)} TYPE {$definition}";
    }

    public function compileDropIndex(string $table, string $indexName): string
    {
        // PostgreSQL indexes are schema-scoped, not table-scoped.
        return "DROP INDEX {$this->wrapColumn($indexName)}";
    }

    protected function compileStringType(array $parameters): string
    {
        $length = $this->validateLength($parameters[0] ?? 255, 'string', 10485760);
        return "VARCHAR({$length})";
    }

    protected function compileFloatType(array $parameters): string
    {
        if (empty($parameters)) {
            return 'REAL';
        }
        if (count($parameters) === 1) {
            return 'REAL';
        }
        [$precision, $scale] = $this->validatePrecisionScale($parameters);
        return "NUMERIC({$precision},{$scale})";
    }

    protected function compileDecimalType(array $parameters): string
    {
        if (!empty($parameters)) {
            [$precision, $scale] = $this->validatePrecisionScale($parameters);
            return "NUMERIC({$precision},{$scale})";
        }
        return 'NUMERIC';
    }

    private function validateLength(mixed $length, string $columnType, int $max): int
    {
        if (is_string($length) && preg_match('/^[1-9][0-9]*$/', $length)) {
            $length = (int) $length;
        }
        if (!is_int($length) || $length < 1 || $length > $max) {
            throw new InvalidArgumentException("Invalid PostgreSQL {$columnType} length");
        }
        return $length;
    }

    private function validatePrecisionScale(array $parameters): array
    {
        if (count($parameters) === 1 && is_string($parameters[0]) && str_contains($parameters[0], ',')) {
            $parameters = array_map('trim', explode(',', $parameters[0], 2));
        }
        if (count($parameters) !== 2) {
            throw new InvalidArgumentException(
                'PostgreSQL NUMERIC types require precision and scale'
            );
        }

        $precision = $this->validateUnsignedInteger($parameters[0], 'precision');
        $scale     = $this->validateUnsignedInteger($parameters[1], 'scale');

        if ($precision < 1 || $precision > 1000) {
            throw new InvalidArgumentException('Invalid PostgreSQL precision');
        }
        if ($scale > $precision) {
            throw new InvalidArgumentException('Invalid PostgreSQL scale');
        }
        return [$precision, $scale];
    }

    private function validateUnsignedInteger(mixed $value, string $name): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/', trim($value))) {
            return (int) trim($value);
        }
        throw new InvalidArgumentException("Invalid PostgreSQL {$name}");
    }

    public function compileCreateTable(
        string $table,
        array $columns,
        array $options = [],
        bool $ifNotExists = true
    ): string {
        $sql = parent::compileCreateTable($table, $columns, $options, $ifNotExists);

        if (empty($options)) {
            return $sql;
        }

        $extras = [];
        foreach ($options as $key => $value) {
            $key = strtolower((string) $key);
            $extras[] = match ($key) {
                'tablespace'         => 'TABLESPACE ' . $this->validateSimpleIdentifier($value, 'tablespace'),
                'storage_parameters' => $this->compileStorageParameters($value),
                'unlogged'           => ((bool) $value) ? 'UNLOGGED ' : '',
                // Silently drop MySQL-only options that do not apply here — but
                // only for the well-known ones. Unknown keys raise.
                'engine', 'charset', 'collate', 'row_format', 'comment' => '',
                default => throw new InvalidArgumentException(
                    "Unsupported PostgreSQL table option: {$key}"
                ),
            };
        }

        $extras = array_filter($extras, fn ($s) => $s !== '');
        return $sql . ($extras ? ' ' . implode(' ', $extras) : '');
    }

    private function compileStorageParameters(mixed $value): string
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException('storage_parameters must be an array');
        }
        $pairs = [];
        foreach ($value as $k => $v) {
            $k = $this->validateSimpleIdentifier($k, 'storage parameter');
            if (is_bool($v)) {
                $pairs[] = $k . '=' . ($v ? 'true' : 'false');
            } elseif (is_int($v) || is_float($v)) {
                $pairs[] = $k . '=' . $v;
            } elseif (is_string($v) && preg_match('/^[A-Za-z0-9_]+$/', $v)) {
                $pairs[] = $k . '=' . $v;
            } else {
                throw new InvalidArgumentException('Invalid storage parameter value');
            }
        }
        return 'WITH (' . implode(', ', $pairs) . ')';
    }

    private function validateSimpleIdentifier(mixed $value, string $name): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value)) {
            throw new InvalidArgumentException("Invalid PostgreSQL {$name}");
        }
        return $value;
    }
}