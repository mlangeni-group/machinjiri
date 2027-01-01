<?php

namespace Mlangeni\Machinjiri\Core\Authentication\UserProviders;

use Mlangeni\Machinjiri\Core\Authentication\Authenticatable;
use Mlangeni\Machinjiri\Core\Artisans\Base\AbstractModel;
use Mlangeni\Machinjiri\Core\Authentication\ThirdParty\ThirdPartyAuth;
use Mlangeni\Machinjiri\Core\Exceptions\AuthenticationException;
use Mlangeni\Machinjiri\Core\Artisans\Logging\Logger;
use Mlangeni\Machinjiri\Core\Artisans\Events\EventListener;
use InvalidArgumentException;
use LogicException;

class OAuthUserProvider implements UserProvider, CredentialAuthenticator
{
    protected ThirdPartyAuth $thirdPartyAuth;
    protected string $modelClass;
    protected Logger $logger;
    protected EventListener $events;

    public function __construct(
        ThirdPartyAuth $thirdPartyAuth,
        string $modelClass,
        Logger $logger,
        EventListener $events
    ) {
        if (!class_exists($modelClass) || !is_a($modelClass, Authenticatable::class, true)) {
            throw new InvalidArgumentException('The configured OAuth user model must implement Authenticatable.');
        }

        $this->thirdPartyAuth = $thirdPartyAuth;
        $this->modelClass = $modelClass;
        $this->logger = $logger;
        $this->events = $events;
    }

    public function retrieveById($id): ?Authenticatable
    {
        // Use ThirdPartyAuth to get the user from the local database
        $userData = $this->thirdPartyAuth->findUserById((int) $id);
        if (!$userData) {
            return null;
        }
        return $this->hydrateModel($userData, true);
    }

    /**
     * Retrieve a user by OAuth credentials.
     * Expected $credentials keys: 'provider' and 'access_token' (or 'token').
     */
    public function retrieveByCredentials(array $credentials): ?Authenticatable
    {
        $provider = $credentials['provider'] ?? null;
        $accessToken = $credentials['access_token'] ?? $credentials['token'] ?? null;

        if (!is_string($provider) || trim($provider) === ''
            || !is_string($accessToken) || trim($accessToken) === '') {
            $this->logger->warning('OAuth credentials missing provider or access token');
            return null;
        }

        try {
            $userData = $this->thirdPartyAuth->authenticateWithToken($provider, $accessToken);
            if (!$userData) {
                $this->events->trigger('auth.oauth.failed', ['provider' => $provider]);
                return null;
            }

            $user = $this->hydrateModel($userData, array_key_exists('id', $userData));
            $this->events->trigger('auth.oauth.retrieved', ['user' => $user, 'provider' => $provider]);
            return $user;
        } catch (AuthenticationException $e) {
            $this->logger->error('OAuth retrieval failed: {message}', ['message' => $e->getMessage()]);
            return null;
        }
    }

    public function authenticateCredentials(array $credentials): ?Authenticatable
    {
        return $this->retrieveByCredentials($credentials);
    }

    /**
     * Retrieve by remember token – not supported for OAuth.
     * Delegate to a database provider if needed.
     */
    public function retrieveByRememberToken(string $token): ?Authenticatable
    {
        // OAuth does not use remember tokens; return null.
        // Could be extended to check a local 'remember_token' column.
        return null;
    }

    /**
     * Update remember token – not supported for OAuth.
     * If needed, you could update the local user model.
     */
    public function updateRememberToken(Authenticatable $user, string $token): void
    {
        throw new LogicException('OAuth remember tokens require a persistent local user provider.');
    }

    protected function hydrateModel(array $data, bool $persisted = false): Authenticatable
    {
        $modelClass = $this->modelClass;
        $model = $persisted && is_subclass_of($modelClass, AbstractModel::class)
            ? $modelClass::hydrate($data)
            : new $modelClass($data);

        if (!$model instanceof Authenticatable) {
            throw new AuthenticationException('The configured OAuth user model must implement Authenticatable.');
        }

        return $model;
    }
}