<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD;

use Mlangeni\Machinjiri\Core\Exceptions\USSDException;

class Response
{
    private function __construct(
        private bool $continueSession,
        private string $text
    ) {}

    public static function continueSession(string $text): self
    {
        return new self(true, self::validateText($text));
    }

    public static function endSession(string $text): self
    {
        return new self(false, self::validateText($text));
    }

    public function shouldContinue(): bool
    {
        return $this->continueSession;
    }

    public function getText(): string
    {
        return $this->text;
    }

    private static function validateText(string $text): string
    {
        if (trim($text) === '') {
            throw USSDException::validationError('A USSD response must contain text.');
        }

        return $text;
    }
}
