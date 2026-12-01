<?php

namespace Mlangeni\Machinjiri\Core\Transport\SMS\Transports;

use Mlangeni\Machinjiri\Core\Container;
use Mlangeni\Machinjiri\Core\Http\HttpClient;
use Mlangeni\Machinjiri\Core\Transport\SMS\AbstractTransport;
use Mlangeni\Machinjiri\Core\Transport\SMS\Circuit\CircuitBreaker;
use Mlangeni\Machinjiri\Core\Transport\SMS\Idempotency\IdempotencyStore;
use Mlangeni\Machinjiri\Core\Transport\SMS\Message;
use Mlangeni\Machinjiri\Core\Transport\SMS\RateLimit\RateLimiter;
use Mlangeni\Machinjiri\Core\Transport\SMS\Response;
use Mlangeni\Machinjiri\Core\Transport\SMS\Retry\RetryPolicy;

abstract class AbstractHttpTransport extends AbstractTransport
{
    protected array $config;
    protected HttpClient $httpClient;

    public function __construct(
        Container $app,
        RetryPolicy $retryPolicy,
        CircuitBreaker $circuitBreaker,
        IdempotencyStore $idempotencyStore,
        ?RateLimiter $rateLimiter = null,
        ?HttpClient $httpClient = null
    ) {
        parent::__construct($app, $retryPolicy, $circuitBreaker, $idempotencyStore, $rateLimiter);

        $this->config = $app->configurations['sms']['transports'][$this->getName()] ?? [];
        $this->httpClient = $httpClient ?? new HttpClient(
            $this->config['api_base'] ?? $this->defaultApiBase()
        );
    }

    abstract protected function defaultApiBase(): string;

    /**
     * @return array{0: int, 1: array, 2: bool}
     */
    protected function decodeResponse(array $result): array
    {
        $httpCode = (int) ($result['http_code'] ?? 0);
        $body = $result['data'] ?? '';
        $decoded = json_decode($body, true);
        $isJson = is_array($decoded);
        $raw = $isJson ? $decoded : ['body' => $body];
        $raw['_http_code'] = $httpCode;

        return [$httpCode, $raw, $isJson];
    }

    protected function isRetryableFailure(Response $response): bool
    {
        $status = (int) ($response->getRaw()['_http_code'] ?? 0);
        return $status === 429 || $status >= 500;
    }

    protected function isRetryableException(\Throwable $e): bool
    {
        return false;
    }

    abstract protected function doSend(Message $message): Response;
}
