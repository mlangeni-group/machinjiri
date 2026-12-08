<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Date\Locale\Loader;

/**
 * Selects the first loader that supports a configured extension.
 * Useful for wiring multiple loaders behind a single interface.
 */
final class ChainLoader implements LoaderInterface
{
    /** @param LoaderInterface[] $loaders */
    public function __construct(
        private array $loaders,
        private string $extension
    ) {}

    public function load(string $locale, string $domain): array
    {
        foreach ($this->loaders as $loader) {
            if ($loader->supports($this->extension)) {
                return $loader->load($locale, $domain);
            }
        }
        return [];
    }

    public function supports(string $extension): bool
    {
        return $extension === $this->extension;
    }
}