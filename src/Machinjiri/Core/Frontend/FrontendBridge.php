<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Frontend;

use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;

final class FrontendBridge
{
    private string $projectRoot;

    public function __construct(?string $projectRoot = null)
    {
        $projectRoot ??= getcwd();
        if ($projectRoot === false || $projectRoot === '') {
            throw new MachinjiriException('Unable to determine the application root.');
        }

        $this->projectRoot = rtrim($projectRoot, DIRECTORY_SEPARATOR);
    }

    public function assets(string $entry): string
    {
        $entry = $this->normalizeEntry($entry);
        $hotFile = $this->projectRoot . '/public/hot';

        if (is_file($hotFile)) {
            return $this->developmentAssets($entry, $hotFile);
        }

        return $this->productionAssets($entry);
    }

    public function mount(string $framework, string $component, array $props = [], string $id = 'app'): string
    {
        if (!in_array($framework, ['react', 'angular'], true)) {
            throw new MachinjiriException('Frontend framework must be "react" or "angular".');
        }
        if (!preg_match('~^[A-Za-z][A-Za-z0-9._/-]*$~', $component) || str_contains($component, '..')) {
            throw new MachinjiriException('Invalid frontend component name.');
        }
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_:.-]*$/', $id)) {
            throw new MachinjiriException('Invalid frontend mount element id.');
        }

        $encodedProps = json_encode(
            $props,
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return sprintf(
            '<div id="%s" data-frontend="%s" data-component="%s" data-props="%s"></div>',
            htmlspecialchars($id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $framework,
            htmlspecialchars($component, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            htmlspecialchars($encodedProps, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        );
    }

    private function developmentAssets(string $entry, string $hotFile): string
    {
        $contents = file_get_contents($hotFile);
        if ($contents === false) {
            throw new MachinjiriException(sprintf('Unable to read frontend dev-server URL from "%s".', $hotFile));
        }
        $url = trim($contents);
        if (filter_var($url, FILTER_VALIDATE_URL) === false
            || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
        ) {
            throw new MachinjiriException(sprintf('Invalid frontend dev-server URL in "%s".', $hotFile));
        }

        $url = rtrim($url, '/');

        return sprintf(
            '<script type="module" src="%s/@vite/client"></script>' . "\n"
            . '<script type="module" src="%s/%s"></script>',
            htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            htmlspecialchars($entry, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        );
    }

    private function productionAssets(string $entry): string
    {
        $manifestPath = $this->projectRoot . '/public/build/manifest.json';
        if (!is_file($manifestPath)) {
            throw new MachinjiriException(sprintf('Frontend build manifest not found: %s', $manifestPath));
        }

        try {
            $contents = file_get_contents($manifestPath);
            if ($contents === false) {
                throw new MachinjiriException(sprintf('Unable to read frontend build manifest: %s', $manifestPath));
            }
            $manifest = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MachinjiriException('Frontend build manifest contains invalid JSON.', 0, $exception);
        }

        if (!is_array($manifest) || !isset($manifest[$entry]) || !is_array($manifest[$entry])) {
            throw new MachinjiriException(sprintf('Frontend entry "%s" is missing from the build manifest.', $entry));
        }

        $entryRecord = $manifest[$entry];
        $script = $this->assetUrl($this->manifestFile($entryRecord, $entry));
        $imports = [];
        $styles = [];
        $visited = [];
        $this->collectDependencies($entryRecord, $manifest, $visited, $imports, $styles);

        $tags = [];
        foreach (array_keys($imports) as $import) {
            $tags[] = sprintf(
                '<link rel="modulepreload" href="%s">',
                htmlspecialchars($this->assetUrl($import), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            );
        }
        foreach (array_keys($styles) as $style) {
            $tags[] = sprintf(
                '<link rel="stylesheet" href="%s">',
                htmlspecialchars($this->assetUrl($style), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            );
        }
        $tags[] = sprintf(
            '<script type="module" src="%s"></script>',
            htmlspecialchars($script, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        );

        return implode("\n", $tags);
    }

    private function collectDependencies(
        array $record,
        array $manifest,
        array &$visited,
        array &$imports,
        array &$styles
    ): void {
        $cssFiles = $record['css'] ?? [];
        if (!is_array($cssFiles)) {
            throw new MachinjiriException('Frontend manifest CSS files must be an array.');
        }
        foreach ($cssFiles as $style) {
            $styles[$this->normalizeManifestFile($style)] = true;
        }

        $importKeys = $record['imports'] ?? [];
        if (!is_array($importKeys)) {
            throw new MachinjiriException('Frontend manifest imports must be an array.');
        }
        foreach ($importKeys as $importKey) {
            if (!is_string($importKey) || !isset($manifest[$importKey]) || !is_array($manifest[$importKey])) {
                throw new MachinjiriException('Frontend manifest references an unknown imported module.');
            }
            if (isset($visited[$importKey])) {
                continue;
            }

            $visited[$importKey] = true;
            $importRecord = $manifest[$importKey];
            $imports[$this->manifestFile($importRecord, $importKey)] = true;
            $this->collectDependencies($importRecord, $manifest, $visited, $imports, $styles);
        }
    }

    private function manifestFile(array $record, string $key): string
    {
        if (!isset($record['file']) || !is_string($record['file'])) {
            throw new MachinjiriException(sprintf('Frontend manifest entry "%s" has no output file.', $key));
        }

        return $this->normalizeManifestFile($record['file']);
    }

    private function normalizeEntry(string $entry): string
    {
        $entry = ltrim(str_replace('\\', '/', trim($entry)), '/');
        if ($entry === '' || str_contains($entry, "\0")
            || in_array('..', explode('/', $entry), true)
        ) {
            throw new MachinjiriException('Invalid frontend entry path.');
        }

        return $entry;
    }

    private function normalizeManifestFile(mixed $file): string
    {
        if (!is_string($file) || $file === '' || str_contains($file, "\0")
            || str_starts_with($file, '/') || in_array('..', explode('/', $file), true)
        ) {
            throw new MachinjiriException('Frontend manifest contains an invalid output path.');
        }

        return $file;
    }

    private function assetUrl(string $file): string
    {
        return '/build/' . str_replace('%2F', '/', rawurlencode($this->normalizeManifestFile($file)));
    }
}
