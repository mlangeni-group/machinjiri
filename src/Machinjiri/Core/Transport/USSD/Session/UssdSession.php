<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Session;

class UssdSession
{
    public function __construct(private array $data = []) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function put(string $key, mixed $value): self
    {
        $this->data[$key] = $value;
        return $this;
    }

    public function forget(string $key): self
    {
        unset($this->data[$key]);
        return $this;
    }

    public function clear(): self
    {
        $this->data = [];
        return $this;
    }

    public function all(): array
    {
        return $this->data;
    }
}
