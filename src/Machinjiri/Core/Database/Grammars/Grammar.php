<?php

namespace Mlangeni\Machinjiri\Core\Database\Grammars;

use InvalidArgumentException;

abstract class Grammar
{
    protected string $tablePrefix = '';

    public function __construct(string $tablePrefix = '')
    {
        $this->tablePrefix = $tablePrefix;
    }

    public function setTablePrefix(string $prefix): void
    {
        $this->tablePrefix = $prefix;
    }

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    abstract public function wrapTable(string $table): string;

    abstract public function wrapColumn(string $column): string;

    abstract public function compileAutoIncrement(): string;

    abstract public function compileColumnType(string $type, array $parameters = []): string;

    /**
     * Compile a column definition into a full SQL fragment.
     *
     * @param string      $name         Column name (will be wrapped).
     * @param string      $type         Column type (validated by compileColumnType in subclasses).
     * @param bool        $nullable     Whether the column allows NULL.
     * @param mixed       $default      Scalar default, or null for none.
     * @param bool        $autoIncrement Append the driver's auto-increment modifier.
     * @param string|null $comment      Column comment (driver may ignore).
     */
    public function compileColumn(
        string $name,
        string $type,
        bool $nullable = true,
        mixed $default = null,
        bool $autoIncrement = false,
        ?string $comment = null
    ): string {
        $sql = $this->wrapColumn($name) . ' ' . $type;

        if ($autoIncrement) {
            $modifier = $this->compileAutoIncrement();
            if ($modifier !== '') {
                $sql .= ' ' . $modifier;
            }
        }

        $sql .= $nullable ? ' NULL' : ' NOT NULL';

        if ($default !== null) {
            $sql .= ' DEFAULT ' . $this->compileDefault($default);
        }

        if ($comment !== null && $this->supportsColumnComments()) {
            $sql .= ' COMMENT ' . $this->quoteString($comment);
        }

        return $sql;
    }

    protected function compileDefault(mixed $default): string
    {
        if ($default instanceof RawExpression) {
            return $default->value;
        }
        if (is_bool($default)) {
            return $default ? '1' : '0';
        }
        if (is_int($default) || is_float($default)) {
            return (string) $default;
        }
        if (is_string($default)) {
            return $this->quoteString($default);
        }
        if ($default === null) {
            return 'NULL';
        }
        throw new InvalidArgumentException('Unsupported default value type: ' . get_debug_type($default));
    }

    protected function quoteString(string $value): string
    {
        return "'" . str_replace(["\\", "'"], ["\\\\", "''"], $value) . "'";
    }

    protected function supportsColumnComments(): bool
    {
        return false;
    }

    /**
     * Compile a CREATE TABLE statement.
     *
     * @param array $columns Map of columnName => column definition (raw SQL fragment
     *                       produced by compileColumn), or a list of raw constraint
     *                       clauses keyed numerically.
     */
    public function compileCreateTable(
        string $table,
        array $columns,
        array $options = [],
        bool $ifNotExists = true
    ): string {
        $definitions = [];

        foreach ($columns as $name => $definition) {
            if (is_string($name)) {
                // Definition is a complete fragment (type + constraints) built by
                // compileColumn() or a driver-specific builder.
                $definitions[] = $this->wrapColumn($name) . ' ' . $definition;
            } else {
                // Numeric key => raw table-level clause (PRIMARY KEY, FOREIGN KEY, etc.)
                if (!is_string($definition)) {
                    throw new InvalidArgumentException(
                        'Table-level constraint clauses must be strings'
                    );
                }
                $definitions[] = $definition;
            }
        }

        $columnSql = implode(', ', $definitions);
        $exists    = $ifNotExists ? 'IF NOT EXISTS ' : '';

        return "CREATE TABLE {$exists}{$this->wrapTable($table)} ({$columnSql})";
    }

    /**
     * Compile ALTER TABLE actions.
     *
     * @param array<string,string> $addedColumns    name => type fragment
     * @param array<string,string> $modifiedColumns name => type fragment
     * @param array<int,string>    $droppedColumns  list of names
     */
    public function compileAlterTable(
        string $table,
        array $addedColumns = [],
        array $modifiedColumns = [],
        array $droppedColumns = [],
        bool $ifExists = false
    ): string {
        $actions = [];

        foreach ($addedColumns as $name => $definition) {
            $actions[] = "ADD COLUMN {$this->wrapColumn($name)} {$definition}";
        }

        foreach ($modifiedColumns as $name => $definition) {
            $actions[] = $this->compileModifyColumn($name, $definition);
        }

        foreach ($droppedColumns as $name) {
            $actions[] = "DROP COLUMN " . ($ifExists ? 'IF EXISTS ' : '') . $this->wrapColumn($name);
        }

        if (empty($actions)) {
            throw new InvalidArgumentException('No ALTER TABLE actions provided');
        }

        $exists = $ifExists ? ' IF EXISTS' : '';
        return "ALTER TABLE{$exists} {$this->wrapTable($table)} " . implode(', ', $actions);
    }

    /**
     * Compile the driver-specific "modify column" fragment.
     */
    abstract protected function compileModifyColumn(string $name, string $definition): string;

    public function compileDropTable(string $table, bool $ifExists = false): string
    {
        $exists = $ifExists ? 'IF EXISTS ' : '';
        return "DROP TABLE {$exists}{$this->wrapTable($table)}";
    }

    public function compileTruncateTable(
        string $table,
        bool $cascade = false,
        bool $restartIdentity = false
    ): string {
        // Flags are ignored by default (MySQL/SQLite). Drivers that support them override.
        return "TRUNCATE TABLE {$this->wrapTable($table)}";
    }

    public function compileRenameTable(string $from, string $to): string
    {
        return "ALTER TABLE {$this->wrapTable($from)} RENAME TO {$this->wrapTable($to)}";
    }

    public function compileRenameColumn(string $table, string $from, string $to): string
    {
        return "ALTER TABLE {$this->wrapTable($table)} RENAME COLUMN "
            . "{$this->wrapColumn($from)} TO {$this->wrapColumn($to)}";
    }

    public function compileAddIndex(
        string $table,
        string $indexName,
        array $columns,
        bool $unique = false
    ): string {
        $cols = implode(', ', array_map([$this, 'wrapColumn'], $columns));
        $kw   = $unique ? 'UNIQUE INDEX' : 'INDEX';
        return "CREATE {$kw} {$this->wrapColumn($indexName)} ON {$this->wrapTable($table)} ({$cols})";
    }

    public function compileDropIndex(string $table, string $indexName): string
    {
        return "DROP INDEX {$this->wrapColumn($indexName)}";
    }
}