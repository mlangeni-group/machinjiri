<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Date\Locale\Loader;

use Mlangeni\Machinjiri\Core\Exceptions\TranslationException;

class PhpArrayLoader extends Loader
{
    public function supports(string $extension): bool
    {
        return $extension === 'php';
    }

    public function load(string $locale, string $domain): array
    {
        $locale = $this->safeSegment($locale, 'locale');
        $domain = $this->safeSegment($domain, 'domain');

        $base = $this->path;
        if ($base === null || $base === '' || !is_dir($base) || !is_readable($base)) {
            return [];
        }

        $file = sprintf('%s/%s/%s.php', $base, $locale, $domain);

        if (!is_file($file)) {
            return [];
        }

        $data = require $file;

        if (!is_array($data)) {
            throw new TranslationException(sprintf(
                'Translation file "%s" must return an array.', $file
            ));
        }

        return $data;
    }
}