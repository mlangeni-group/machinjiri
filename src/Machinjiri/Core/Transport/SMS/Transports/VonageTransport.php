<?php

namespace Mlangeni\Machinjiri\Core\Transport\SMS\Transports;

use Mlangeni\Machinjiri\Core\Container;
use Mlangeni\Machinjiri\Core\Exceptions\SMSException;
use Mlangeni\Machinjiri\Core\Http\HttpClient;
use Mlangeni\Machinjiri\Core\Transport\SMS\Circuit\CircuitBreaker;
use Mlangeni\Machinjiri\Core\Transport\SMS\Idempotency\IdempotencyStore;
use Mlangeni\Machinjiri\Core\Transport\SMS\Message;
use Mlangeni\Machinjiri\Core\Transport\SMS\RateLimit\RateLimiter;
use Mlangeni\Machinjiri\Core\Transport\SMS\Response;
use Mlangeni\Machinjiri\Core\Transport\SMS\Retry\RetryPolicy;

class VonageTransport extends AbstractHttpTransport
{
    public function __construct(
        Container $app,
        RetryPolicy $retryPolicy,
        CircuitBreaker $circuitBreaker,
        IdempotencyStore $idempotencyStore,
        ?RateLimiter $rateLimiter = null,
        ?HttpClient $httpClient = null
    ) {
        parent::__construct($app, $retryPolicy, $circuitBreaker, $idempotencyStore, $rateLimiter, $httpClient);

        foreach (['api_key', 'api_secret', 'from'] as $key) {
            if (empty($this->config[$key])) {
                throw SMSException::configError("Missing vonage config: {$key}");
            }
        }
    }

    public function getName(): string
    {
        return 'vonage';
    }

    protected function defaultApiBase(): string
    {
        return 'https://rest.nexmo.com';
    }

    protected function doSend(Message $message): Response
    {
        $payload = [
            'api_key' => $this->config['api_key'],
            'api_secret' => $this->config['api_secret'],
            'from' => $message->getFrom() ?? $this->config['from'],
            'to' => $message->getTo(),
            'text' => $message->getText(),
        ];

        if ($message->wantsDeliveryReceipt()) {
            $payload['status-report-req'] = '1';
        }

        [$httpCode, $raw, $isJson] = $this->decodeResponse(
            $this->httpClient->post('/sms/json', $payload)
        );
        $providerMessage = $raw['messages'][0] ?? [];
        $providerStatus = (string) ($providerMessage['status'] ?? '');
        $messageId = $providerMessage['message-id'] ?? null;
        $success = $httpCode >= 200 && $httpCode < 300
            && $isJson
            && $providerStatus === '0';

        return new Response(
            $success,
            $success && is_string($messageId) ? $messageId : null,
            $success ? null : (string) (
                $providerMessage['error-text'] ?? "Vonage returned HTTP {$httpCode}."
            ),
            $raw
        );
    }
}
