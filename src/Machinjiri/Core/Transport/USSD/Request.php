<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD;

use Mlangeni\Machinjiri\Core\Exceptions\USSDException;

class Request
{
    public function __construct(
        private string $sessionId,
        private string $serviceCode,
        private string $phoneNumber,
        private string $text
    ) {}

    public static function fromArray(array $payload): self
    {
        foreach (['sessionId', 'serviceCode', 'phoneNumber'] as $field) {
            if (!isset($payload[$field]) || !is_scalar($payload[$field]) || trim((string) $payload[$field]) === '') {
                throw USSDException::validationError("Missing or invalid {$field}.");
            }
        }

        if (!array_key_exists('text', $payload) || !is_scalar($payload['text'])) {
            throw USSDException::validationError('Missing or invalid text.');
        }

        return new self(
            (string) $payload['sessionId'],
            (string) $payload['serviceCode'],
            (string) $payload['phoneNumber'],
            (string) $payload['text']
        );
    }

    public function getSessionId(): string
    {
        return $this->sessionId;
    }

    public function getServiceCode(): string
    {
        return $this->serviceCode;
    }

    public function getPhoneNumber(): string
    {
        return $this->phoneNumber;
    }

    public function getText(): string
    {
        return $this->text;
    }
}
