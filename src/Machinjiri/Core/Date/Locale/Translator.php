<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Date\Locale;

use Mlangeni\Machinjiri\Core\Artisans\Logging\Logger;
use Mlangeni\Machinjiri\Core\Container;
use Mlangeni\Machinjiri\Core\Date\Locale\Loader\LoaderInterface;
use Mlangeni\Machinjiri\Core\Exceptions\TranslationException;

class Translator
{
    /** @var array<string, array<string, array<string, string>>> [locale][domain][key] = value */
    private array $catalog = [];

    /** @var LoaderInterface[] */
    private array $loaders = [];

    private string $locale;

    private string $fallbackLocale;

    private string $defaultDomain = 'messages';

    /** @var array<string, bool> Marks which (locale, domain) pairs have been loaded. */
    private array $loaded = [];

    private Logger $logger;

    public function __construct(
        string $locale = 'en',
        string $fallbackLocale = 'en',
        array $loaders = [],
        ?Logger $logger = null
    ) {
        $this->locale         = Locale::normalize($locale) ?: 'en';
        $this->fallbackLocale = Locale::normalize($fallbackLocale) ?: 'en';
        $this->logger         = $logger ?? Container::getInstance()->resolve(Logger::class);

        foreach ($loaders as $loader) {
            $this->addLoader($loader);
        }
    }

    public function addLoader(LoaderInterface $loader): void
    {
        $this->loaders[] = $loader;
        // Loader list changed; invalidate cache so new loaders get a chance.
        $this->loaded = [];
        $this->catalog = [];
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = Locale::normalize($locale);
    }

    /**
     * Immutable-style clone with a different locale (safe for shared instances).
     */
    public function withLocale(string $locale): self
    {
        $clone = clone $this;
        $clone->locale = Locale::normalize($locale);
        return $clone;
    }

    public function getFallbackLocale(): string
    {
        return $this->fallbackLocale;
    }

    public function setFallbackLocale(string $locale): void
    {
        $this->fallbackLocale = Locale::normalize($locale);
    }

    public function setDefaultDomain(string $domain): void
    {
        $this->defaultDomain = $domain;
    }

    /**
     * Translate a key.
     *
     * Supports:
     *   - "%name%" and ":name" placeholders replaced by $params.
     *   - Pluralization via `key` => `{singular}|{plural}` (or 3+ forms) with `%count%`/`:count`.
     *     When ext-intl is available, CLDR plural rules are used; otherwise a
     *     2-form (en) / 3-form (ru/pl) fallback is applied.
     *
     * @param array<string, mixed> $params
     */
    public function trans(string $key, array $params = [], ?string $domain = null): string
    {
        $domain ??= $this->defaultDomain;

        $value = $this->lookup($key, $domain);

        if ($value === null) {
            return $key;
        }

        if (isset($params['count']) && str_contains($value, '|')) {
            $value = $this->pluralize($value, (int) $params['count'], $this->locale);
        }

        return $this->interpolate($value, $params);
    }

    /**
     * Alias for trans().
     *
     * @param array<string, mixed> $params
     */
    public function __(string $key, array $params = [], ?string $domain = null): string
    {
        return $this->trans($key, $params, $domain);
    }

    /**
     * Look up a key across the current locale chain, then the fallback chain.
     */
    public function lookup(string $key, ?string $domain = null): ?string
    {
        $domain ??= $this->defaultDomain;

        foreach (Locale::candidates($this->locale) as $locale) {
            $this->ensureLoaded($locale, $domain);
            if (array_key_exists($key, $this->catalog[$locale][$domain] ?? [])) {
                return $this->catalog[$locale][$domain][$key];
            }
        }

        foreach (Locale::candidates($this->fallbackLocale) as $locale) {
            $this->ensureLoaded($locale, $domain);
            if (array_key_exists($key, $this->catalog[$locale][$domain] ?? [])) {
                return $this->catalog[$locale][$domain][$key];
            }
        }

        return null;
    }

    /**
     * Check whether a key exists in a specific locale/domain (or current locale if null).
     */
    public function has(string $key, ?string $domain = null, ?string $locale = null): bool
    {
        $domain ??= $this->defaultDomain;

        $locales = $locale !== null
            ? Locale::candidates($locale)
            : Locale::candidates($this->locale);

        foreach ($locales as $loc) {
            $this->ensureLoaded($loc, $domain);
            if (array_key_exists($key, $this->catalog[$loc][$domain] ?? [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get all messages for the current locale/domain, merged with fallback.
     * Specific overrides generic (fr_CA > fr > en).
     *
     * @return array<string, string>
     */
    public function all(?string $domain = null): array
    {
        $domain ??= $this->defaultDomain;

        // Order: least specific fallback first, most specific locale last.
        // e.g. ['en'] then ['fr', 'fr_CA'] -> en, fr, fr_CA
        $chain = array_merge(
            array_reverse(Locale::candidates($this->fallbackLocale)),
            array_reverse(Locale::candidates($this->locale))
        );

        $result = [];
        foreach ($chain as $locale) {
            $this->ensureLoaded($locale, $domain);
            if (isset($this->catalog[$locale][$domain])) {
                $result = array_merge($result, $this->catalog[$locale][$domain]);
            }
        }

        return $result;
    }

    /**
     * Clear the internal catalog (optionally for one locale/domain).
     */
    public function clearCache(?string $locale = null, ?string $domain = null): void
    {
        if ($locale === null && $domain === null) {
            $this->catalog = [];
            $this->loaded  = [];
            return;
        }

        if ($locale !== null && $domain !== null) {
            unset($this->catalog[$locale][$domain], $this->loaded[$locale . '|' . $domain]);
            return;
        }

        if ($locale !== null) {
            unset($this->catalog[$locale], $this->loaded[$locale]);
            return;
        }

        // domain only across all locales
        foreach (array_keys($this->catalog) as $loc) {
            unset($this->catalog[$loc][$domain]);
        }
        foreach (array_keys($this->loaded) as $key) {
            if (str_ends_with($key, '|' . $domain)) {
                unset($this->loaded[$key]);
            }
        }
    }

    private function ensureLoaded(string $locale, string $domain): void
    {
        $cacheKey = $locale . '|' . $domain;
        if (isset($this->loaded[$cacheKey])) {
            return;
        }

        $messages = [];

        foreach ($this->loaders as $loader) {
            try {
                $loaded = $loader->load($locale, $domain);
                if (!empty($loaded)) {
                    $messages = array_merge($messages, $loaded);
                }
            } catch (TranslationException $e) {
                $this->logger->error('Translation loader failed', [
                    'locale' => $locale,
                    'domain' => $domain,
                    'loader' => $loader::class,
                    'error'  => $e->getMessage(),
                ]);
            } catch (\Throwable $e) {
                $this->logger->error('Unexpected translation loader error', [
                    'locale' => $locale,
                    'domain' => $domain,
                    'loader' => $loader::class,
                    'error'  => $e->getMessage(),
                ]);
            }
        }

        $this->catalog[$locale][$domain] = $messages;
        $this->loaded[$cacheKey] = true;
    }

    /**
     * Pluralize a "|"-separated message.
     *
     * Uses ext-intl (CLDR) when available; falls back to a hand-rolled rule set
     * covering English (2 forms) and Slavic (3 forms).
     */
    private function pluralize(string $value, int $count, string $locale): string
    {
        $forms = explode('|', $value);
        $n = count($forms);

        if ($n === 1) {
            return $forms[0];
        }

        // Preferred: ext-intl / CLDR
        if ($n >= 2 && class_exists(\MessageFormatter::class)) {
            $pattern = $this->buildIntlPluralPattern($n);
            $fmt = new \MessageFormatter(Locale::bcp47($locale) ?: 'en', '{0, plural, ' . $pattern . '}');
            if ($fmt !== null) {
                $out = $fmt->format([$count]);
                if (is_string($out) && $out !== '' && $out !== $value) {
                    return $out;
                }
            }
        }

        // Fallback 1: 2-form (en-style: 1 -> singular)
        if ($n === 2) {
            return $count === 1 ? $forms[0] : $forms[1];
        }

        // Fallback 2: 3-form (ru/pl-ish: 1, 2-4, other)
        if ($n === 3) {
            $mod10  = $count % 10;
            $mod100 = $count % 100;
            if ($mod10 === 1 && $mod100 !== 11) {
                return $forms[0];
            }
            if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 10 || $mod100 >= 20)) {
                return $forms[1];
            }
            return $forms[2];
        }

        // Fallback 3: map by modulo for n > 3
        return $count === 1
            ? $forms[0]
            : $forms[min($n - 1, max(1, $count))];
    }

    private function buildIntlPluralPattern(int $n): string
    {
        $intlForms = ['zero', 'one', 'two', 'few', 'many', 'other'];
        $patterns = [];

        // Map n forms to CLDR categories.
        if ($n === 2) {
            $patterns = ['one' => '{0}', 'other' => '{1}'];
        } elseif ($n === 3) {
            $patterns = ['one' => '{0}', 'few' => '{1}', 'other' => '{2}'];
        } elseif ($n === 4) {
            $patterns = ['one' => '{0}', 'few' => '{1}', 'many' => '{2}', 'other' => '{3}'];
        } else {
            for ($i = 0; $i < $n; $i++) {
                $cat = $intlForms[$i] ?? 'other';
                $patterns[$cat] = '{' . $i . '}';
            }
        }

        $parts = [];
        foreach ($patterns as $cat => $pattern) {
            $parts[] = $cat . ' {' . $pattern . '}';
        }
        return implode(' ', $parts);
    }

    /**
     * Interpolate %name% and :name placeholders.
     *
     * Uses a single regex to avoid prefix collisions (e.g. ":count" vs ":country").
     *
     * @param array<string, mixed> $params
     */
    private function interpolate(string $message, array $params): string
    {
        if (empty($params)) {
            return $message;
        }

        return preg_replace_callback(
            '/(%([A-Za-z_][A-Za-z0-9_]*)%|:([A-Za-z_][A-Za-z0-9_]*))/',
            static function (array $m) use ($params): string {
                $name = $m[2] !== '' ? $m[2] : $m[3];
                if (array_key_exists($name, $params)) {
                    return (string) $params[$name];
                }
                return $m[0];
            },
            $message
        ) ?? $message;
    }
}