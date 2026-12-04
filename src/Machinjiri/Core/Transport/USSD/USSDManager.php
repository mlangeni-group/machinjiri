<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD;

use Mlangeni\Machinjiri\Core\Exceptions\USSDException;
use Mlangeni\Machinjiri\Core\Transport\USSD\Builder\ScreenBuilder;
use Mlangeni\Machinjiri\Core\Transport\USSD\Contracts\TransportInterface;
use Mlangeni\Machinjiri\Core\Transport\USSD\Transports\AirtelMalawiTransport;
use Mlangeni\Machinjiri\Core\Transport\USSD\Transports\AfricasTalkingTransport;
use Mlangeni\Machinjiri\Core\Transport\USSD\Transports\TNMMalawiTransport;
use Mlangeni\Machinjiri\Core\Artisans\Caching\CacheManager;
use Mlangeni\Machinjiri\Core\Artisans\Logging\Logger;
use Mlangeni\Machinjiri\Core\Transport\USSD\Contracts\SessionStoreInterface;
use Mlangeni\Machinjiri\Core\Transport\USSD\Session\CacheSessionStore;
use Mlangeni\Machinjiri\Core\Transport\USSD\Session\UssdSession;

class USSDManager
{
    /** @var array<string, TransportInterface> */
    private array $transports = [];

    public function __construct(
        iterable $transports = [],
        private ?string $defaultTransport = null,
        private array $transportConfigs = [],
        private ?SessionStoreInterface $sessionStore = null,
        private ?Logger $logger = null,
        private int $sessionTtl = 900,
        private string $errorMessage = 'Sorry, we could not process your request. Please try again later.'
    ) {
        if ($sessionTtl < 1 || trim($errorMessage) === '') {
            throw USSDException::configError('USSD session TTL and failure message must be valid.');
        }

        foreach ($transports as $name => $transport) {
            $this->addTransport($transport, is_string($name) ? $name : null);
        }
    }

    public static function fromConfig(
        array $config,
        ?CacheManager $cacheManager = null,
        ?Logger $logger = null
    ): self
    {
        $globalAuth = $config['callback_auth'] ?? [];
        if (!is_array($globalAuth)) {
            throw USSDException::configError('USSD callback authentication must be an array.');
        }

        $configuredTransports = $config['transports'] ?? [];
        if (!is_array($configuredTransports)) {
            throw USSDException::configError('USSD transports configuration must be an array.');
        }

        $transports = [];
        $transportConfigs = [];
        foreach ($configuredTransports as $name => $transportConfig) {
            if (!is_array($transportConfig)) {
                throw USSDException::configError("Configuration for USSD transport {$name} must be an array.");
            }

            $localAuth = $transportConfig['callback_auth'] ?? [];
            if (!is_array($localAuth)) {
                throw USSDException::configError("Callback authentication configuration for {$name} must be an array.");
            }
            $transportConfig['callback_auth'] = array_replace_recursive($globalAuth, $localAuth);
            if (isset($transportConfig['callback_auth']['timestamp_tolerance_seconds'])) {
                $tolerance = filter_var(
                    $transportConfig['callback_auth']['timestamp_tolerance_seconds'],
                    FILTER_VALIDATE_INT
                );
                if ($tolerance === false || $tolerance < 1) {
                    throw USSDException::configError("Callback timestamp tolerance must be positive for {$name}.");
                }
                $transportConfig['callback_auth']['timestamp_tolerance_seconds'] = $tolerance;
            }
            foreach (['max_input_bytes', 'max_response_bytes', 'max_response_units', 'max_options'] as $limit) {
                if (array_key_exists($limit, $transportConfig) && ($transportConfig[$limit] === null || $transportConfig[$limit] === '')) {
                    $transportConfig[$limit] = null;
                } elseif (array_key_exists($limit, $transportConfig)) {
                    $value = filter_var($transportConfig[$limit], FILTER_VALIDATE_INT);
                    if ($value === false || $value < 1) {
                        throw USSDException::configError("{$limit} must be a positive integer for {$name}.");
                    }
                    $transportConfig[$limit] = $value;
                }
            }
            if (isset($transportConfig['request_fields']) && !is_array($transportConfig['request_fields'])) {
                throw USSDException::configError("request_fields must be an array for {$name}.");
            }
            foreach ($transportConfig['request_fields'] ?? [] as $field => $source) {
                if (!in_array($field, ['sessionId', 'serviceCode', 'phoneNumber', 'text'], true) || !is_string($source) || $source === '') {
                    throw USSDException::configError("Invalid request_fields mapping for {$name}.");
                }
            }
            if (isset($transportConfig['service_codes']) && !is_array($transportConfig['service_codes'])) {
                throw USSDException::configError("service_codes must be an array for {$name}.");
            }
            foreach ($transportConfig['service_codes'] ?? [] as $serviceCode) {
                if (!is_string($serviceCode) || trim($serviceCode) === '') {
                    throw USSDException::configError("service_codes entries must be non-empty strings for {$name}.");
                }
            }
            if (isset($transportConfig['phone_prefix']) && !is_string($transportConfig['phone_prefix'])) {
                throw USSDException::configError("phone_prefix must be a string for {$name}.");
            }
            if (isset($transportConfig['phone_prefix']) && $transportConfig['phone_prefix'] === '') {
                throw USSDException::configError("phone_prefix must not be empty for {$name}.");
            }
            if (array_key_exists('deduplicate_retries', $transportConfig) && !is_bool($transportConfig['deduplicate_retries'])) {
                throw USSDException::configError("deduplicate_retries must be a boolean for {$name}.");
            }
            if (isset($transportConfig['input_delimiter']) && (
                !is_string($transportConfig['input_delimiter']) || $transportConfig['input_delimiter'] === ''
            )) {
                throw USSDException::configError("input_delimiter must be a non-empty string for {$name}.");
            }
            foreach (['response_continue_prefix', 'response_end_prefix'] as $prefix) {
                if (isset($transportConfig[$prefix]) && !is_string($transportConfig[$prefix])) {
                    throw USSDException::configError("{$prefix} must be a string for {$name}.");
                }
            }
            if (isset($transportConfig['response_encoding'])) {
                if (!is_string($transportConfig['response_encoding'])) {
                    throw USSDException::configError("response_encoding must be a string for {$name}.");
                }
                $encoding = strtolower($transportConfig['response_encoding']);
                if (!in_array($encoding, ['utf-8', 'gsm-7'], true)) {
                    throw USSDException::configError("Unsupported response_encoding for {$name}: {$encoding}");
                }
                $transportConfig['response_encoding'] = $encoding;
            }

            $driver = strtolower((string) ($transportConfig['driver'] ?? $name));
            $transports[$name] = match ($driver) {
                'africastalking' => new AfricasTalkingTransport($transportConfig),
                'airtel_malawi' => new AirtelMalawiTransport($transportConfig),
                'tnm_malawi' => new TNMMalawiTransport($transportConfig),
                default => throw USSDException::configError("Unsupported USSD transport driver: {$driver}"),
            };
            $transportConfigs[$name] = $transportConfig;
        }

        $default = $config['default'] ?? null;
        if ($default !== null && !is_string($default)) {
            throw USSDException::configError('The default USSD transport must be a string.');
        }

        $sessionConfig = $config['sessions'] ?? [];
        if (!is_array($sessionConfig)) {
            throw USSDException::configError('USSD session configuration must be an array.');
        }
        $ttl = filter_var($sessionConfig['ttl_seconds'] ?? 900, FILTER_VALIDATE_INT);
        if ($ttl === false || $ttl < 1) {
            throw USSDException::configError('The USSD session TTL must be a positive integer.');
        }

        $errorMessage = $config['error_message'] ?? 'Sorry, we could not process your request. Please try again later.';
        if (!is_string($errorMessage) || trim($errorMessage) === '') {
            throw USSDException::configError('The USSD error message must be a non-empty string.');
        }

        $safeErrorResponse = Response::endSession($errorMessage);
        foreach ($transports as $transport) {
            $transport->formatResponse($safeErrorResponse);
        }

        $sessionStore = $cacheManager === null
            ? null
            : new CacheSessionStore(
                $cacheManager,
                (string) ($sessionConfig['cache_key_prefix'] ?? 'ussd:session:')
            );

        return new self($transports, $default, $transportConfigs, $sessionStore, $logger, (int) $ttl, $errorMessage);
    }

    public function addTransport(TransportInterface $transport, ?string $name = null): void
    {
        $this->transports[$name ?? $transport->getName()] = $transport;
    }

    public function screen(?string $transport = null): ScreenBuilder
    {
        $name = $transport ?? $this->defaultTransport;
        if ($name !== null) {
            $this->getTransport($name);
        }
        $maxOptions = $name === null ? null : ($this->transportConfigs[$name]['max_options'] ?? null);
        return new ScreenBuilder($maxOptions);
    }

    public function parseRequest(array $payload, ?string $transport = null, array $context = []): Request
    {
        $name = $transport ?? $this->defaultTransport;
        try {
            return $this->getTransport($name)->parseRequest($payload, $context);
        } catch (USSDException $exception) {
            $this->logger?->warning('USSD callback rejected', [
                'transport' => $name,
                'category' => $exception->getCategory(),
            ]);
            throw $exception;
        }
    }

    public function formatResponse(Response $response, ?string $transport = null): string
    {
        return $this->getTransport($transport)->formatResponse($response);
    }

    public function handle(Request $request, callable $flow, ?string $transport = null): Response
    {
        if ($this->sessionStore === null) {
            throw USSDException::configError('USSD session storage is not configured.');
        }

        $driver = $transport ?? $this->defaultTransport;
        if ($driver === null) {
            throw USSDException::configError('A default USSD transport must be configured or specified.');
        }
        $activeTransport = $this->getTransport($driver);
        $startedAt = hrtime(true);

        $sessionKey = hash(
            'sha256',
            $driver . "\0" . $request->getSessionId() . "\0" . $request->getPhoneNumber()
        );
        $record = $this->sessionStore->load($sessionKey);
        $inputHash = hash('sha256', $request->getServiceCode() . "\0" . $request->getText());
        $deduplicateRetries = $this->transportConfigs[$driver]['deduplicate_retries'] ?? true;
        if ($deduplicateRetries && ($record['last_input_hash'] ?? null) === $inputHash) {
            $cached = $this->restoreResponse($record['last_response'] ?? null);
            if ($cached !== null) {
                $activeTransport->formatResponse($cached);
                $this->logger?->info('Duplicate USSD input replayed', [
                    'transport' => $driver,
                    'session_id_hash' => $sessionKey,
                    'duration_ms' => (hrtime(true) - $startedAt) / 1_000_000,
                ]);
                return $cached;
            }
        }

        $session = new UssdSession(is_array($record['state'] ?? null) ? $record['state'] : []);
        try {
            $response = $flow($request, $session);
            if (!$response instanceof Response) {
                throw USSDException::validationError('A USSD flow must return a USSD response.');
            }
            $activeTransport->formatResponse($response);
        } catch (\Throwable $exception) {
            $this->logger?->error('USSD flow failed', [
                'transport' => $driver,
                'session_id_hash' => $sessionKey,
                'exception' => $exception::class,
            ]);
            $response = Response::endSession($this->errorMessage);
            $activeTransport->formatResponse($response);
            $session->clear();
        }

        $this->sessionStore->save($sessionKey, [
            'state' => $response->shouldContinue() ? $session->all() : [],
            'last_input_hash' => $inputHash,
            'last_response' => [
                'continue' => $response->shouldContinue(),
                'text' => $response->getText(),
            ],
        ], $this->sessionTtl);

        $this->logger?->info('USSD callback completed', [
            'transport' => $driver,
            'session_id_hash' => $sessionKey,
            'continue' => $response->shouldContinue(),
            'response_bytes' => strlen($response->getText()),
            'duration_ms' => (hrtime(true) - $startedAt) / 1_000_000,
        ]);

        return $response;
    }

    private function getTransport(?string $transport): TransportInterface
    {
        $name = $transport ?? $this->defaultTransport;
        if ($name === null || !isset($this->transports[$name])) {
            throw USSDException::configError(
                $name === null
                    ? 'A default USSD transport must be configured or specified.'
                    : "USSD transport is not registered: {$name}"
            );
        }

        return $this->transports[$name];
    }

    private function restoreResponse(mixed $value): ?Response
    {
        if (
            !is_array($value)
            || !isset($value['continue'], $value['text'])
            || !is_bool($value['continue'])
            || !is_string($value['text'])
            || trim($value['text']) === ''
        ) {
            return null;
        }

        return $value['continue']
            ? Response::continueSession($value['text'])
            : Response::endSession($value['text']);
    }
}
