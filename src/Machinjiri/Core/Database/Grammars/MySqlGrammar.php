<?php

namespace Mlangeni\Machinjiri\Core\Database\Grammars;

use InvalidArgumentException;

class MySqlGrammar extends Grammar
{
    use WrapsIdentifiers;

    protected function quoteIdentifier(string $segment): string
    {
        return '`' . str_replace('`', '``', $segment) . '`';
    }

    public function wrapTable(string $table): string
    {
        return $this->wrapIdentifier($this->tablePrefix . $table);
    }

    public function wrapColumn(string $column): string
    {
        return $this->wrapIdentifier($column);
    }

    protected function supportsColumnComments(): bool
    {
        return true;
    }

    public function compileAutoIncrement(): string
    {
        return 'AUTO_INCREMENT';
    }

    public function compileColumnType(string $type, array $parameters = []): string
    {
        $type = strtoupper($type);

        return match ($type) {
            'INTEGER', 'INT' => $this->compileIntegerType($parameters),
            'BIGINT'         => $this->compileBigIntType($parameters),
            'TINYINT'        => $this->compileTinyIntType($parameters),
            'SMALLINT'       => $this->compileSmallIntType($parameters),
            'BOOLEAN', 'BOOL'=> 'TINYINT(1)',
            'STRING'         => $this->compileStringType($parameters),
            'TEXT'           => 'TEXT',
            'FLOAT'          => $this->compileFloatType($parameters),
            'DOUBLE'         => 'DOUBLE',
            'DECIMAL'        => $this->compileDecimalType($parameters),
            'DATE'           => 'DATE',
            'TIME'           => 'TIME',
            'DATETIME'       => 'DATETIME',
            'TIMESTAMP'      => 'TIMESTAMP',
            'JSON'           => 'JSON',
            'UUID'           => 'CHAR(36)',
            'BINARY'         => 'BLOB',
            default => throw new InvalidArgumentException("Unsupported MySQL column type: {$type}")
        };
    }

    public function compileTruncateTable(
        string $table,
        bool $cascade = false,
        bool $restartIdentity = false
    ): string {
        if ($cascade || $restartIdentity) {
            // MySQL does not support CASCADE/IDENTITY semantics on TRUNCATE.
            // FK enforcement must be toggled at the session level by the caller.
            throw new InvalidArgumentException(
                'MySQL does not support CASCADE or RESTART IDENTITY on TRUNCATE'
            );
        }
        return "TRUNCATE TABLE {$this->wrapTable($table)}";
    }

    protected function compileModifyColumn(string $name, string $definition): string
    {
        return "MODIFY COLUMN {$this->wrapColumn($name)} {$definition}";
    }

    protected function compileIntegerType(array $parameters): string
    {
        $length = $this->validateLength($parameters[0] ?? 11, 'integer', 255);
        return $length === 11 ? 'INTEGER' : "INT({$length})";
    }

    protected function compileBigIntType(array $parameters): string
    {
        $length = $this->validateLength($parameters[0] ?? 20, 'big integer', 255);
        return $length === 20 ? 'BIGINT' : "BIGINT({$length})";
    }

    protected function compileSmallIntType(array $parameters): string
    {
        $length = $this->validateLength($parameters[0] ?? 6, 'small integer', 255);
        return $length === 6 ? 'SMALLINT' : "SMALLINT({$length})";
    }

    protected function compileTinyIntType(array $parameters): string
    {
        $length = $this->validateLength($parameters[0] ?? 1, 'tiny integer', 255);
        return "TINYINT({$length})";
    }

    protected function compileStringType(array $parameters): string
    {
        $length = $this->validateLength($parameters[0] ?? 255, 'string', 65535);
        return "VARCHAR({$length})";
    }

    protected function compileFloatType(array $parameters): string
    {
        // FLOAT(p,s) is deprecated since MySQL 8.0.17. Emit DOUBLE for explicit
        // precision/scale, or bare FLOAT otherwise.
        if (!empty($parameters)) {
            $this->validatePrecisionScale($parameters);
            return 'DOUBLE';
        }
        return 'FLOAT';
    }

    protected function compileDecimalType(array $parameters): string
    {
        if (!empty($parameters)) {
            [$precision, $scale] = $this->validatePrecisionScale($parameters);
            return "DECIMAL({$precision},{$scale})";
        }
        return 'DECIMAL(10,0)';
    }

    private function validateLength(mixed $length, string $columnType, int $max): int
    {
        if (is_string($length) && preg_match('/^[1-9][0-9]*$/', $length)) {
            $length = (int) $length;
        }

        if (!is_int($length) || $length < 1 || $length > $max) {
            throw new InvalidArgumentException("Invalid {$columnType} length");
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
                'MySQL FLOAT/DOUBLE/DECIMAL types require precision and scale'
            );
        }

        $precision = $this->validateUnsignedInteger($parameters[0], 'precision');
        $scale     = $this->validateUnsignedInteger($parameters[1], 'scale');

        if ($precision < 1 || $precision > 65) {
            throw new InvalidArgumentException('Invalid MySQL precision');
        }
        if ($scale > 30 || $scale > $precision) {
            throw new InvalidArgumentException('Invalid MySQL scale');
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
        throw new InvalidArgumentException("Invalid MySQL {$name}");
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

        $parts = [];
        foreach ($options as $key => $value) {
            $key = strtolower((string) $key);
            $parts[] = match ($key) {
                'engine'     => 'ENGINE=' . $this->validateEngine($value),
                'charset'    => 'DEFAULT CHARSET=' . $this->validateSimpleOptionValue($value, 'charset'),
                'collate'    => 'DEFAULT COLLATE=' . $this->validateSimpleOptionValue($value, 'collate'),
                'row_format' => 'ROW_FORMAT=' . $this->validateRowFormat($value),
                'comment'    => 'COMMENT=' . $this->quoteString($this->ensureString($value, 'comment')),
                'auto_increment' => 'AUTO_INCREMENT=' . $this->validateUnsignedInteger($value, 'auto_increment'),
                default => throw new InvalidArgumentException(
                    "Unsupported MySQL table option: {$key}"
                ),
            };
        }

        return $sql . ' ' . implode(' ', $parts);
    }

    private function validateEngine(mixed $value): string
    {
        $value = strtoupper($this->ensureString($value, 'engine'));
        $allowed = ['INNODB', 'MYISAM', 'MEMORY', 'CSV', 'ARCHIVE', 'BLACKHOLE'];
        if (!in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("Unsupported MySQL engine: {$value}");
        }
        return $value;
    }

    private function validateSimpleOptionValue(mixed $value, string $option): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_]+$/', $value)) {
            throw new InvalidArgumentException("Invalid MySQL {$option} option");
        }
        return $value;
    }

    private function validateRowFormat(mixed $value): string
    {
        $value = strtoupper($this->ensureString($value, 'row format'));
        $allowed = ['DEFAULT', 'DYNAMIC', 'FIXED', 'COMPRESSED', 'REDUNDANT', 'COMPACT'];
        if (!in_array($value, $allowed, true)) {
            throw new InvalidArgumentException('Invalid MySQL row format');
        }
        return $value;
    }

    private function ensureString(mixed $value, string $name): string
    {
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException("Invalid MySQL {$name}");
        }
        return $value;
    }
}