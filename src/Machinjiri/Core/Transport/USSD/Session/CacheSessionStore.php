<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Session;

use Mlangeni\Machinjiri\Core\Artisans\Caching\CacheManager;
use Mlangeni\Machinjiri\Core\Exceptions\USSDException;
use Mlangeni\Machinjiri\Core\Transport\USSD\Contracts\SessionStoreInterface;

class CacheSessionStore implements SessionStoreInterface
{
    public function __construct(
        private CacheManager $cache,
        private string $keyPrefix = 'ussd:session:'
    ) {
        if ($keyPrefix === '') {
            throw USSDException::configError('USSD session cache key prefix must not be empty.');
        }
    }

    public function load(string $sessionKey): array
    {
        $record = $this->cache->get($this->cacheKey($sessionKey), []);
        if (!is_array($record)) {
            throw USSDException::storageError('Stored session data is invalid.');
        }

        return $record;
    }

    public function save(string $sessionKey, array $record, int $ttlSeconds): void
    {
        if ($ttlSeconds < 1) {
            throw USSDException::configError('USSD session TTL must be a positive integer.');
        }

        if (!$this->cache->set($this->cacheKey($sessionKey), $record, $ttlSeconds)) {
            throw USSDException::storageError('Could not persist the USSD session.');
        }
    }

    private function cacheKey(string $sessionKey): string
    {
        return $this->keyPrefix . hash('sha256', $sessionKey);
    }
}
