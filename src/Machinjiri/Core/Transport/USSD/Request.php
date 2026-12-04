<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD;

use Mlangeni\Machinjiri\Core\Exceptions\USSDException;

class Request
{
    public function __construct(
        private string $sessionId,
        private string $serviceCode,
        private string $phoneNumber,
        private string $text,
        private string $inputDelimiter = '*'
    ) {}

    public static function fromArray(
        array $payload,
        array $fieldMap = [],
        ?int $maxInputBytes = null,
        array $serviceCodes = [],
        ?string $phonePrefix = null,
        string $inputDelimiter = '*'
    ): self
    {
        if ($inputDelimiter === '') {
            throw USSDException::configError('The USSD input delimiter cannot be empty.');
        }

        $values = [];
        foreach (['sessionId', 'serviceCode', 'phoneNumber', 'text'] as $field) {
            $source = $fieldMap[$field] ?? $field;
            if (!is_string($source) || $source === '') {
                throw USSDException::configError("Invalid request field mapping for {$field}.");
            }

            if (!array_key_exists($source, $payload) || !is_scalar($payload[$source])) {
                throw USSDException::validationError("Missing or invalid {$field}.");
            }

            $value = (string) $payload[$source];
            if ($field !== 'text' && trim($value) === '') {
                throw USSDException::validationError("Missing or invalid {$field}.");
            }
            $values[$field] = $value;
        }

        if ($maxInputBytes !== null && ($maxInputBytes < 1 || strlen($values['text']) > $maxInputBytes)) {
            throw USSDException::validationError('USSD input exceeds the configured byte limit.');
        }

        if ($serviceCodes !== [] && !in_array($values['serviceCode'], $serviceCodes, true)) {
            throw USSDException::validationError('The USSD service code is not allowed.');
        }

        if ($phonePrefix !== null && !str_starts_with($values['phoneNumber'], $phonePrefix)) {
            throw USSDException::validationError('The phone number is outside the configured country prefix.');
        }

        return new self(
            $values['sessionId'],
            $values['serviceCode'],
            $values['phoneNumber'],
            $values['text'],
            $inputDelimiter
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

    /**
     * Return the selections from the provider's cumulative USSD input string.
     *
     * @return list<string>
     */
    public function getInputHistory(?string $delimiter = null): array
    {
        $delimiter ??= $this->inputDelimiter;
        if ($delimiter === '') {
            throw USSDException::validationError('The USSD input delimiter cannot be empty.');
        }

        return $this->text === '' ? [] : explode($delimiter, $this->text);
    }

    public function getCurrentInput(?string $delimiter = null): ?string
    {
        $history = $this->getInputHistory($delimiter);
        return $history === [] ? null : $history[array_key_last($history)];
    }
}
