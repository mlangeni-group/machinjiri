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

class TwilioTransport extends AbstractHttpTransport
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

        foreach (['account_sid', 'auth_token'] as $key) {
            if (empty($this->config[$key])) {
                throw SMSException::configError("Missing twilio config: {$key}");
            }
        }
        if (empty($this->config['from']) && empty($this->config['messaging_service_sid'])) {
            throw SMSException::configError(
                'Twilio requires either a from number or a messaging_service_sid.'
            );
        }

        $this->httpClient->setBasicAuth($this->config['account_sid'], $this->config['auth_token']);
    }

    public function getName(): string
    {
        return 'twilio';
    }

    protected function defaultApiBase(): string
    {
        return 'https://api.twilio.com';
    }

    protected function doSend(Message $message): Response
    {
        $endpoint = '/2010-04-01/Accounts/' . rawurlencode($this->config['account_sid']) . '/Messages.json';
        $serviceSid = $this->config['messaging_service_sid'] ?? null;
        $sender = $message->getFrom() ?? ($this->config['from'] ?? null);
        $payload = [
            'To' => $message->getTo(),
            'Body' => $message->getText(),
        ];

        if ($serviceSid !== null && $serviceSid !== '') {
            $payload['MessagingServiceSid'] = $serviceSid;
        } else {
            $payload['From'] = $sender;
        }

        [$httpCode, $raw, $isJson] = $this->decodeResponse(
            $this->httpClient->post($endpoint, $payload, false)
        );
        $messageId = $raw['sid'] ?? null;
        $success = $httpCode >= 200 && $httpCode < 300
            && $isJson
            && is_string($messageId)
            && $messageId !== ''
            && !isset($raw['code']);

        return new Response(
            $success,
            $success ? $messageId : null,
            $success ? null : (string) ($raw['message'] ?? "Twilio returned HTTP {$httpCode}."),
            $raw
        );
    }
}
