<?php

namespace Mlangeni\Machinjiri\Core\Authentication\UserProviders;

use Mlangeni\Machinjiri\Core\Artisans\Caching\CacheManager;
use Mlangeni\Machinjiri\Core\Artisans\Events\EventListener;
use Mlangeni\Machinjiri\Core\Artisans\Logging\Logger;
use Mlangeni\Machinjiri\Core\Authentication\Authenticatable;
use Mlangeni\Machinjiri\Core\Authentication\Models\LdapModel;
use Mlangeni\Machinjiri\Core\Components\LDAP\Entry;
use Mlangeni\Machinjiri\Core\Components\LDAP\Manager as LdapManager;
use Mlangeni\Machinjiri\Core\Exceptions\LdapException;
use InvalidArgumentException;
use LogicException;

class LdapUserProvider implements UserProvider, CredentialAuthenticator
{
    protected LdapManager $ldap;
    protected string $modelClass;
    protected array $syncAttributes;
    protected string $usernameAttribute = 'uid';
    protected array $searchFields = ['uid', 'mail'];
    protected Logger $logger;
    protected EventListener $events;
    protected CacheManager $cache;
    protected int $cacheTtl = 300;

    public function __construct(
        LdapManager $ldap,
        string $modelClass,
        array $syncAttributes,
        array $config = []
    ) {
        if (!class_exists($modelClass) || !is_a($modelClass, Authenticatable::class, true)) {
            throw new InvalidArgumentException('The configured LDAP user model must implement Authenticatable.');
        }

        $this->ldap = $ldap;
        $this->modelClass = $modelClass;
        $this->syncAttributes = $syncAttributes;
        $this->usernameAttribute = $config['username_attribute'] ?? 'uid';
        $this->searchFields = $config['search_fields'] ?? ['uid', 'mail'];
        $this->cacheTtl = $config['cache_ttl'] ?? 300;
        $this->logger = resolve(Logger::class);
        $this->events = resolve(EventListener::class);
        $this->cache = resolve(CacheManager::class);
    }

    public function retrieveById($id): ?Authenticatable
    {
        return null;
    }

    public function retrieveByCredentials(array $credentials): ?Authenticatable
    {
        return $this->resolveUser($credentials, false);
    }

    public function authenticateCredentials(array $credentials): ?Authenticatable
    {
        return $this->resolveUser($credentials, true);
    }

    public function retrieveByRememberToken(string $token): ?Authenticatable
    {
        return null;
    }

    public function updateRememberToken(Authenticatable $user, string $token): void
    {
        throw new LogicException('LDAP remember tokens require a persistent local user provider.');
    }

    private function resolveUser(array $credentials, bool $authenticate): ?Authenticatable
    {
        $username = $credentials['username'] ?? ($credentials['email'] ?? $credentials['mail'] ?? null);
        if (!is_string($username) || trim($username) === '') {
            return null;
        }

        $this->events->trigger('ldap.user.retrieving', ['username' => $username]);
        $entry = $this->findEntry($username);
        if ($entry === null) {
            $this->logger->info('LDAP user not found', ['username' => $username]);
            $this->events->trigger('ldap.user.notfound', ['username' => $username]);
            return null;
        }

        if ($authenticate) {
            $password = $credentials['password'] ?? null;
            if (!is_string($password) || $password === '') {
                return null;
            }

            try {
                if ($entry->getDn() === '' || !$this->ldap->connection()->bind($entry->getDn(), $password)) {
                    $this->events->trigger('ldap.user.authentication_failed', ['username' => $username]);
                    return null;
                }
            } catch (LdapException $e) {
                $this->logger->warning('LDAP bind failed', ['error' => $e->getMessage()]);
                $this->events->trigger('ldap.user.authentication_failed', ['username' => $username]);
                return null;
            }
        }

        $syncToDatabase = ($credentials['sync'] ?? false) === true;
        $user = $this->syncLocalUser($entry, $syncToDatabase);
        if (method_exists($user, 'setLdapEntry')) {
            $user->setLdapEntry($entry, $this->usernameAttribute);
        }

        $this->events->trigger('ldap.user.retrieved', ['user' => $user]);
        return $user;
    }

    private function findEntry(string $username): ?Entry
    {
        $cacheKey = 'ldap:user:' . md5($username);
        $cachedEntry = $this->cache->get($cacheKey);
        if ($cachedEntry instanceof Entry) {
            $this->logger->debug('LDAP user cache hit', ['username' => $username]);
            return $cachedEntry;
        }

        $attributes = array_values($this->syncAttributes);
        $attributes[] = $this->usernameAttribute;
        $attributes[] = 'dn';
        foreach ($this->searchFields as $field) {
            if (is_string($field) && $field !== '') {
                $attributes[] = $field;
            }
        }
        $attributes = array_values(array_unique($attributes));

        foreach ($this->searchFields as $field) {
            if (!is_string($field) || $field === '') {
                continue;
            }

            $entry = $this->ldap->query()
                ->where($field, '=', $username)
                ->select($attributes)
                ->first();

            if ($entry instanceof Entry) {
                $this->cache->set($cacheKey, $entry, $this->cacheTtl);
                return $entry;
            }
        }

        return null;
    }

    protected function syncLocalUser(Entry $entry, bool $syncToDatabase = false): Authenticatable
    {
        $modelClass = $this->modelClass;
        $username = $entry->getAttribute($this->usernameAttribute);
        if (!is_string($username) || $username === '') {
            throw new LdapException("Username attribute '{$this->usernameAttribute}' not found.");
        }

        $attributes = [];
        foreach ($this->syncAttributes as $localAttr => $ldapAttr) {
            $attributes[$localAttr] = $entry->getAttribute($ldapAttr);
        }
        $attributes['username'] = $username;

        if (!$syncToDatabase) {
            $localUser = new LdapModel();
            $localUser->setSyncedAttributes($attributes);
            return $localUser;
        }

        $local = $modelClass::where('username', $username)->first();
        if ($local) {
            $local->fill($attributes);
            $local->save();
        } else {
            $local = new $modelClass($attributes);
            $local->save();
        }

        if (!$local instanceof Authenticatable) {
            throw new LdapException('The configured LDAP user model must implement Authenticatable.');
        }

        return $local;
    }
}
