<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Date\Locale\Loader;

interface LoaderInterface
{
    /**
     * Load translations for a given locale/domain.
     *
     * @return array<string, string>
     */
    public function load(string $locale, string $domain): array;

    /**
     * Whether this loader supports the given file extension (e.g. "json", "php").
     */
    public function supports(string $extension): bool;
}