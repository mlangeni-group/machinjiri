<?php

namespace Mlangeni\Machinjiri\Core\Database\Grammars;

use InvalidArgumentException;

trait WrapsIdentifiers
{
    abstract protected function quoteIdentifier(string $segment): string;

    protected function identifierSeparator(): string
    {
        return '.';
    }

    protected function maxIdentifierSegments(): int
    {
        return 2;
    }

    protected function wrapIdentifier(string $identifier): string
    {
        if ($identifier === '') {
            throw new InvalidArgumentException('Database identifiers cannot be empty');
        }

        $segments = explode($this->identifierSeparator(), $identifier);

        if (count($segments) > $this->maxIdentifierSegments()) {
            throw new InvalidArgumentException(
                sprintf(
                    'Identifier "%s" has too many segments (max %d)',
                    $identifier,
                    $this->maxIdentifierSegments()
                )
            );
        }

        foreach ($segments as &$segment) {
            $segment = trim($segment);
            if ($segment === '' || preg_match('/[\x00-\x1F\x7F]/', $segment)) {
                throw new InvalidArgumentException('Invalid database identifier');
            }
            $segment = $this->quoteIdentifier($segment);
        }

        return implode($this->identifierSeparator(), $segments);
    }
}