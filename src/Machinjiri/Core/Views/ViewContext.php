<?php

namespace Mlangeni\Machinjiri\Core\Views;

class ViewContext
{
    private array $shared = [];
    private array $composers = [];
    private array $translations = [];
    private string $locale;
    private ?string $cspNonce;

    public function __construct(
        array $shared = [],
        string $locale = 'en',
        array $translations = [],
        ?string $cspNonce = null
    ) {
        $this->shared = $shared;
        $this->locale = $locale;
        $this->translations = $translations;
        $this->cspNonce = $cspNonce;
    }

    public function share(array|string $key, mixed $value = null): self
    {
        if (is_array($key)) {
            $this->shared = array_merge($this->shared, $key);
        } else {
            $this->shared[$key] = $value;
        }

        return $this;
    }

    public function composer(string $view, callable $callback): self
    {
        $this->composers[$view] = $callback;
        return $this;
    }

    public function sharedData(): array
    {
        return $this->shared;
    }

    public function setLocale(string $locale): self
    {
        $this->locale = $locale;
        return $this;
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function setTranslations(array $translations): self
    {
        $this->translations = $translations;
        return $this;
    }

    public function setCspNonce(?string $nonce): self
    {
        $this->cspNonce = $nonce;
        return $this;
    }

    public function cspNonce(): ?string
    {
        return $this->cspNonce;
    }

    public function translate(string $key, array $replace = []): string
    {
        $message = $this->findMessage($key);
        if (!is_string($message)) {
            $message = $key;
        }

        return $this->replaceMessageValues($message, $replace);
    }

    public function translateChoice(string $key, int|float $count, array $replace = []): string
    {
        $message = $this->findMessage($key);
        if (is_array($message)) {
            $exact = (string) $count;
            $category = $count === 0 || $count === 0.0
                ? 'zero'
                : ($count === 1 || $count === 1.0 ? 'one' : 'other');
            $message = $message['=' . $exact]
                ?? $message[$exact]
                ?? $message[$category]
                ?? $key;
        }
        if (!is_string($message)) {
            $message = $key;
        }

        $replace['count'] = $count;
        return $this->replaceMessageValues($message, $replace);
    }

    private function findMessage(string $key): mixed
    {
        $messages = $this->translations[$this->locale] ?? $this->translations;
        if (!is_array($messages)) {
            return null;
        }
        if (array_key_exists($key, $messages)) {
            return $messages[$key];
        }

        $message = $messages;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($message) || !array_key_exists($segment, $message)) {
                return null;
            }
            $message = $message[$segment];
        }

        return $message;
    }

    private function replaceMessageValues(string $message, array $replace): string
    {
        foreach ($replace as $name => $value) {
            $message = str_replace(':' . $name, (string) $value, $message);
        }

        return $message;
    }

    /**
     * @return list<callable>
     */
    public function composersFor(string $view): array
    {
        $callbacks = [];
        foreach ($this->composers as $pattern => $callback) {
            if ($pattern === $view || $this->matchesPattern($pattern, $view)) {
                $callbacks[] = $callback;
            }
        }

        return $callbacks;
    }

    private function matchesPattern(string $pattern, string $view): bool
    {
        if (!str_contains($pattern, '*')) {
            return false;
        }

        $regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/D';
        return preg_match($regex, $view) === 1;
    }
}
