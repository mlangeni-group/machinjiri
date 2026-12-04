<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Contracts;

interface SessionStoreInterface
{
    public function load(string $sessionKey): array;

    public function save(string $sessionKey, array $record, int $ttlSeconds): void;
}
