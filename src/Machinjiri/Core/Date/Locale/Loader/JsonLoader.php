<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Date\Locale\Loader;

use Mlangeni\Machinjiri\Core\Exceptions\TranslationException;

class JsonLoader extends Loader
{
    public function supports(string $extension): bool
    {
        return $extension === 'json';
    }

    public function load(string $locale, string $domain): array
    {
        $locale = $this->safeSegment($locale, 'locale');
        $domain = $this->safeSegment($domain, 'domain');

        $base = $this->path;
        if ($base === null || $base === '' || !is_dir($base) || !is_readable($base)) {
            // Path not configured / missing: behave as "no translations".
            return [];
        }

        $file = sprintf('%s/%s/%s.json', $base, $locale, $domain);

        if (!is_file($file)) {
            return [];
        }

        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new TranslationException(sprintf('Unable to read "%s".', $file));
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new TranslationException(sprintf(
                'Invalid JSON in "%s": %s', $file, $e->getMessage()
            ));
        }

        if (!is_array($data)) {
            throw new TranslationException(sprintf('Translation file "%s" must be a JSON object.', $file));
        }

        return $data;
    }
}