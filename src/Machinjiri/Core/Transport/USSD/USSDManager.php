<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD;

use Mlangeni\Machinjiri\Core\Exceptions\USSDException;
use Mlangeni\Machinjiri\Core\Transport\USSD\Contracts\TransportInterface;
use Mlangeni\Machinjiri\Core\Transport\USSD\Transports\AirtelMalawiTransport;
use Mlangeni\Machinjiri\Core\Transport\USSD\Transports\AfricasTalkingTransport;
use Mlangeni\Machinjiri\Core\Transport\USSD\Transports\TNMMalawiTransport;

class USSDManager
{
    /** @var array<string, TransportInterface> */
    private array $transports = [];

    public function __construct(iterable $transports = [], private ?string $defaultTransport = null)
    {
        foreach ($transports as $name => $transport) {
            $this->addTransport($transport, is_string($name) ? $name : null);
        }
    }

    public static function fromConfig(array $config): self
    {
        $transports = [];
        foreach ($config['transports'] ?? [] as $name => $transportConfig) {
            if (!is_array($transportConfig)) {
                throw USSDException::configError("Configuration for USSD transport {$name} must be an array.");
            }

            $driver = strtolower((string) ($transportConfig['driver'] ?? $name));
            $transports[$name] = match ($driver) {
                'africastalking' => new AfricasTalkingTransport(),
                'airtel_malawi' => new AirtelMalawiTransport(),
                'tnm_malawi' => new TNMMalawiTransport(),
                default => throw USSDException::configError("Unsupported USSD transport driver: {$driver}"),
            };
        }

        $default = $config['default'] ?? null;
        if ($default !== null && !is_string($default)) {
            throw USSDException::configError('The default USSD transport must be a string.');
        }

        return new self($transports, $default);
    }

    public function addTransport(TransportInterface $transport, ?string $name = null): void
    {
        $this->transports[$name ?? $transport->getName()] = $transport;
    }

    public function parseRequest(array $payload, ?string $transport = null): Request
    {
        return $this->getTransport($transport)->parseRequest($payload);
    }

    public function formatResponse(Response $response, ?string $transport = null): string
    {
        return $this->getTransport($transport)->formatResponse($response);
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
}
