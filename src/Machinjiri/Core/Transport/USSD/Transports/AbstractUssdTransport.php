<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Transports;

use Mlangeni\Machinjiri\Core\Exceptions\USSDException;
use Mlangeni\Machinjiri\Core\Transport\USSD\Contracts\TransportInterface;
use Mlangeni\Machinjiri\Core\Transport\USSD\Request;
use Mlangeni\Machinjiri\Core\Transport\USSD\Response;
use Mlangeni\Machinjiri\Core\Transport\USSD\Security\CallbackAuthenticator;

abstract class AbstractUssdTransport implements TransportInterface
{
    private CallbackAuthenticator $authenticator;

    public function __construct(protected array $config = [])
    {
        $this->authenticator = new CallbackAuthenticator($this->config['callback_auth'] ?? []);
    }

    public function parseRequest(array $payload, array $context = []): Request
    {
        $this->authenticator->authorize($context);

        return Request::fromArray(
            $payload,
            $this->config['request_fields'] ?? [],
            $this->config['max_input_bytes'] ?? null,
            $this->config['service_codes'] ?? [],
            $this->config['phone_prefix'] ?? null,
            $this->config['input_delimiter'] ?? '*'
        );
    }

    public function formatResponse(Response $response): string
    {
        $prefix = $response->shouldContinue()
            ? ($this->config['response_continue_prefix'] ?? 'CON')
            : ($this->config['response_end_prefix'] ?? 'END');
        if (!is_string($prefix) || trim($prefix) === '' || preg_match('/\s/', $prefix) === 1) {
            throw USSDException::configError('USSD response prefixes must be non-empty single tokens.');
        }

        $formatted = $prefix . ' ' . $response->getText();
        $maxBytes = $this->config['max_response_bytes'] ?? null;

        if ($maxBytes !== null && (!is_int($maxBytes) || $maxBytes < 1 || strlen($formatted) > $maxBytes)) {
            throw USSDException::validationError('USSD response exceeds the configured byte limit.');
        }

        $encoding = strtolower($this->config['response_encoding'] ?? 'utf-8');
        if ($encoding === 'utf-8') {
            if (preg_match('//u', $formatted) !== 1) {
                throw USSDException::validationError('USSD response is not valid UTF-8.');
            }
            $characters = preg_split('//u', $formatted, -1, PREG_SPLIT_NO_EMPTY);
            $units = is_array($characters) ? count($characters) : 0;
        } elseif ($encoding === 'gsm-7') {
            $units = $this->gsm7Units($formatted);
            if ($units === null) {
                throw USSDException::validationError('USSD response contains characters unsupported by GSM-7.');
            }
        } else {
            throw USSDException::configError("Unsupported USSD response encoding: {$encoding}");
        }

        $maxUnits = $this->config['max_response_units'] ?? null;
        if ($maxUnits !== null && (!is_int($maxUnits) || $maxUnits < 1 || $units > $maxUnits)) {
            throw USSDException::validationError('USSD response exceeds the configured encoding-unit limit.');
        }

        return $formatted;
    }

    abstract public function getName(): string;

    private function gsm7Units(string $text): ?int
    {
        if (preg_match('//u', $text) !== 1) {
            return null;
        }

        $basic = preg_split(
            '//u',
            "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà",
            -1,
            PREG_SPLIT_NO_EMPTY
        );
        $extended = preg_split('//u', "^{}\\[~]|€\f", -1, PREG_SPLIT_NO_EMPTY);
        $characters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($basic === false || $extended === false || $characters === false) {
            return null;
        }

        $units = 0;
        foreach ($characters as $character) {
            if (in_array($character, $basic, true)) {
                $units++;
            } elseif (in_array($character, $extended, true)) {
                $units += 2;
            } else {
                return null;
            }
        }

        return $units;
    }
}
