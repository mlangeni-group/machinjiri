<?php

namespace Mlangeni\Machinjiri\Core\Views\Services;

use Mlangeni\Machinjiri\Core\Views\Contracts\AssetManagerInterface;
use Mlangeni\Machinjiri\Core\Views\Config\ViewConfig;
use Mlangeni\Machinjiri\Core\Views\View;
use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;

class AssetManager implements AssetManagerInterface
{
    /** Bounded mtime cache to avoid unbounded memory growth. */
    protected const TIMESTAMP_CACHE_LIMIT = 512;

    protected static array $assetTimestamps = [];
    protected ?array $manifest = null;
    protected ?string $loadedManifestPath = null;

    public function asset(string $path): string
    {
        return $this->assetDetails($path)['url'];
    }

    public function style(string $path, array $attributes = []): string
    {
        $details = $this->assetDetails($path);
        $attributes = array_merge(
            ['rel' => 'stylesheet', 'href' => $details['url']],
            $this->integrityAttributes($details['integrity']),
            $this->nonceAttributes(),
            $attributes
        );
        return '<link' . $this->buildAttributes($attributes) . '>';
    }

    public function script(string $path, array $attributes = []): string
    {
        $details = $this->assetDetails($path);
        $attributes = array_merge(
            ['src' => $details['url']],
            $this->integrityAttributes($details['integrity']),
            $this->nonceAttributes(),
            $attributes
        );
        return '<script' . $this->buildAttributes($attributes) . '></script>';
    }

    public function setManifestPath(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new MachinjiriException("Asset manifest is not readable: {$path}");
        }

        ViewConfig::$assetManifestPath = $path;
        $this->manifest = null;
        $this->loadedManifestPath = null;
    }

    public function entry(string $entry): string
    {
        $entry = $this->normalizePath($entry);
        $manifest = $this->loadManifest();
        $item = $manifest[$entry] ?? $manifest['/' . $entry] ?? null;
        if (!is_array($item) || !isset($item['file']) || !is_string($item['file'])) {
            throw new MachinjiriException("Asset entry not found in manifest: {$entry}");
        }

        $markup = '';
        $cssFiles = $item['css'] ?? [];
        if (!is_array($cssFiles)) {
            throw new MachinjiriException("Invalid CSS asset list for: {$entry}");
        }
        foreach ($cssFiles as $stylesheet) {
            if (!is_string($stylesheet)) {
                throw new MachinjiriException("Invalid CSS asset entry for: {$entry}");
            }
            $details = $this->assetDetails($stylesheet, null, false);
            $attributes = array_merge(
                ['rel' => 'stylesheet', 'href' => $details['url']],
                $this->nonceAttributes()
            );
            $markup .= '<link' . $this->buildAttributes($attributes) . '>';
        }

        $imports = $item['imports'] ?? [];
        if (!is_array($imports)) {
            throw new MachinjiriException("Invalid imports list for: {$entry}");
        }
        foreach ($imports as $import) {
            if (!is_string($import)) {
                throw new MachinjiriException("Invalid imported asset entry for: {$entry}");
            }
            $importItem = $manifest[$import] ?? null;
            if (!is_array($importItem) || !is_string($importItem['file'] ?? null)) {
                throw new MachinjiriException("Imported asset not found in manifest: {$import}");
            }
            $details = $this->assetDetails(
                $importItem['file'],
                is_string($importItem['integrity'] ?? null) ? $importItem['integrity'] : null,
                false
            );
            $attributes = array_merge(
                ['rel' => 'modulepreload', 'href' => $details['url']],
                $this->integrityAttributes($details['integrity'])
            );
            $markup .= '<link' . $this->buildAttributes($attributes) . '>';
        }

        $details = $this->assetDetails(
            $item['file'],
            is_string($item['integrity'] ?? null) ? $item['integrity'] : null,
            false
        );
        $attributes = array_merge(
            ['src' => $details['url'], 'type' => 'module'],
            $this->integrityAttributes($details['integrity']),
            $this->nonceAttributes()
        );
        $markup .= '<script' . $this->buildAttributes($attributes) . '></script>';

        return $markup;
    }

    protected function assetDetails(
        string $path,
        ?string $integrity = null,
        bool $versionUnmappedAssets = true
    ): array
    {
        $requested = $this->normalizePath($path);
        $manifest = $this->loadManifest();
        $item = $manifest[$requested] ?? $manifest['/' . $requested] ?? null;
        $isManifestAsset = $item !== null;

        if ($isManifestAsset) {
            if (is_array($item)) {
                $integrity ??= is_string($item['integrity'] ?? null) ? $item['integrity'] : null;
                $path = $item['file'] ?? '';
            } elseif (is_string($item)) {
                $path = $item;
            } else {
                throw new MachinjiriException("Invalid asset manifest entry: {$requested}");
            }
        }

        $relative = $this->normalizePath($path);
        $root = realpath(ViewConfig::getAssetsPath());
        $fullPath = rtrim(ViewConfig::getAssetsPath(), '/\\')
            . DIRECTORY_SEPARATOR
            . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);
        $realPath = realpath($fullPath);

        if ($root === false || $realPath === false || !is_file($realPath)) {
            throw new MachinjiriException("Asset file not found: {$fullPath}");
        }

        $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strncmp($realPath, $rootPrefix, strlen($rootPrefix)) !== 0) {
            throw new MachinjiriException("Asset path escapes assets directory: {$fullPath}");
        }

        if (!$isManifestAsset && $versionUnmappedAssets) {
            clearstatcache(true, $realPath);
            $timestamp = filemtime($realPath) ?: time();
            if (count(self::$assetTimestamps) >= self::TIMESTAMP_CACHE_LIMIT
                && !isset(self::$assetTimestamps[$realPath])
            ) {
                self::$assetTimestamps = array_slice(
                    self::$assetTimestamps,
                    -intdiv(self::TIMESTAMP_CACHE_LIMIT, 2),
                    null,
                    true
                );
            }
            self::$assetTimestamps[$realPath] = $timestamp;
        }

        $url = ViewConfig::getAssetsUrl() . str_replace('\\', '/', $relative);
        if (!$isManifestAsset && $versionUnmappedAssets) {
            $url .= '?v=' . self::$assetTimestamps[$realPath];
        }

        return ['url' => $url, 'integrity' => $integrity];
    }

    protected function normalizePath(string $path): string
    {
        if (strpbrk($path, "\0") !== false || preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $path)) {
            throw new MachinjiriException("Invalid asset path: {$path}");
        }

        $path = ltrim(str_replace('\\', '/', $path), '/');
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                throw new MachinjiriException("Invalid asset path: {$path}");
            }
        }

        if ($path === '') {
            throw new MachinjiriException('Asset path cannot be empty');
        }

        return $path;
    }

    protected function loadManifest(): array
    {
        $path = ViewConfig::$assetManifestPath;
        if ($path === null) {
            return [];
        }
        if ($this->manifest !== null && $this->loadedManifestPath === $path) {
            return $this->manifest;
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new MachinjiriException("Unable to read asset manifest: {$path}");
        }

        try {
            $manifest = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MachinjiriException(
                "Invalid asset manifest: {$path}",
                previous: $exception
            );
        }

        if (!is_array($manifest)) {
            throw new MachinjiriException("Invalid asset manifest: {$path}");
        }

        $this->loadedManifestPath = $path;
        $this->manifest = $manifest;
        return $manifest;
    }

    protected function integrityAttributes(?string $integrity): array
    {
        if ($integrity === null) {
            return [];
        }

        return ['integrity' => $integrity, 'crossorigin' => 'anonymous'];
    }

    protected function nonceAttributes(): array
    {
        $nonce = View::currentCspNonce();
        return $nonce === null ? [] : ['nonce' => $nonce];
    }

    public function setAssetsPath(string $path): void
    {
        ViewConfig::setAssetsPath($path);
        $this->flushTimestampCache();
    }

    public function setAssetsUrl(string $url): void
    {
        ViewConfig::setAssetsUrl($url);
    }

    public function getAssetsPath(): string
    {
        return ViewConfig::getAssetsPath();
    }

    public function getAssetsUrl(): string
    {
        return ViewConfig::getAssetsUrl();
    }

    public function buildAttributes(array $attributes): string
    {
        $attrs = '';
        foreach ($attributes as $key => $value) {
            if (is_int($key)) {
                $attribute = (string)$value;
                if (!preg_match('/^[A-Za-z_:][A-Za-z0-9_.:-]*$/', $attribute)) {
                    throw new MachinjiriException("Invalid HTML attribute name: {$attribute}");
                }
                $attrs .= ' ' . htmlspecialchars($attribute, ENT_QUOTES);
            } elseif (is_bool($value)) {
                if (!preg_match('/^[A-Za-z_:][A-Za-z0-9_.:-]*$/', (string)$key)) {
                    throw new MachinjiriException("Invalid HTML attribute name: {$key}");
                }
                if ($value) {
                    $attrs .= ' ' . htmlspecialchars((string)$key, ENT_QUOTES);
                }
            } else {
                if (!preg_match('/^[A-Za-z_:][A-Za-z0-9_.:-]*$/', (string)$key)) {
                    throw new MachinjiriException("Invalid HTML attribute name: {$key}");
                }
                $attrs .= sprintf(
                    ' %s="%s"',
                    htmlspecialchars((string)$key, ENT_QUOTES),
                    htmlspecialchars((string)$value, ENT_QUOTES)
                );
            }
        }
        return $attrs;
    }

    public function flushTimestampCache(): void
    {
        self::$assetTimestamps = [];
    }
}