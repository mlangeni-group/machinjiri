<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Tests\Unit;

use LogicException;
use Mlangeni\Machinjiri\Core\Artisans\Caching\CacheManager;
use Mlangeni\Machinjiri\Core\Artisans\Events\EventListener;
use Mlangeni\Machinjiri\Core\Artisans\Logging\Logger;
use Mlangeni\Machinjiri\Core\Authentication\Authenticatable;
use Mlangeni\Machinjiri\Core\Authentication\Cookie;
use Mlangeni\Machinjiri\Core\Authentication\Guards\SessionGuard;
use Mlangeni\Machinjiri\Core\Authentication\Models\LdapModel;
use Mlangeni\Machinjiri\Core\Authentication\Models\User;
use Mlangeni\Machinjiri\Core\Authentication\OAuth;
use Mlangeni\Machinjiri\Core\Authentication\Session;
use Mlangeni\Machinjiri\Core\Authentication\ThirdParty\ThirdPartyAuth;
use Mlangeni\Machinjiri\Core\Authentication\UserProviders\CredentialAuthenticator;
use Mlangeni\Machinjiri\Core\Authentication\UserProviders\OAuthUserProvider;
use Mlangeni\Machinjiri\Core\Authentication\UserProviders\UserProvider;
use Mlangeni\Machinjiri\Core\Http\HttpClient;
use Mlangeni\Machinjiri\Core\Security\Hashing\Hasher;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class AuthenticationModelsTest extends TestCase
{
    public function testUserMassAssignmentDoesNotAcceptCredentialsOrAuthorizationFields(): void
    {
        $user = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $user->fill([
            'name' => 'Ada',
            'email' => 'ada@example.test',
            'password' => 'untrusted',
            'role' => 'admin',
            'permissions' => ['users.delete'],
            'remember_token' => 'untrusted',
        ]);

        self::assertSame('Ada', $user->getAttribute('name'));
        self::assertNull($user->getAuthIdentifier());
        self::assertNull($user->getAttribute('password'));
        self::assertNull($user->getAttribute('role'));
        self::assertNull($user->getAttribute('permissions'));
        self::assertNull($user->getAttribute('remember_token'));
    }

    public function testUserPasswordAndPermissionSettersRemainExplicitAndStrict(): void
    {
        $user = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $user->setAuthPassword('password-hash');
        $user->setPermissions([1, 'users.read']);

        self::assertSame('password-hash', $user->getAuthPassword());
        self::assertTrue($user->hasPermission('users.read'));
        self::assertFalse($user->hasPermission('1'));
    }

    public function testLdapModelFailsClearlyWhenNoEntryWasAssigned(): void
    {
        $user = (new ReflectionClass(LdapModel::class))->newInstanceWithoutConstructor();

        $this->expectException(LogicException::class);
        $user->getAuthIdentifier();
    }

    public function testLdapModelStoresSyncedValuesAsNamedAttributes(): void
    {
        $user = (new ReflectionClass(LdapModel::class))->newInstanceWithoutConstructor();
        $user->setSyncedAttributes(['email' => 'ada@example.test']);

        self::assertSame('ada@example.test', $user->getAttribute('email'));
    }

    public function testAuthorizationUrlUsesPkceAndConsumesStateOnMismatch(): void
    {
        $session = new InMemorySession();
        $oauth = $this->oauth($session);

        $query = [];
        parse_str((string) parse_url($oauth->getAuthorizationUrl(), PHP_URL_QUERY), $query);

        self::assertSame('S256', $query['code_challenge_method']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $query['code_challenge']);
        self::assertSame($query['state'], $session->get('oauth_state'));
        self::assertNotSame('', $session->get('oauth_code_verifier'));

        try {
            $oauth->getAccessToken('authorization-code', 'wrong-state');
            self::fail('Mismatched state should be rejected.');
        } catch (\InvalidArgumentException) {
            self::assertNull($session->get('oauth_state'));
            self::assertNull($session->get('oauth_code_verifier'));
        }
    }

    public function testTokenExchangeSendsPkceVerifierAndRecordsExpiry(): void
    {
        $session = new InMemorySession();
        $client = $this->getMockBuilder(HttpClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['post'])
            ->getMock();
        $oauth = $this->oauth($session, $client);

        parse_str((string) parse_url($oauth->getAuthorizationUrl(), PHP_URL_QUERY), $query);
        $verifier = $session->get('oauth_code_verifier');
        $client->expects(self::once())
            ->method('post')
            ->with(
                'https://provider.example.test/token',
                self::callback(static fn (array $data): bool => $data['code_verifier'] === $verifier),
                false
            )
            ->willReturn([
                'http_code' => 200,
                'data' => '{"access_token":"access-token","expires_in":3600}',
            ]);

        $token = $oauth->getAccessToken('authorization-code', $query['state']);

        self::assertGreaterThan(time(), $token['expires_at']);
        self::assertSame(3600, $token['expires_in']);
        self::assertSame($token, $session->get('oauth_token'));
    }

    public function testTokenExpiryRejectsExpiryWithoutIssueTimeAndMalformedDates(): void
    {
        $oauth = $this->oauth(new InMemorySession());
        $isExpired = new ReflectionMethod(OAuth::class, 'isTokenExpired');

        self::assertTrue($isExpired->invoke($oauth, ['expires_in' => 3600]));
        self::assertTrue($isExpired->invoke($oauth, ['expires_at' => 'not-a-date']));
        self::assertFalse($isExpired->invoke($oauth, ['expires_at' => time() + 300]));
    }

    public function testRevocationUsesTheConfiguredRevocationEndpoint(): void
    {
        $session = new InMemorySession();
        $client = $this->getMockBuilder(HttpClient::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['post'])
            ->getMock();
        $client->expects(self::once())
            ->method('post')
            ->with(
                'https://provider.example.test/revoke',
                self::callback(static fn (array $data): bool => $data['token'] === 'refresh-token'),
                false
            )
            ->willReturn(['http_code' => 200, 'data' => '']);

        $oauth = $this->oauth($session, $client, 'https://provider.example.test/revoke');

        self::assertTrue($oauth->revokeToken('refresh-token'));
    }

    public function testSessionGuardUsesTheConfiguredCredentialAuthenticator(): void
    {
        $user = new TestAuthenticatableUser();
        $provider = new TestCredentialProvider($user);
        $hasher = (new ReflectionClass(Hasher::class))->newInstanceWithoutConstructor();

        $guard = new SessionGuard(
            $this->getMockBuilder(Session::class)->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder(Cookie::class)->disableOriginalConstructor()->getMock(),
            $provider,
            $hasher,
            $this->createMock(EventListener::class),
            $this->createMock(Logger::class),
            $this->createMock(CacheManager::class)
        );

        self::assertTrue($guard->validate(['username' => 'ada', 'password' => 'valid']));
        self::assertSame($user, $guard->user());
        self::assertSame(1, $provider->authenticationCalls);
        self::assertSame(0, $provider->retrievalCalls);
    }

    public function testOAuthUserProviderUsesTokenAuthenticationWithSessionGuard(): void
    {
        $thirdPartyAuth = $this->getMockBuilder(ThirdPartyAuth::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authenticateWithToken'])
            ->getMock();
        $thirdPartyAuth->expects(self::once())
            ->method('authenticateWithToken')
            ->with('github', 'access-token')
            ->willReturn(null);

        $provider = new OAuthUserProvider(
            $thirdPartyAuth,
            User::class,
            $this->createMock(Logger::class),
            $this->createMock(EventListener::class)
        );

        self::assertNull($provider->authenticateCredentials([
            'provider' => 'github',
            'access_token' => 'access-token',
        ]));
    }

    private function oauth(
        InMemorySession $session,
        ?HttpClient $httpClient = null,
        ?string $revocationEndpoint = null
    ): OAuth
    {
        $cookie = $this->getMockBuilder(Cookie::class)
            ->disableOriginalConstructor()
            ->getMock();

        return new OAuth(
            'client-id',
            'client-secret',
            'https://app.example.test/callback',
            'https://provider.example.test/authorize?existing=1',
            'https://provider.example.test/token',
            ['profile'],
            $session,
            $cookie,
            $httpClient,
            null,
            $revocationEndpoint
        );
    }
}

final class InMemorySession extends Session
{
    private array $values = [];

    public function __construct()
    {
    }

    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function forget(string $key): void
    {
        unset($this->values[$key]);
    }
}

final class TestAuthenticatableUser implements Authenticatable
{
    public function getAuthIdentifier(): mixed { return 'user-1'; }
    public function getAuthPassword(): string { return ''; }
    public function getRememberToken(): string { return ''; }
    public function setRememberToken(string $token): void {}
    public function getRememberTokenName(): string { return 'remember_token'; }
    public function getAuthIdentifierName(): string { return 'id'; }
    public function hasRole(string $role): bool { return false; }
    public function hasPermission(string $permission): bool { return false; }
}

final class TestCredentialProvider implements UserProvider, CredentialAuthenticator
{
    public int $authenticationCalls = 0;
    public int $retrievalCalls = 0;

    public function __construct(private Authenticatable $user)
    {
    }

    public function retrieveById($id): ?Authenticatable
    {
        return null;
    }

    public function retrieveByCredentials(array $credentials): ?Authenticatable
    {
        $this->retrievalCalls++;
        return null;
    }

    public function authenticateCredentials(array $credentials): ?Authenticatable
    {
        $this->authenticationCalls++;
        return ($credentials['password'] ?? null) === 'valid' ? $this->user : null;
    }

    public function retrieveByRememberToken(string $token): ?Authenticatable
    {
        return null;
    }

    public function updateRememberToken(Authenticatable $user, string $token): void
    {
    }
}
