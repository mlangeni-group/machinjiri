<?php

namespace Mlangeni\Machinjiri\Core\Views\Services;

use Mlangeni\Machinjiri\Core\Views\Config\ViewConfig;
use Mlangeni\Machinjiri\Core\Views\Contracts\ViewCompilerInterface;
use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;

class ViewRenderer
{
    protected ViewCompilerInterface $compiler;
    protected ?string $compilerFingerprint = null;

    protected array $extensionMap = [
        'view'     => '.view.php',
        'layout'   => '.layout.php',
        'fragment' => '.frag.php',
    ];

    public function __construct(ViewCompilerInterface $compiler)
    {
        $this->compiler = $compiler;
    }

    /**
     * Resolve a view name to an absolute source path, guarding
     * against path traversal.
     */
    public function resolveViewPath(string $view, string $type): ?string
    {
        $ext = $this->extensionMap[$type] ?? $this->extensionMap['view'];

        // Namespaced view: vendor::path.to.view
        if (strpos($view, '::') !== false) {
            [$namespace, $name] = explode('::', $view, 2);
            if (!isset(ViewConfig::$namespaces[$namespace])) {
                return null;
            }
            $root = ViewConfig::$namespaces[$namespace];
            $rel  = str_replace('.', DIRECTORY_SEPARATOR, $name) . $ext;
            return $this->safeResolve($root, $rel);
        }

        $root = ViewConfig::getBasePath();
        $rel  = str_replace('.', DIRECTORY_SEPARATOR, $view) . $ext;
        return $this->safeResolve($root, $rel);
    }

    /**
     * Join $root and $rel, then verify the real path stays under $root.
     */
    protected function safeResolve(string $root, string $rel): ?string
    {
        $candidate = $root . $rel;
        if (!is_file($candidate)) {
            return null;
        }

        $realRoot = realpath($root);
        $realFile = realpath($candidate);

        if ($realRoot === false || $realFile === false) {
            return null;
        }

        // Ensure the resolved file is inside the root.
        $realRoot = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strncmp($realFile, $realRoot, strlen($realRoot)) !== 0) {
            throw new MachinjiriException("View path escapes base directory: {$candidate}");
        }

        return $realFile;
    }

    public function getCacheFilePath(string $sourcePath, ?string $fingerprint = null): string
    {
        $suffix = $fingerprint === null ? '' : '.' . $fingerprint;
        return ViewConfig::getCachePath() . md5($sourcePath) . $suffix . '.php';
    }

    /**
     * Compile (if needed) and execute a view, returning its output.
     */
    public function compileAndInclude(string $view, string $type, array $data): string
    {
        $cacheFile = $this->prepareCacheFile($view, $type);
        return $this->evaluate($cacheFile, $data, $view);
    }

    public function canStream(string $view): bool
    {
        $sourcePath = $this->resolveViewPath($view, 'view');
        if ($sourcePath === null) {
            throw new MachinjiriException("View file not found: {$view} (type: view)");
        }

        $content = file_get_contents($sourcePath);
        if ($content === false) {
            throw new MachinjiriException("Unable to read view source: {$sourcePath}");
        }

        return preg_match('/@|<%|\\bView\\s*::/i', $content) !== 1;
    }

    public function streamAndInclude(
        string $view,
        string $type,
        array $data,
        callable $write,
        int $chunkSize
    ): void {
        $cacheFile = $this->prepareCacheFile($view, $type);
        $this->evaluateTo($cacheFile, $data, $view, $write, $chunkSize);
    }

    protected function prepareCacheFile(string $view, string $type): string
    {
        $sourcePath = $this->resolveViewPath($view, $type);
        if (!$sourcePath) {
            throw new MachinjiriException("View file not found: {$view} (type: {$type})");
        }

        $cachePath = ViewConfig::getCachePath();
        if (!is_dir($cachePath) && !mkdir($cachePath, 0755, true) && !is_dir($cachePath)) {
            throw new MachinjiriException("Unable to create view cache directory: {$cachePath}");
        }

        $content = file_get_contents($sourcePath);
        if ($content === false) {
            throw new MachinjiriException("Unable to read view source: {$sourcePath}");
        }

        $fingerprint = $this->fingerprintContent($content);
        $cacheFile = $this->getCacheFilePath($sourcePath, $fingerprint);
        if ($this->needsCompile($cacheFile)) {
            $this->compileToCache($sourcePath, $cacheFile, $content);
        }

        return $cacheFile;
    }

    protected function needsCompile(string $cache): bool
    {
        return !is_file($cache);
    }

    /**
     * Compile the source and atomically publish the cache file.
     */
    protected function compileToCache(string $source, string $cache, string $content): void
    {
        $compiled = $this->compiler->compile($content, $source);

        $tmp = $cache . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($tmp, $compiled, LOCK_EX) === false) {
            @unlink($tmp);
            throw new MachinjiriException("Unable to write view cache: {$tmp}");
        }

        if (!@rename($tmp, $cache)) {
            @unlink($tmp);
            throw new MachinjiriException("Unable to publish view cache: {$cache}");
        }

        @chmod($cache, 0644);
    }

    protected function fingerprintContent(string $content): string
    {
        if ($this->compilerFingerprint === null) {
            $reflection = new \ReflectionClass($this->compiler);
            $compilerFile = $reflection->getFileName();
            $compilerHash = $compilerFile !== false && is_file($compilerFile)
                ? (hash_file('sha256', $compilerFile) ?: '')
                : '';

            $this->compilerFingerprint = hash(
                'sha256',
                get_class($this->compiler)
                    . "\0"
                    . PHP_VERSION_ID
                    . "\0"
                    . $compilerHash
            );
        }

        $directiveVersion = $this->compiler instanceof ViewCompiler
            ? $this->compiler->cacheVersion()
            : '';

        return hash(
            'sha256',
            "view-cache-v2\0" . $this->compilerFingerprint . "\0"
                . $directiveVersion . "\0" . $content
        );
    }

    /**
     * Evaluate a compiled view file with the given data.
     *
     * Internal variables are prefixed with __ to avoid clashing with
     * template variables. EXTR_OVERWRITE lets templates intentionally
     * shadow extracted values, which matches Blade-style behaviour.
     */
    protected function evaluate(
        string $__viewCacheFile,
        array $__viewData,
        string $__viewName
    ): string
    {
        return (function (string $__viewCacheFile, array $__viewData, string $__viewName): string {
            extract($__viewData, EXTR_OVERWRITE);

            ob_start();
            $bufferLevel = ob_get_level();
            try {
                include $__viewCacheFile;
            } catch (\ParseError $exception) {
                while (ob_get_level() >= $bufferLevel) {
                    ob_end_clean();
                }
                throw new MachinjiriException(
                    "Invalid compiled template for view '{$__viewName}': {$exception->getMessage()}",
                    0,
                    $exception
                );
            } catch (\Throwable $e) {
                while (ob_get_level() >= $bufferLevel) {
                    ob_end_clean();
                }
                throw $e;
            }
            if (ob_get_level() < $bufferLevel) {
                throw new MachinjiriException(
                    "View '{$__viewName}' closed an output buffer owned by the renderer"
                );
            }
            while (ob_get_level() > $bufferLevel) {
                $nested = ob_get_clean();
                if ($nested === false) {
                    throw new MachinjiriException("Unable to close nested output buffer in view '{$__viewName}'");
                }
                echo $nested;
            }
            return (string) ob_get_clean();
        })($__viewCacheFile, $__viewData, $__viewName);
    }

    protected function evaluateTo(
        string $cacheFile,
        array $data,
        string $view,
        callable $write,
        int $chunkSize
    ): void {
        (function (
            string $__viewCacheFile,
            array $__viewData,
            string $__viewName,
            callable $__viewWrite,
            int $__viewChunkSize
        ): void {
            extract($__viewData, EXTR_OVERWRITE);
            ob_start(
                static function (string $chunk, int $phase) use ($__viewWrite, $__viewChunkSize): string {
                    if (($phase & PHP_OUTPUT_HANDLER_CLEAN) === 0 && $chunk !== '') {
                        for ($offset = 0, $length = strlen($chunk); $offset < $length; $offset += $__viewChunkSize) {
                            $__viewWrite(substr($chunk, $offset, $__viewChunkSize));
                        }
                    }
                    return '';
                },
                $__viewChunkSize
            );
            $bufferLevel = ob_get_level();

            try {
                include $__viewCacheFile;
                if (ob_get_level() < $bufferLevel) {
                    throw new MachinjiriException(
                        "View '{$__viewName}' closed an output buffer owned by the renderer"
                    );
                }
                while (ob_get_level() > $bufferLevel) {
                    $nested = ob_get_clean();
                    if ($nested === false) {
                        throw new MachinjiriException(
                            "Unable to close nested output buffer in view '{$__viewName}'"
                        );
                    }
                    echo $nested;
                }
                ob_end_flush();
            } catch (\Throwable $exception) {
                while (ob_get_level() >= $bufferLevel) {
                    ob_end_clean();
                }
                if ($exception instanceof \ParseError) {
                    throw new MachinjiriException(
                        "Invalid compiled template for view '{$__viewName}': {$exception->getMessage()}",
                        0,
                        $exception
                    );
                }
                throw $exception;
            }
        })($cacheFile, $data, $view, $write, $chunkSize);
    }

    // ---------------------------------------------------------------------
    // Cache management (view:clear / view:cache)
    // ---------------------------------------------------------------------

    public function clearCache(): int
    {
        $dir = ViewConfig::getCachePath();
        if (!is_dir($dir)) {
            return 0;
        }

        $count = 0;
        foreach (glob($dir . '*.php') ?: [] as $file) {
            if (@unlink($file)) {
                $count++;
            }
        }
        foreach (glob($dir . 'fragments' . DIRECTORY_SEPARATOR . '*.html') ?: [] as $file) {
            if (@unlink($file)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Recursively compile every view under the configured base path.
     * Returns the number of compiled files.
     */
    public function warmCache(?string $subPath = null): int
    {
        $base = rtrim(ViewConfig::getBasePath(), '/\\') . DIRECTORY_SEPARATOR;
        if ($subPath !== null) {
            $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, trim($subPath, '/\\'));
            $root = realpath($base . $relative);
            if ($root === false || !is_dir($root)) {
                return 0;
            }

            $realBase = realpath($base);
            if ($realBase === false) {
                return 0;
            }
            $realBase = rtrim($realBase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (strncmp($root, $realBase, strlen($realBase)) !== 0) {
                return 0;
            }
        } else {
            $root = $base;
        }

        if (!is_dir($root)) {
            return 0;
        }

        $count = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            if (!preg_match('/\.(view|layout|frag)\.php$/', $file->getFilename())) {
                continue;
            }
            $source = $file->getPathname();
            $content = file_get_contents($source);
            if ($content === false) {
                throw new MachinjiriException("Unable to read view source: {$source}");
            }
            $fingerprint = $this->fingerprintContent($content);
            $cache = $this->getCacheFilePath($source, $fingerprint);
            if ($this->needsCompile($cache)) {
                $this->compileToCache($source, $cache, $content);
                $count++;
            }
        }

        return $count;
    }
}