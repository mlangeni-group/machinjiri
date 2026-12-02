<?php

namespace Mlangeni\Machinjiri\Core\Views;

use Mlangeni\Machinjiri\Core\Exceptions\ViewEngineException;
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
    protected ?string $layout = null;
    protected array $sections = [];
    protected array $parentSections = [];
    protected array $sectionStack = [];
    protected int $renderDepth = 0;
    protected int $includeDepth = 0;
    protected array $openStacks = [];
    protected array $openOutputBuffers = [];

    // =====================================================================
    // Static API
    // =====================================================================

    public static function share(array|string $key, mixed $value = null): void
    {
        ViewConfig::share($key, $value);
    }

    public static function composer(string $view, callable $callback): void
    {
        ViewConfig::composer($view, $callback);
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

    public static function make(string $view, array $data = []): self
    {
        return new self($view, $data);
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

    public static function yield(string $name): void
    {
        self::getCurrentInstance()->yieldInternal($name);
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

    public function __construct(string $view, array $data = [])
    {
        $this->view = $view;
        $this->data = array_merge(ViewConfig::$shared, $data);
    }

    public function render(): string
    {
        if ($this->renderDepth >= self::MAX_RENDER_DEPTH) {
            throw new ViewEngineException("Max render depth exceeded for view: {$this->view}");
        }
        if ($this->renderDepth === 0) {
            ViewConfig::flushStacks();
        }
        $this->renderDepth++;

        self::$instanceStack[] = $this;
        try {
            // Run view composer if registered.
            if (isset(ViewConfig::$composers[$this->view])) {
                (ViewConfig::$composers[$this->view])($this);
            }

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
                $content = $this->getRenderer()->compileAndInclude(
                    $this->layout,
                    'layout',
                    $layoutData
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

    public function with(string $key, mixed $value): self
    {
        $this->data[$key] = $value;
        return $this;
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
        $this->openOutputBuffers[] = ['kind' => 'section', 'name' => $name];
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
        $name = array_pop($this->sectionStack);
        $content = '';
        if (ob_get_level() > 0) {
            $content = (string) ob_get_clean();
        }
        $this->sections[$name] = $content;
        array_pop($this->openOutputBuffers);
    }

    protected function yieldInternal(string $name): void
    {
        print $this->sections[$name] ?? '';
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
        $merged = array_merge(ViewConfig::$shared, $this->data, $data);

        // Fragments must not open sections that the parent doesn't close.
        $stackBefore = $this->sectionStack;

        try {
            echo $this->getRenderer()->compileAndInclude($view, 'fragment', $merged);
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
        ViewConfig::ensureStack($name);
        $this->openStacks[] = ['name' => $name, 'mode' => 'push'];
        ob_start();
        $this->openOutputBuffers[] = ['kind' => 'push', 'name' => $name];
    }

    protected function endPushInternal(): void
    {
        if (empty($this->openStacks)) {
            return;
        }
        $op = array_pop($this->openStacks);
        if (empty($this->openOutputBuffers) || $this->openOutputBuffers[count($this->openOutputBuffers) - 1]['kind'] !== 'push') {
            throw new ViewEngineException('Unbalanced @push/@endpush directives');
        }
        array_pop($this->openOutputBuffers);
        $content = ob_get_level() > 0 ? (string) ob_get_clean() : '';
        ViewConfig::$stacks[$op['name']]['push'][] = $content;
    }

    protected function prependInternal(string $name): void
    {
        ViewConfig::ensureStack($name);
        $this->openStacks[] = ['name' => $name, 'mode' => 'prepend'];
        ob_start();
        $this->openOutputBuffers[] = ['kind' => 'prepend', 'name' => $name];
    }

    protected function endPrependInternal(): void
    {
        if (empty($this->openStacks)) {
            return;
        }
        $op = array_pop($this->openStacks);
        if (empty($this->openOutputBuffers) || $this->openOutputBuffers[count($this->openOutputBuffers) - 1]['kind'] !== 'prepend') {
            throw new ViewEngineException('Unbalanced @prepend/@endprepend directives');
        }
        array_pop($this->openOutputBuffers);
        $content = ob_get_level() > 0 ? (string) ob_get_clean() : '';
        array_unshift(ViewConfig::$stacks[$op['name']]['prepend'], $content);
    }

    protected function stackInternal(string $name): void
    {
        ViewConfig::ensureStack($name);
        $stack = ViewConfig::$stacks[$name];
        echo implode('', $stack['prepend']);
        echo implode('', $stack['push']);
    }

    protected function closeDanglingOutputBuffer(): void
    {
        if (empty($this->openOutputBuffers)) {
            return;
        }

        $buffer = array_pop($this->openOutputBuffers);
        if ($buffer['kind'] === 'section') {
            array_pop($this->sectionStack);
        } else {
            array_pop($this->openStacks);
        }
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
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
        try {
            return self::getRenderer()->resolveViewPath($view, $type) !== null;
        } catch (\Throwable) {
            return false;
        }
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