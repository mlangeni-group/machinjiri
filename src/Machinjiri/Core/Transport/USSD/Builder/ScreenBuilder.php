<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Builder;

use Mlangeni\Machinjiri\Core\Exceptions\USSDException;
use Mlangeni\Machinjiri\Core\Transport\USSD\Response;

class ScreenBuilder
{
    /** @var list<string> */
    private array $lines = [];
    /** @var array<string, true> */
    private array $optionKeys = [];
    private bool $continueSession = true;
    private int $optionCount = 0;

    public function __construct(private ?int $maxOptions = null)
    {
        if ($maxOptions !== null && $maxOptions < 1) {
            throw USSDException::configError('The USSD screen option limit must be a positive integer.');
        }
    }

    public function title(string $title): self
    {
        return $this->line($title);
    }

    public function line(string $text): self
    {
        $this->lines[] = $text;
        return $this;
    }

    public function option(string $key, string $label): self
    {
        if (trim($key) === '' || trim($label) === '') {
            throw USSDException::validationError('USSD menu options require a key and label.');
        }
        if (preg_match('/[^0-9*#]/', $key) === 1 || preg_match('/[\r\n\x00-\x1f]/', $label) === 1) {
            throw USSDException::validationError('USSD menu options contain unsupported characters.');
        }
        if (isset($this->optionKeys[$key])) {
            throw USSDException::validationError("USSD menu option key {$key} is duplicated.");
        }
        if ($this->maxOptions !== null && $this->optionCount >= $this->maxOptions) {
            throw USSDException::validationError('USSD screen exceeds the configured option limit.');
        }

        $this->lines[] = "{$key}. {$label}";
        $this->optionKeys[$key] = true;
        $this->optionCount++;
        return $this;
    }

    public function continueSession(): self
    {
        $this->continueSession = true;
        return $this;
    }

    public function endSession(): self
    {
        $this->continueSession = false;
        return $this;
    }

    public function build(): Response
    {
        $text = implode("\n", $this->lines);

        return $this->continueSession
            ? Response::continueSession($text)
            : Response::endSession($text);
    }
}
