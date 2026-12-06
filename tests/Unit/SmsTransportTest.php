<?php

namespace Mlangeni\Machinjiri\Tests\Unit;

use Mlangeni\Machinjiri\Core\Artisans\Caching\CacheManager;
use Mlangeni\Machinjiri\Core\Artisans\Events\EventListener;
use Mlangeni\Machinjiri\Core\Artisans\Logging\Logger;
use Mlangeni\Machinjiri\Core\Container;
use Mlangeni\Machinjiri\Core\Http\HttpClient;
use Mlangeni\Machinjiri\Core\Transport\SMS\Circuit\CircuitBreaker;
use Mlangeni\Machinjiri\Core\Transport\SMS\Factory\TransportRegistry;
use Mlangeni\Machinjiri\Core\Transport\SMS\Idempotency\IdempotencyStore;
use Mlangeni\Machinjiri\Core\Transport\SMS\Message;
use Mlangeni\Machinjiri\Core\Transport\SMS\Retry\RetryPolicy;
use Mlangeni\Machinjiri\Core\Transport\SMS\Transports\TwilioTransport;
use Mlangeni\Machinjiri\Core\Transport\SMS\Transports\VonageTransport;
use PHPUnit\Framework\TestCase;

class SmsTransportTest extends TestCase
{
    public function testRegistryCreatesTwilioAndVonageTransports(): void
    {
        $logger = $this->createMock(Logger::class);
        $events = $this->createMock(EventListener::class);
        $cache = $this->createMock(CacheManager::class);
        $cache->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $default
        );
        $cache->method('set')->willReturn(true);

        $container = $this->createMock(Container::class);
        $container->configurations = [
            'sms' => [
                'transports' => [
                    'twilio' => [
                        'account_sid' => 'AC123',
                        'auth_token' => 'token',
                        'from' => '+15551234567',
                    ],
                    'vonage' => [
                        'api_key' => 'key',
                        'api_secret' => 'secret',
                        'from' => 'Example',
                    ],
                ],
            ],
        ];
        $container->method('bound')->willReturn(false);
        $container->method('resolve')->willReturnCallback(
            static fn (string $service): mixed => match ($service) {
                Logger::class => $logger,
                EventListener::class => $events,
                CacheManager::class => $cache,
                default => throw new \LogicException("Unexpected service: {$service}"),
            }
        );

        $registry = new TransportRegistry($logger, $container);
        self::assertInstanceOf(TwilioTransport::class, $registry->make(['driver' => 'twilio']));
        self::assertInstanceOf(VonageTransport::class, $registry->make(['driver' => 'vonage']));
    }

    public function testTwilioSendsFormEncodedSmsAndReturnsTheMessageSid(): void
    {
        $client = $this->createMock(HttpClient::class);
        $client->expects(self::once())
            ->method('setBasicAuth')
            ->with('AC123', 'token')
            ->willReturnSelf();
        $client->expects(self::once())
            ->method('post')
            ->with(
                '/2010-04-01/Accounts/AC123/Messages.json',
                self::callback(static fn (array $payload): bool =>
                    $payload === [
                        'To' => '+265991234567',
                        'Body' => 'Hello',
                        'From' => '+15551234567',
                    ]
                ),
                false
            )
            ->willReturn(['data' => '{"sid":"SM123","status":"queued"}', 'http_code' => 201]);

        $transport = $this->makeTransport('twilio', [
            'account_sid' => 'AC123',
            'auth_token' => 'token',
            'from' => '+15551234567',
        ], $client);

        self::assertInstanceOf(TwilioTransport::class, $transport);
        $response = $transport->send(
            Message::builder()->to('+265 991 234 567')->text('Hello')->build()
        );

        self::assertTrue($response->isSuccess());
        self::assertSame('SM123', $response->getMessageId());
    }

    public function testTwilioCanSendUsingAMessagingService(): void
    {
        $client = $this->createMock(HttpClient::class);
        $client->method('setBasicAuth')->willReturnSelf();
        $client->expects(self::once())
            ->method('post')
            ->with(
                '/2010-04-01/Accounts/AC123/Messages.json',
                self::callback(static fn (array $payload): bool =>
                    ($payload['MessagingServiceSid'] ?? null) === 'MG123'
                    && !isset($payload['From'])
                ),
                false
            )
            ->willReturn(['data' => '{"sid":"SM456"}', 'http_code' => 201]);

        $transport = $this->makeTransport('twilio', [
            'account_sid' => 'AC123',
            'auth_token' => 'token',
            'messaging_service_sid' => 'MG123',
        ], $client);

        $response = $transport->send(
            Message::builder()->to('+265991234567')->text('Hello')->build()
        );

        self::assertTrue($response->isSuccess());
        self::assertSame('SM456', $response->getMessageId());
    }

    public function testVonageSendsMessageAndMapsProviderRejection(): void
    {
        $client = $this->createMock(HttpClient::class);
        $client->expects(self::once())
            ->method('post')
            ->with(
                '/sms/json',
                self::callback(static fn (array $payload): bool =>
                    $payload['api_key'] === 'key'
                    && $payload['api_secret'] === 'secret'
                    && $payload['from'] === 'Example'
                    && $payload['to'] === '+265991234567'
                    && $payload['text'] === 'Hello'
                    && $payload['status-report-req'] === '1'
                )
            )
            ->willReturn([
                'data' => '{"messages":[{"status":"8","error-text":"Account not enabled"}]}',
                'http_code' => 200,
            ]);

        $transport = $this->makeTransport('vonage', [
            'api_key' => 'key',
            'api_secret' => 'secret',
            'from' => 'Example',
        ], $client);

        $response = $transport->send(
            Message::builder()
                ->to('+265991234567')
                ->text('Hello')
                ->withDeliveryReceipt()
                ->build()
        );

        self::assertFalse($response->isSuccess());
        self::assertSame('Account not enabled', $response->getError());
    }

    public function testVonageSuccessReturnsTheProviderMessageId(): void
    {
        $client = $this->createMock(HttpClient::class);
        $client->expects(self::once())
            ->method('post')
            ->willReturn([
                'data' => '{"messages":[{"status":"0","message-id":"vonage-123"}]}',
                'http_code' => 200,
            ]);

        $transport = $this->makeTransport('vonage', [
            'api_key' => 'key',
            'api_secret' => 'secret',
            'from' => 'Example',
        ], $client);

        $response = $transport->send(
            Message::builder()->to('+265991234567')->text('Hello')->build()
        );

        self::assertTrue($response->isSuccess());
        self::assertSame('vonage-123', $response->getMessageId());
    }

    private function makeTransport(string $driver, array $providerConfig, HttpClient $client): TwilioTransport|VonageTransport
    {
        $logger = $this->createMock(Logger::class);
        $events = $this->createMock(EventListener::class);
        $cache = $this->createMock(CacheManager::class);
        $cache->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $default
        );
        $cache->method('has')->willReturn(false);
        $cache->method('set')->willReturn(true);
        $cache->method('delete')->willReturn(true);
        $cache->method('increment')->willReturn(true);

        $container = $this->createMock(Container::class);
        $container->configurations = ['sms' => ['transports' => [$driver => $providerConfig]]];
        $container->method('bound')->willReturn(false);
        $container->method('resolve')->willReturnCallback(
            static fn (string $service): mixed => match ($service) {
                Logger::class => $logger,
                EventListener::class => $events,
                CacheManager::class => $cache,
                default => throw new \LogicException("Unexpected service: {$service}"),
            }
        );

        $circuitBreaker = new CircuitBreaker($cache, $driver);
        $idempotencyStore = new IdempotencyStore($cache);

        return match ($driver) {
            'twilio' => new TwilioTransport(
                $container,
                new RetryPolicy(1),
                $circuitBreaker,
                $idempotencyStore,
                null,
                $client
            ),
            'vonage' => new VonageTransport(
                $container,
                new RetryPolicy(1),
                $circuitBreaker,
                $idempotencyStore,
                null,
                $client
            ),
        };
    }
}
