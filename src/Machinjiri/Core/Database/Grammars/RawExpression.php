<?php

namespace Mlangeni\Machinjiri\Core\Database\Grammars;

/**
 * Explicit wrapper for raw SQL fragments so compileDefault() can distinguish
 * "the string 'CURRENT_TIMESTAMP'" from "the SQL expression CURRENT_TIMESTAMP".
 */
final readonly class RawExpression
{
    public function __construct(public string $value) {}
}