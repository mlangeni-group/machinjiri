<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Security;

use Mlangeni\Machinjiri\Core\Components\Webhooks\WebhookSignatureVerifier;
use Mlangeni\Machinjiri\Core\Exceptions\USSDException;

class CallbackAuthenticator
{
    private array $allowedNetworks = [];

    public function __construct(private array $config = [])
    {
        $secret = $config['secret'] ?? '';
        $signatureHeader = $config['signature_header'] ?? 'X-USSD-Signature';
        $algorithm = $config['algorithm'] ?? 'sha256';
        $prefix = $config['prefix'] ?? '';
        $allowedIps = $config['allowed_ips'] ?? [];
        $timestampTolerance = $config['timestamp_tolerance_seconds'] ?? null;

        if (
            !is_string($secret)
            || !is_string($signatureHeader)
            || trim($signatureHeader) === ''
            || !is_string($algorithm)
            || !in_array($algorithm, hash_algos(), true)
            || !is_string($prefix)
            || !is_array($allowedIps)
            || ($timestampTolerance !== null && (!is_int($timestampTolerance) || $timestampTolerance < 1))
        ) {
            throw USSDException::configError('Invalid USSD callback authentication configuration.');
        }

        foreach ($allowedIps as $range) {
            if (!is_string($range)) {
                throw USSDException::configError('USSD callback IP allowlist entries must be strings.');
            }
            $this->allowedNetworks[] = $this->parseNetwork($range);
        }
    }

    public function authorize(array $context): void
    {
        $secret = $this->config['secret'] ?? '';
        $headers = $context['headers'] ?? [];

        if (!is_array($headers)) {
            throw USSDException::configError('Invalid USSD callback authentication configuration.');
        }

        if ($secret !== '') {
            $signatureHeader = $this->config['signature_header'] ?? 'X-USSD-Signature';
            $signature = $this->headerValue($headers, $signatureHeader);
            $rawBody = $context['raw_body'] ?? null;
            if ($signature === null || !is_string($rawBody)) {
                throw USSDException::unauthorized();
            }

            $valid = isset($this->config['timestamp_tolerance_seconds'])
                ? WebhookSignatureVerifier::verifyHmacTimestamp(
                    $rawBody,
                    $secret,
                    $signature,
                    $this->config['algorithm'] ?? 'sha256',
                    $this->config['prefix'] ?? '',
                    $this->config['timestamp_tolerance_seconds']
                )
                : WebhookSignatureVerifier::verifyHmac(
                    $rawBody,
                    $secret,
                    $signature,
                    $this->config['algorithm'] ?? 'sha256',
                    $this->config['prefix'] ?? ''
                );
            if (!$valid) {
                throw USSDException::unauthorized();
            }
        }

        if ($this->allowedNetworks !== []) {
            $remoteAddress = $context['remote_address'] ?? null;
            if (!is_string($remoteAddress) || !$this->isAllowedIp($remoteAddress)) {
                throw USSDException::unauthorized();
            }
        }
    }

    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $header => $value) {
            if (strcasecmp((string) $header, $name) === 0 && is_string($value)) {
                return $value;
            }
        }

        return null;
    }

    private function isAllowedIp(string $ip): bool
    {
        $packedIp = inet_pton($ip);
        if ($packedIp === false) {
            return false;
        }

        foreach ($this->allowedNetworks as [$packedNetwork, $prefixLength]) {
            if (strlen($packedNetwork) !== strlen($packedIp)) {
                continue;
            }

            $wholeBytes = intdiv($prefixLength, 8);
            $remainingBits = $prefixLength % 8;
            if (substr($packedIp, 0, $wholeBytes) !== substr($packedNetwork, 0, $wholeBytes)) {
                continue;
            }
            if ($remainingBits === 0) {
                return true;
            }

            $mask = (0xff << (8 - $remainingBits)) & 0xff;
            if ((ord($packedIp[$wholeBytes]) & $mask) === (ord($packedNetwork[$wholeBytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    private function parseNetwork(string $range): array
    {
        [$network, $prefix] = array_pad(explode('/', $range, 2), 2, null);
        $packedNetwork = inet_pton($network);
        if ($packedNetwork === false) {
            throw USSDException::configError("Invalid USSD callback IP range: {$range}");
        }

        $maxPrefix = strlen($packedNetwork) * 8;
        $prefixLength = $prefix === null ? $maxPrefix : filter_var($prefix, FILTER_VALIDATE_INT);
        if ($prefixLength === false || $prefixLength < 0 || $prefixLength > $maxPrefix) {
            throw USSDException::configError("Invalid USSD callback IP range: {$range}");
        }

        return [$packedNetwork, $prefixLength];
    }
}
