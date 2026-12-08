<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Date\Locale\Loader;

use Mlangeni\Machinjiri\Core\Container;
use Mlangeni\Machinjiri\Core\Exceptions\TranslationException;

abstract class Loader implements LoaderInterface
{
    protected ?string $path = null;

    /**
     * Path may be null: loading will simply return [] until a valid path is set.
     * The default path is resolved lazily and only throws if `load()` is called
     * with an unusable path.
     */
    public function __construct(?string $path = null)
    {
        if ($path !== null) {
            $this->setPath($path);
            return;
        }
        $this->path = $this->resolveDefaultPath();
    }

    /**
     * Load translations for a given locale/domain.
     *
     * @return array<string, string>
     */
    abstract public function load(string $locale, string $domain): array;

    /**
     * Whether this loader supports the given file extension.
     */
    abstract public function supports(string $extension): bool;

    public function setPath(string $path): self
    {
        $this->path = rtrim($path, '/\\');
        return $this;
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    /**
     * Resolve the default path without throwing (returns null on failure).
     */
    protected function resolveDefaultPath(): ?string
    {
        if (function_exists('storage_path')) {
            $path = storage_path('lang');
            return is_string($path) && $path !== '' ? rtrim($path, '/\\') : null;
        }

        if (Container::instancePresent()) {
            $storage = Container::getInstance()->storage ?? null;
            if (is_string($storage) && $storage !== '') {
                return rtrim($storage . '/lang', '/\\');
            }
        }

        return null;
    }

    /**
     * Assert a path is usable; used by loaders before reading files.
     */
    protected function requireUsablePath(): string
    {
        if ($this->path === null || $this->path === '') {
            throw new TranslationException('No path configured for translation loader.');
        }
        if (!is_dir($this->path) || !is_readable($this->path)) {
            throw new TranslationException(sprintf(
                'Translation path "%s" does not exist or is not readable.',
                $this->path
            ));
        }
        return $this->path;
    }

    /**
     * Validate a locale/domain segment to prevent path traversal.
     */
    protected function safeSegment(string $value, string $what): string
    {
        if (!preg_match('/^[A-Za-z0-9_\-]+$/', $value)) {
            throw new TranslationException(sprintf(
                'Invalid %s segment "%s" (allowed: A-Z, a-z, 0-9, "_", "-").',
                $what,
                $value
            ));
        }
        return $value;
    }
}