<?php

namespace Mlangeni\Machinjiri\Core\Authentication;

use Mlangeni\Machinjiri\Core\Http\HttpRequest;
use Mlangeni\Machinjiri\Core\Http\HttpResponse;
use Mlangeni\Machinjiri\Core\Authentication\Session;
use Mlangeni\Machinjiri\Core\Authentication\Cookie;
use Mlangeni\Machinjiri\Core\Database\Builders\QueryBuilder;
use Mlangeni\Machinjiri\Core\Http\HttpClient;
use Mlangeni\Machinjiri\Core\Artisans\Logging\Logger;
use \InvalidArgumentException;
use \LogicException;
use \RuntimeException;

class OAuth
{
    // Constants for configuration
    private const OAUTH_STATE_KEY = 'oauth_state';
    private const OAUTH_VERIFIER_KEY = 'oauth_code_verifier';
    private const OAUTH_TOKEN_KEY = 'oauth_token';
    private const TOKEN_LENGTH = 16;

    private string $clientId;
    private string $clientSecret;
    private string $redirectUri;
    private string $authorizationEndpoint;
    private string $tokenEndpoint;
    private ?string $revocationEndpoint;
    private array $scopes;
    private ?string $state = null;
    private Session $session;
    private Cookie $cookie;
    private ?HttpClient $httpClient = null;
    private ?Logger $logger = null;

    public function __construct(
        string $clientId,
        string $clientSecret,
        string $redirectUri,
        string $authorizationEndpoint,
        string $tokenEndpoint,
        array $scopes = [],
        ?Session $session = null,
        ?Cookie $cookie = null,
        ?HttpClient $httpClient = null,
        ?Logger $logger = null,
        ?string $revocationEndpoint = null
    ) {
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->redirectUri = $redirectUri;
        $this->authorizationEndpoint = $authorizationEndpoint;
        $this->tokenEndpoint = $tokenEndpoint;
        $this->revocationEndpoint = $revocationEndpoint;
        $this->scopes = $scopes;
        $this->session = $session ?? new Session();
        $this->cookie = $cookie ?? new Cookie();
        $this->httpClient = $httpClient;
        $this->logger = $logger;
    }

    /**
     * @deprecated OAuth tokens must be persisted through a user-scoped encrypted store.
     */
    public function setQueryBuilder(QueryBuilder $queryBuilder): void
    {
        throw new LogicException(
            'OAuth token persistence through QueryBuilder is unsupported; use a user-scoped encrypted token store.'
        );
    }

    public function setHttpClient(HttpClient $httpClient): void
    {
        $this->httpClient = $httpClient;
    }

    public function setLogger(Logger $logger): void
    {
        $this->logger = $logger;
    }

    public function setState(string $state): void
    {
        if ($state === '') {
            throw new InvalidArgumentException('OAuth state cannot be empty.');
        }

        $this->state = $state;
    }

    public function getAuthorizationUrl(): string
    {
        $state = $this->state ?? bin2hex(random_bytes(self::TOKEN_LENGTH));
        $this->state = null;
        $verifier = $this->base64UrlEncode(random_bytes(32));
        $challenge = $this->base64UrlEncode(hash('sha256', $verifier, true));

        $this->session->set(self::OAUTH_STATE_KEY, $state);
        $this->session->set(self::OAUTH_VERIFIER_KEY, $verifier);
        $this->log(Logger::DEBUG, 'OAuth authorization URL generated');

        $query = http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', $this->scopes),
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);

        $separator = str_contains($this->authorizationEndpoint, '?') ? '&' : '?';
        return $this->authorizationEndpoint . $separator . $query;
    }

    public function handleAuthorizationRedirect(HttpResponse $response): HttpResponse
    {
        return $response->redirect($this->getAuthorizationUrl());
    }

    public function getAccessToken(string $code, ?string $state = null): array
    {
        if ($code === '') {
            throw new InvalidArgumentException('Authorization code cannot be empty.');
        }
        $verifier = $this->consumeAuthorizationState($state);

        $data = [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
            'grant_type' => 'authorization_code',
            'code_verifier' => $verifier,
        ];

        $response = $this->httpRequest($this->tokenEndpoint, $data);

        if (!$response) {
            $this->log(Logger::ERROR, 'Failed to get access token from endpoint');
            throw new RuntimeException('Failed to retrieve access token from OAuth provider');
        }

        $tokenData = $this->parseJsonResponse($response);
        $this->validateTokenResponse($tokenData);
        $tokenData = $this->withExpiryMetadata($tokenData);
        
        $this->session->set(self::OAUTH_TOKEN_KEY, $tokenData);
        $this->log(Logger::INFO, 'OAuth token successfully stored in session');

        return $tokenData;
    }

    public function handleCallback(HttpRequest $request): array
    {
        $code = $request->getQueryParam('code');
        $state = $request->getQueryParam('state');
        $error = $request->getQueryParam('error');

        if ($error !== null && $error !== '') {
            if (!is_string($error)) {
                throw new RuntimeException('Invalid OAuth error response.');
            }
            $this->consumeAuthorizationState(is_string($state) ? $state : null);
            $this->log(Logger::WARNING, 'OAuth provider returned an authorization error');
            throw new RuntimeException('OAuth provider returned an authorization error.');
        }

        if (!is_string($code) || $code === '') {
            $this->log(Logger::ERROR, 'Authorization code not provided in callback');
            throw new RuntimeException('Authorization code not found in callback');
        }

        return $this->getAccessToken($code, is_string($state) ? $state : null);
    }

    public function isAuthenticated(): bool
    {
        return $this->getStoredToken() !== null;
    }

    public function getStoredToken(): ?array
    {
        $token = $this->session->get(self::OAUTH_TOKEN_KEY);
        
        if (!is_array($token)
            || !isset($token['access_token'])
            || !is_string($token['access_token'])
            || $token['access_token'] === '') {
            return null;
        }
        
        // Check if token is expired
        if ($this->isTokenExpired($token)) {
            $this->log(Logger::WARNING, 'Stored OAuth token has expired');
            return null;
        }
        
        return $token;
    }

    public function getAccessTokenValue(): ?string
    {
        $token = $this->getStoredToken();
        return $token['access_token'] ?? null;
    }

    public function logout(): void
    {
        $token = $this->session->get(self::OAUTH_TOKEN_KEY);
        if (is_array($token)) {
            $tokenToRevoke = $token['refresh_token'] ?? $token['access_token'] ?? null;
            if (is_string($tokenToRevoke) && $tokenToRevoke !== '') {
                $this->revokeToken($tokenToRevoke);
            }
        }

        $this->session->forget(self::OAUTH_STATE_KEY);
        $this->session->forget(self::OAUTH_VERIFIER_KEY);
        $this->session->forget(self::OAUTH_TOKEN_KEY);
        $this->cookie->delete('oauth_token');
        $this->log(Logger::INFO, 'OAuth user logged out');
    }

    public function setRevocationEndpoint(?string $revocationEndpoint): void
    {
        $this->revocationEndpoint = $revocationEndpoint;
    }

    public function revokeToken(?string $token = null): bool
    {
        try {
            $tokenToRevoke = $token ?? $this->getAccessTokenValue();
            
            if (!$tokenToRevoke) {
                $this->log(Logger::WARNING, 'No token available to revoke');
                return false;
            }
            if ($this->revocationEndpoint === null || $this->revocationEndpoint === '') {
                $this->log(Logger::WARNING, 'No OAuth revocation endpoint is configured');
                return false;
            }

            $data = [
                'token' => $tokenToRevoke,
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret
            ];

            $this->httpRequest($this->revocationEndpoint, $data, 'POST');
            $this->log(Logger::INFO, 'Token revocation request sent');
            
            return true;
        } catch (\Exception $e) {
            $this->log(Logger::WARNING, 'Failed to revoke token: {message}', ['message' => $e->getMessage()]);
            return false;
        }
    }

    public function getUser(string $userInfoEndpoint): ?array
    {
        $token = $this->getStoredToken();
        
        if (!$token || !isset($token['access_token'])) {
            $this->log(Logger::WARNING, 'Cannot fetch user info - no valid token available');
            return null;
        }

        $response = $this->httpRequest($userInfoEndpoint, [], 'GET', [
            'Authorization: Bearer ' . $token['access_token']
        ]);

        $userInfo = $this->parseJsonResponse($response);
        $this->log(Logger::DEBUG, 'User info retrieved successfully');

        return $userInfo;
    }

    private function httpRequest(string $url, array $data, string $method = 'POST', ?array $headers = null): string
    {
        try {
            $client = $this->httpClient ?? new HttpClient();
            
            // Set headers if provided
            if ($headers) {
                $client->setHeaders($headers);
            }

            $response = match(strtoupper($method)) {
                'GET' => $client->get($url),
                'POST' => $client->post($url, $data, false),
                'PUT' => $client->put($url, $data, false),
                default => throw new InvalidArgumentException('Unsupported OAuth HTTP method.')
            };

            if (isset($response['error']) && $response['error']) {
                $this->log(Logger::ERROR, 'OAuth HTTP request failed');
                throw new RuntimeException('OAuth HTTP request failed.');
            }

            $statusCode = $response['http_code'] ?? null;
            $body = $response['data'] ?? null;
            if (!is_numeric($statusCode) || !is_string($body)) {
                throw new RuntimeException('OAuth HTTP client returned an invalid response.');
            }

            if ((int) $statusCode >= 400) {
                $this->log(Logger::ERROR, 'OAuth HTTP request returned an error status', [
                    'status_code' => (int) $statusCode,
                ]);
                throw new RuntimeException('OAuth HTTP request failed with status ' . (int) $statusCode . '.');
            }

            return $body;
        } catch (\Exception $e) {
            $this->log(Logger::ERROR, 'OAuth HTTP request failed');
            throw $e;
        }
    }

    public function refreshToken(): ?array
    {
        $storedToken = $this->session->get(self::OAUTH_TOKEN_KEY);
        
        if (!is_array($storedToken) || !isset($storedToken['refresh_token'])
            || !is_string($storedToken['refresh_token']) || $storedToken['refresh_token'] === '') {
            $this->log(Logger::WARNING, 'No refresh token available');
            return null;
        }

        $data = [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $storedToken['refresh_token'],
            'grant_type' => 'refresh_token'
        ];

        try {
            $response = $this->httpRequest($this->tokenEndpoint, $data);
            $tokenData = $this->parseJsonResponse($response);
            $this->validateTokenResponse($tokenData);
            if (!isset($tokenData['refresh_token'])) {
                $tokenData['refresh_token'] = $storedToken['refresh_token'];
            }
            $tokenData = $this->withExpiryMetadata($tokenData);
            
            $this->session->set(self::OAUTH_TOKEN_KEY, $tokenData);
            $this->log(Logger::INFO, 'OAuth token refreshed successfully');

            return $tokenData;
        } catch (\Exception $e) {
            $this->log(Logger::ERROR, 'Failed to refresh token: {message}', ['message' => $e->getMessage()]);
            throw $e;
        }
    }

    private function isTokenExpired(array $token): bool
    {
        if (isset($token['expires_at'])) {
            $expiryTime = is_numeric($token['expires_at'])
                ? (int) $token['expires_at']
                : strtotime((string) $token['expires_at']);
        } elseif (isset($token['issued_at'], $token['expires_in'])
            && is_numeric($token['issued_at']) && is_numeric($token['expires_in'])) {
            $expiryTime = (int) $token['issued_at'] + (int) $token['expires_in'];
        } elseif (isset($token['expires_in'])) {
            return true;
        } else {
            return false;
        }

        return $expiryTime === false || $expiryTime <= time() + 30;
    }

    private function parseJsonResponse(string $response): array
    {
        try {
            $decoded = json_decode($response, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->log(Logger::ERROR, 'Invalid JSON response from OAuth provider');
            throw new RuntimeException('Invalid JSON response from OAuth provider.', 0, $e);
        }

        if (!$decoded instanceof \stdClass) {
            throw new RuntimeException('OAuth provider response is not a valid JSON object');
        }

        return get_object_vars($decoded);
    }

    private function validateTokenResponse(array $tokenData): void
    {
        if (!isset($tokenData['access_token']) || !is_string($tokenData['access_token'])
            || $tokenData['access_token'] === '') {
            throw new RuntimeException('Access token missing from OAuth provider response');
        }

        if (isset($tokenData['expires_in'])
            && (!is_numeric($tokenData['expires_in']) || (int) $tokenData['expires_in'] <= 0)) {
            throw new RuntimeException('OAuth provider returned an invalid token expiry.');
        }

        if (!empty($this->scopes) && isset($tokenData['scope'])) {
            $grantedScopes = is_array($tokenData['scope'])
                ? $tokenData['scope']
                : explode(' ', (string) $tokenData['scope']);
            $requestedScopes = $this->scopes;
            
            $missingScopes = array_diff($requestedScopes, $grantedScopes);
            if (!empty($missingScopes)) {
                $this->log(Logger::WARNING, 'Not all requested scopes were granted. Missing: {scopes}', 
                    ['scopes' => implode(', ', $missingScopes)]);
            }
        }
    }

    private function consumeAuthorizationState(?string $state): string
    {
        $storedState = $this->session->get(self::OAUTH_STATE_KEY);
        $verifier = $this->session->get(self::OAUTH_VERIFIER_KEY);

        $this->session->forget(self::OAUTH_STATE_KEY);
        $this->session->forget(self::OAUTH_VERIFIER_KEY);

        if (!is_string($storedState) || $storedState === '') {
            $this->log(Logger::WARNING, 'No stored OAuth state found in session');
            throw new InvalidArgumentException('OAuth state not found in session.');
        }
        if ($state === null || !hash_equals($storedState, $state)) {
            $this->log(Logger::WARNING, 'OAuth state validation failed');
            throw new InvalidArgumentException('OAuth state validation failed.');
        }
        if (!is_string($verifier) || $verifier === '') {
            throw new InvalidArgumentException('OAuth PKCE verifier not found in session.');
        }

        return $verifier;
    }

    private function withExpiryMetadata(array $tokenData): array
    {
        $issuedAt = time();
        $tokenData['issued_at'] = $issuedAt;

        if (isset($tokenData['expires_in'])) {
            $tokenData['expires_in'] = (int) $tokenData['expires_in'];
            $tokenData['expires_at'] = $issuedAt + $tokenData['expires_in'];
        } else {
            unset($tokenData['expires_at']);
        }

        return $tokenData;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger) {
            $this->logger->log($level, $message, $context);
        }
    }
}