<?php

namespace Mlangeni\Machinjiri\Core\Views;

use Mlangeni\Machinjiri\Core\Exceptions\ViewEngineException;
use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;
use Mlangeni\Machinjiri\Core\Views\Config\ViewConfig;
use Mlangeni\Machinjiri\Core\Views\Services\AssetManager;
use Mlangeni\Machinjiri\Core\Views\Services\ViewCompiler;
use Mlangeni\Machinjiri\Core\Views\Services\ViewRenderer;

class View
{
    /** Maximum nesting depth for render() to protect against recursion. */
    protected const MAX_RENDER_DEPTH = 50;

    /** Active view stack (for nesting). */
    protected static array $instanceStack = [];

    /** Service instances (lazy-loaded). */
    protected static ?AssetManager $assetManager = null;
    protected static ?ViewRenderer $renderer = null;

    // ---------------------------------------------------------------------
    // Instance state
    // ---------------------------------------------------------------------

    protected string $view;
    protected array $data;
    protected array $localData;
    protected ?string $layout = null;
    protected array $sections = [];
    protected array $parentSections = [];
    protected array $sectionStack = [];
    protected int $renderDepth = 0;
    protected int $includeDepth = 0;
    protected array $openStacks = [];
    protected array $openOutputBuffers = [];
    protected array $stacks = [];
    protected ViewContext $context;
    protected array $componentStack = [];

    // =====================================================================
    // Static API
    // =====================================================================

    public static function share(array|string $key, mixed $value = null): void
    {
        if (empty(self::$instanceStack)) {
            ViewConfig::share($key, $value);
            return;
        }

        $instance = end(self::$instanceStack);
        $instance->context->share($key, $value);
        $instance->data = array_merge(
            $instance->data,
            is_array($key) ? $key : [$key => $value]
        );
    }

    public static function composer(string $view, callable $callback): void
    {
        if (empty(self::$instanceStack)) {
            ViewConfig::composer($view, $callback);
            return;
        }

        end(self::$instanceStack)->context->composer($view, $callback);
    }

    public static function directive(string $name, callable $compiler): void
    {
        ViewCompiler::registerGlobalDirective($name, $compiler);
    }

    public static function setLocale(string $locale): void
    {
        if (empty(self::$instanceStack)) {
            ViewConfig::$locale = $locale;
            return;
        }

        end(self::$instanceStack)->context->setLocale($locale);
    }

    public static function setTranslations(array $translations): void
    {
        if (empty(self::$instanceStack)) {
            ViewConfig::$translations = $translations;
            return;
        }

        end(self::$instanceStack)->context->setTranslations($translations);
    }

    public static function translate(string $key, array $replace = []): string
    {
        if (!empty(self::$instanceStack)) {
            return end(self::$instanceStack)->context->translate($key, $replace);
        }

        return (new ViewContext([], ViewConfig::$locale, ViewConfig::$translations))
            ->translate($key, $replace);
    }

    public static function translateChoice(
        string $key,
        int|float $count,
        array $replace = []
    ): string {
        if (!empty(self::$instanceStack)) {
            return end(self::$instanceStack)->context->translateChoice($key, $count, $replace);
        }

        return (new ViewContext([], ViewConfig::$locale, ViewConfig::$translations))
            ->translateChoice($key, $count, $replace);
    }

    public static function json(mixed $value, int $flags = 0): string
    {
        return json_encode(
            $value,
            $flags
                | JSON_HEX_TAG
                | JSON_HEX_AMP
                | JSON_HEX_APOS
                | JSON_HEX_QUOT
                | JSON_THROW_ON_ERROR
                | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    public static function escape(mixed $value): string
    {
        if ($value instanceof HtmlString) {
            return $value->toHtml();
        }

        return htmlspecialchars(
            (string) $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }

    public static function addNamespace(string $namespace, string $path): void
    {
        ViewConfig::addNamespace($namespace, $path);
    }

    public static function setAssetsPath(string $path): void
    {
        self::getAssetManager()->setAssetsPath($path);
    }

    public static function setAssetsUrl(string $url): void
    {
        self::getAssetManager()->setAssetsUrl($url);
    }

    public static function setAssetManifest(string $path): void
    {
        self::getAssetManager()->setManifestPath($path);
    }

    public static function setCspNonce(?string $nonce): void
    {
        if (empty(self::$instanceStack)) {
            ViewConfig::$cspNonce = $nonce;
            return;
        }

        end(self::$instanceStack)->context->setCspNonce($nonce);
    }

    public static function currentCspNonce(): ?string
    {
        if (!empty(self::$instanceStack)) {
            return end(self::$instanceStack)->context->cspNonce();
        }

        return ViewConfig::$cspNonce;
    }

    public static function currentLocale(): string
    {
        if (!empty(self::$instanceStack)) {
            return end(self::$instanceStack)->context->locale();
        }

        return ViewConfig::$locale;
    }

    public static function assetEntry(string $entry): string
    {
        return self::getAssetManager()->entry($entry);
    }

    public static function asset(string $path): string
    {
        return self::getAssetManager()->asset($path);
    }

    public static function style(string $path, array $attributes = []): string
    {
        return self::getAssetManager()->style($path, $attributes);
    }

    public static function script(string $path, array $attributes = []): string
    {
        return self::getAssetManager()->script($path, $attributes);
    }

    public static function make(string $view, array $data = [], ?ViewContext $context = null): self
    {
        if ($context === null && !empty(self::$instanceStack)) {
            $context = end(self::$instanceStack)->context;
        }

        return new self($view, $data, $context);
    }

    // ---- Section / layout directives -----------------------------------

    public static function section(string $name, ?string $content = null): void
    {
        self::getCurrentInstance()->sectionInternal($name, $content);
    }

    public static function endSection(): void
    {
        self::getCurrentInstance()->endSectionInternal();
    }

    public static function yield(string $name, mixed $default = ''): void
    {
        self::getCurrentInstance()->yieldInternal($name, $default);
    }

    public static function extend(string $layout): void
    {
        self::getCurrentInstance()->extendInternal($layout);
    }

    public static function parent(): void
    {
        self::getCurrentInstance()->parentInternal();
    }

    public static function include(string $view, array $data = []): void
    {
        self::getCurrentInstance()->includeInternal($view, $data);
    }

    public static function hasSection(string $name): bool
    {
        return self::getCurrentInstance()->hasSectionInternal($name);
    }

    public static function getSection(string $name): string
    {
        return self::getCurrentInstance()->getSectionInternal($name);
    }

    // ---- Stacks ---------------------------------------------------------

    public static function push(string $name): void
    {
        self::getCurrentInstance()->pushInternal($name);
    }

    public static function endPush(): void
    {
        self::getCurrentInstance()->endPushInternal();
    }

    public static function prepend(string $name): void
    {
        self::getCurrentInstance()->prependInternal($name);
    }

    public static function endPrepend(): void
    {
        self::getCurrentInstance()->endPrependInternal();
    }

    public static function stack(string $name): void
    {
        self::getCurrentInstance()->stackInternal($name);
    }

    public static function startComponent(string $view, array $data = []): void
    {
        self::getCurrentInstance()->startComponentInternal($view, $data);
    }

    public static function endComponent(): void
    {
        self::getCurrentInstance()->endComponentInternal();
    }

    public static function startSlot(string $name): void
    {
        self::getCurrentInstance()->startSlotInternal($name);
    }

    public static function endSlot(): void
    {
        self::getCurrentInstance()->endSlotInternal();
    }

    public static function rememberFragment(
        string $key,
        int $ttl,
        callable $render,
        array $varyBy
    ): HtmlString {
        return self::getCurrentInstance()->rememberFragmentInternal($key, $ttl, $render, $varyBy);
    }

    // ---- Cache management ----------------------------------------------

    public static function clearCache(): int
    {
        return self::getRenderer()->clearCache();
    }

    public static function warmCache(?string $subPath = null): int
    {
        return self::getRenderer()->warmCache($subPath);
    }

    // =====================================================================
    // Instance
    // =====================================================================

    public function __construct(string $view, array $data = [], ?ViewContext $context = null)
    {
        $this->view = $view;
        $this->localData = $data;
        $this->context = $context ?? new ViewContext(
            [],
            ViewConfig::$locale,
            ViewConfig::$translations,
            ViewConfig::$cspNonce
        );
        $this->data = array_merge(
            ViewConfig::$shared,
            $this->context->sharedData(),
            $this->localData
        );
    }

    public function render(): string
    {
        if ($this->renderDepth >= self::MAX_RENDER_DEPTH) {
            throw new ViewEngineException("Max render depth exceeded for view: {$this->view}");
        }
        if ($this->renderDepth === 0) {
            $this->prepareRender();
        }
        $this->renderDepth++;

        self::$instanceStack[] = $this;
        try {
            $this->runComposers($this);

            // Capture main view content.
            $content = $this->getRenderer()->compileAndInclude(
                $this->view,
                'view',
                $this->data
            );

            // Apply layout if one was declared via @extend.
            if ($this->layout !== null) {
                if (!isset($this->sections['content'])) {
                    $this->sections['content'] = $content;
                }

                // Merge fresh shared data (in case share() ran mid-render).
                $layoutData = array_merge(ViewConfig::$shared, $this->data);
                $layoutView = new self($this->layout, $layoutData, $this->context);
                $layoutView->runComposers($layoutView);
                $content = $this->getRenderer()->compileAndInclude(
                    $this->layout,
                    'layout',
                    $layoutView->data
                );
            }

            return $content;
        } finally {
            // Close output buffers in reverse-opening order.
            while (!empty($this->openOutputBuffers)) {
                $this->closeDanglingOutputBuffer();
            }
            array_pop(self::$instanceStack);
            $this->renderDepth--;
        }
    }

    public function renderTo(callable $write, int $chunkSize = 8192): void
    {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('Render chunk size must be greater than zero');
        }
        if ($this->renderDepth >= self::MAX_RENDER_DEPTH) {
            throw new ViewEngineException("Max render depth exceeded for view: {$this->view}");
        }

        if (!$this->getRenderer()->canStream($this->view)) {
            $output = $this->render();
            for ($offset = 0, $length = strlen($output); $offset < $length; $offset += $chunkSize) {
                $write(substr($output, $offset, $chunkSize));
            }
            return;
        }

        if ($this->renderDepth === 0) {
            $this->prepareRender();
        }
        $this->renderDepth++;
        self::$instanceStack[] = $this;

        try {
            $this->runComposers($this);
            $this->getRenderer()->streamAndInclude(
                $this->view,
                'view',
                $this->data,
                $write,
                $chunkSize
            );
        } finally {
            while (!empty($this->openOutputBuffers)) {
                $this->closeDanglingOutputBuffer();
            }
            array_pop(self::$instanceStack);
            $this->renderDepth--;
        }
    }

    protected function prepareRender(): void
    {
        $this->data = array_merge(
            ViewConfig::$shared,
            $this->context->sharedData(),
            $this->localData
        );
        $this->sections = [];
        $this->parentSections = [];
        $this->sectionStack = [];
        $this->openStacks = [];
        $this->openOutputBuffers = [];
        $this->stacks = [];
        $this->componentStack = [];
        $this->layout = null;
    }

    public function with(string $key, mixed $value): self
    {
        $this->localData[$key] = $value;
        $this->data[$key] = $value;
        return $this;
    }

    public function withContext(ViewContext $context): self
    {
        $this->context = $context;
        $this->data = array_merge(
            ViewConfig::$shared,
            $context->sharedData(),
            $this->localData
        );
        return $this;
    }

    protected function runComposers(self $view): void
    {
        foreach (ViewConfig::$composers as $pattern => $composer) {
            if ($pattern === $view->view || $this->matchesViewPattern($pattern, $view->view)) {
                $composer($view);
            }
        }

        foreach ($view->context->composersFor($view->view) as $composer) {
            $composer($view);
        }
    }

    protected function matchesViewPattern(string $pattern, string $view): bool
    {
        if (!str_contains($pattern, '*')) {
            return false;
        }

        $regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/D';
        return preg_match($regex, $view) === 1;
    }

    public function display(): void
    {
        try {
            print $this->render();
        } catch (ViewEngineException $e) {
            $e->show();
        } catch (\Throwable $e) {
            // Never leak raw errors in production; log and show generic.
            error_log((string)$e);
            http_response_code(500);
            print '<!-- Internal view error -->';
        }
    }

    public function __toString(): string
    {
        try {
            return $this->render();
        } catch (\Throwable $e) {
            error_log('[View::__toString] ' . $e->getMessage());
            return '<!-- View render error -->';
        }
    }

    // =====================================================================
    // Internal instance methods (used by static wrappers)
    // =====================================================================

    protected function sectionInternal(string $name, ?string $content = null): void
    {
        if ($content !== null) {
            $this->sections[$name] = $content;
            return;
        }

        // Preserve parent content when re-opening a section (@parent).
        if (isset($this->sections[$name])) {
            $this->parentSections[$name] = $this->sections[$name];
        }

        $this->sectionStack[] = $name;
        ob_start();
        $this->openOutputBuffers[] = [
            'kind' => 'section',
            'name' => $name,
            'level' => ob_get_level(),
        ];
    }

    protected function endSectionInternal(): void
    {
        if (empty($this->sectionStack)) {
            // Nothing to close; be forgiving if called from cleanup.
            return;
        }
        if (empty($this->openOutputBuffers)
            || $this->openOutputBuffers[count($this->openOutputBuffers) - 1]['kind'] !== 'section'
        ) {
            throw new ViewEngineException('Unbalanced section/stack directives');
        }
        $buffer = array_pop($this->openOutputBuffers);
        $name = array_pop($this->sectionStack);
        $content = $this->captureOutputBuffer($buffer['level']);
        $this->sections[$name] = $content;
    }

    protected function yieldInternal(string $name, mixed $default = ''): void
    {
        print $this->sections[$name] ?? $default;
    }

    protected function extendInternal(string $layout): void
    {
        $layout = trim($layout, '\'"');
        if ($layout === '' || strpos($layout, '..') !== false) {
            throw new ViewEngineException("Invalid layout name: {$layout}");
        }
        $this->layout = $layout;
    }

    protected function parentInternal(): void
    {
        $name = end($this->sectionStack) ?: null;
        if ($name === null) {
            throw new ViewEngineException('@parent must be used inside a section');
        }
        echo $this->parentSections[$name] ?? '';
    }

    protected function includeInternal(string $view, array $data = []): void
    {
        $view = trim($view, '\'"');
        if ($this->includeDepth >= self::MAX_RENDER_DEPTH) {
            throw new ViewEngineException("Max include depth exceeded for view: {$view}");
        }
        $this->includeDepth++;

        // Fresh shared data + parent data + explicit overrides.
        $merged = array_merge(
            ViewConfig::$shared,
            $this->context->sharedData(),
            $this->data,
            $data
        );

        // Fragments must not open sections that the parent doesn't close.
        $stackBefore = $this->sectionStack;

        try {
            $fragment = new self($view, $merged, $this->context);
            $this->runComposers($fragment);
            echo $this->getRenderer()->compileAndInclude($view, 'fragment', $fragment->data);
        } finally {
            // If a fragment left sections open, close them and warn.
            if (count($this->sectionStack) > count($stackBefore)) {
                $dangling = array_slice($this->sectionStack, count($stackBefore));
                error_log('[View] Fragment opened sections without closing them: '
                        . implode(', ', $dangling));
                while (count($this->sectionStack) > count($stackBefore)) {
                    $this->endSectionInternal();
                }
            }
            $this->includeDepth--;
        }
    }

    protected function hasSectionInternal(string $name): bool
    {
        return isset($this->sections[$name]) && $this->sections[$name] !== '';
    }

    protected function getSectionInternal(string $name): string
    {
        return $this->sections[$name] ?? '';
    }

    // ---- Stacks ---------------------------------------------------------

    protected function pushInternal(string $name): void
    {
        $this->ensureStack($name);
        $this->openStacks[] = ['name' => $name, 'mode' => 'push'];
        ob_start();
        $this->openOutputBuffers[] = ['kind' => 'push', 'name' => $name, 'level' => ob_get_level()];
    }

    protected function endPushInternal(): void
    {
        if (empty($this->openStacks)) {
            return;
        }
        if (empty($this->openOutputBuffers)
            || end($this->openOutputBuffers)['kind'] !== 'push'
        ) {
            throw new ViewEngineException('Unbalanced @push/@endpush directives');
        }
        $buffer = array_pop($this->openOutputBuffers);
        $op = array_pop($this->openStacks);
        $content = $this->captureOutputBuffer($buffer['level']);
        $this->stacks[$op['name']]['push'][] = $content;
    }

    protected function prependInternal(string $name): void
    {
        $this->ensureStack($name);
        $this->openStacks[] = ['name' => $name, 'mode' => 'prepend'];
        ob_start();
        $this->openOutputBuffers[] = ['kind' => 'prepend', 'name' => $name, 'level' => ob_get_level()];
    }

    protected function endPrependInternal(): void
    {
        if (empty($this->openStacks)) {
            return;
        }
        if (empty($this->openOutputBuffers)
            || end($this->openOutputBuffers)['kind'] !== 'prepend'
        ) {
            throw new ViewEngineException('Unbalanced @prepend/@endprepend directives');
        }
        $buffer = array_pop($this->openOutputBuffers);
        $op = array_pop($this->openStacks);
        $content = $this->captureOutputBuffer($buffer['level']);
        array_unshift($this->stacks[$op['name']]['prepend'], $content);
    }

    protected function stackInternal(string $name): void
    {
        $this->ensureStack($name);
        $stack = $this->stacks[$name];
        echo implode('', $stack['prepend']);
        echo implode('', $stack['push']);
    }

    protected function ensureStack(string $name): void
    {
        if (!isset($this->stacks[$name])) {
            $this->stacks[$name] = ['push' => [], 'prepend' => []];
        }
    }

    protected function rememberFragmentInternal(
        string $key,
        int $ttl,
        callable $render,
        array $varyBy
    ): HtmlString {
        if ($key === '' || $ttl < 0) {
            throw new \InvalidArgumentException('Fragment cache requires a key and a non-negative TTL');
        }

        try {
            $vary = json_encode($varyBy, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $exception) {
            throw new ViewEngineException(
                'Fragment cache variation data must be JSON serializable',
                previous: $exception
            );
        }

        $cacheDirectory = rtrim(ViewConfig::getCachePath(), '/\\')
            . DIRECTORY_SEPARATOR
            . 'fragments'
            . DIRECTORY_SEPARATOR;
        if (!is_dir($cacheDirectory)
            && !mkdir($cacheDirectory, 0755, true)
            && !is_dir($cacheDirectory)
        ) {
            throw new MachinjiriException("Unable to create fragment cache directory: {$cacheDirectory}");
        }

        $cacheKey = hash(
            'sha256',
            $key . "\0" . self::currentLocale() . "\0"
                . (self::currentCspNonce() ?? '') . "\0" . $vary
        );
        $cacheFile = $cacheDirectory . $cacheKey . '.html';
        clearstatcache(true, $cacheFile);

        if ($ttl > 0 && is_file($cacheFile)) {
            $modified = filemtime($cacheFile);
            if ($modified !== false && $modified + $ttl >= time()) {
                $cached = file_get_contents($cacheFile);
                if ($cached === false) {
                    throw new MachinjiriException("Unable to read fragment cache: {$cacheFile}");
                }
                return new HtmlString($cached);
            }
        }

        $content = $render();
        if (!is_string($content)) {
            throw new ViewEngineException('Fragment cache callback must return a string');
        }
        if ($ttl === 0) {
            return new HtmlString($content);
        }

        $temporary = $cacheFile . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($temporary, $content, LOCK_EX) === false) {
            @unlink($temporary);
            throw new MachinjiriException("Unable to write fragment cache: {$temporary}");
        }
        if (!@rename($temporary, $cacheFile)) {
            @unlink($temporary);
            throw new MachinjiriException("Unable to publish fragment cache: {$cacheFile}");
        }
        @chmod($cacheFile, 0644);

        return new HtmlString($content);
    }

    protected function startComponentInternal(string $view, array $data): void
    {
        $this->componentStack[] = [
            'view' => trim($view, '\'"'),
            'data' => $data,
            'slots' => [],
            'default' => '',
            'currentSlot' => null,
        ];
        ob_start();
        $this->openOutputBuffers[] = [
            'kind' => 'component-default',
            'name' => 'default',
            'level' => ob_get_level(),
        ];
    }

    protected function endComponentInternal(): void
    {
        if (empty($this->componentStack)) {
            throw new ViewEngineException('@endcomponent used without @component');
        }
        if (empty($this->openOutputBuffers)
            || end($this->openOutputBuffers)['kind'] !== 'component-default'
        ) {
            throw new ViewEngineException('Unbalanced component/slot directives');
        }

        $buffer = array_pop($this->openOutputBuffers);
        $component = array_pop($this->componentStack);
        $body = $this->captureOutputBuffer($buffer['level']);
        $component['default'] .= $body;
        $component['slots']['default'] = $component['default'];

        $data = array_merge($component['data'], [
            'slot' => new HtmlString($component['default']),
            'slots' => array_map(
                static fn (string $content): HtmlString => new HtmlString($content),
                $component['slots']
            ),
        ]);
        $this->includeInternal($component['view'], $data);
    }

    protected function startSlotInternal(string $name): void
    {
        if (empty($this->componentStack)) {
            throw new ViewEngineException('@slot must be used inside a component');
        }
        if (empty($this->openOutputBuffers)
            || end($this->openOutputBuffers)['kind'] !== 'component-default'
        ) {
            throw new ViewEngineException('Component slots cannot be nested');
        }

        $buffer = array_pop($this->openOutputBuffers);
        $componentIndex = array_key_last($this->componentStack);
        $body = $this->captureOutputBuffer($buffer['level']);
        $this->componentStack[$componentIndex]['default'] .= $body;
        $this->componentStack[$componentIndex]['currentSlot'] = $name;

        ob_start();
        $this->openOutputBuffers[] = [
            'kind' => 'component-slot',
            'name' => $name,
            'level' => ob_get_level(),
        ];
    }

    protected function endSlotInternal(): void
    {
        if (empty($this->componentStack)
            || empty($this->openOutputBuffers)
            || end($this->openOutputBuffers)['kind'] !== 'component-slot'
        ) {
            throw new ViewEngineException('@endslot used without @slot');
        }

        $buffer = array_pop($this->openOutputBuffers);
        $componentIndex = array_key_last($this->componentStack);
        $name = $buffer['name'];
        $content = $this->captureOutputBuffer($buffer['level']);
        $this->componentStack[$componentIndex]['slots'][$name] = $content;
        $this->componentStack[$componentIndex]['currentSlot'] = null;

        ob_start();
        $this->openOutputBuffers[] = [
            'kind' => 'component-default',
            'name' => 'default',
            'level' => ob_get_level(),
        ];
    }

    protected function closeDanglingOutputBuffer(): void
    {
        if (empty($this->openOutputBuffers)) {
            return;
        }

        $buffer = array_pop($this->openOutputBuffers);
        if ($buffer['kind'] === 'section') {
            array_pop($this->sectionStack);
        } elseif ($buffer['kind'] === 'push' || $buffer['kind'] === 'prepend') {
            array_pop($this->openStacks);
        } elseif ($buffer['kind'] === 'component-default') {
            array_pop($this->componentStack);
        }
        $level = $buffer['level'] ?? PHP_INT_MAX;
        while (ob_get_level() >= $level) {
            ob_end_clean();
        }
    }

    protected function captureOutputBuffer(int $level): string
    {
        if (ob_get_level() < $level) {
            return '';
        }

        while (ob_get_level() > $level) {
            $nested = ob_get_clean();
            if ($nested === false) {
                return '';
            }
            echo $nested;
        }

        return (string) ob_get_clean();
    }

    // =====================================================================
    // Service providers (lazy-loaded)
    // =====================================================================    
    protected static function getAssetManager(): AssetManager
    {
        if (self::$assetManager === null) {
            self::$assetManager = new AssetManager();
        }
        return self::$assetManager;
    }

    protected static function getRenderer(): ViewRenderer
    {
        if (self::$renderer === null) {
            self::$renderer = new ViewRenderer(new ViewCompiler());
        }
        return self::$renderer;
    }

    protected static function getCurrentInstance(): self
    {
        if (empty(self::$instanceStack)) {
            throw new ViewEngineException('No active view instance');
        }
        return end(self::$instanceStack);
    }

    // ---------------------------------------------------------------------
    // Used by @includeIf / @includeWhen / @includeUnless
    // ---------------------------------------------------------------------

    /**
     * Check whether a view can be resolved without rendering it.
     */
    public static function viewExists(string $view, string $type = 'view'): bool
    {
        return self::getRenderer()->resolveViewPath($view, $type) !== null;
    }

    // ---------------------------------------------------------------------
    // Used by @show
    // ---------------------------------------------------------------------

    /**
     * Used inside a layout to define a default that a child can override.
     */
    public static function show(): void
    {
        $instance = self::getCurrentInstance();
        $name = end($instance->sectionStack) ?: null;
        $instance->endSectionInternal();
        if ($name !== null) {
            $instance->yieldInternal($name);
        }
    }
}