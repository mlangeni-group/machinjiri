<?php

namespace Mlangeni\Machinjiri\Core\Views\Services;

use Mlangeni\Machinjiri\Core\Views\Contracts\ViewCompilerInterface;

class ViewCompiler implements ViewCompilerInterface
{
    /**
     * -style comment pattern — stripped before compilation.
     */
    protected string $commentPattern = '/\{\{--.*?--\}\}/s';

    /**
     * Placeholder token for a literal `@` ('s `@@` escape).
     * Uses NUL bytes so it can never collide with real template content.
     */
    protected string $literalAtToken = "\x00__LITERAL_AT__\x00";
    protected array $customDirectives = [];
    protected int $directiveVersion = 0;
    protected static array $globalDirectives = [];
    protected static int $globalDirectiveVersion = 0;

    public static function registerGlobalDirective(string $name, callable $compiler): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException("Invalid view directive name: {$name}");
        }
        self::$globalDirectives[$name] = $compiler;
        self::$globalDirectiveVersion++;
    }

    public function directive(string $name, callable $compiler): self
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException("Invalid view directive name: {$name}");
        }

        $this->customDirectives[$name] = $compiler;
        $this->directiveVersion++;
        return $this;
    }

    public function cacheVersion(): string
    {
        return self::$globalDirectiveVersion . ':' . $this->directiveVersion;
    }

    protected function qualifyViewCalls(string $source): string
    {
        return preg_replace_callback(
            '/(?<!\\\\)View::/',
            static fn (): string => '\\Mlangeni\\Machinjiri\\Core\\Views\\View::',
            $source
        ) ?? $source;
    }

    protected function compileParenthesizedDirectives(string $content): array
    {
        $compiled = [];
        $output = '';
        $length = strlen($content);

        for ($i = 0; $i < $length;) {
            if ($content[$i] !== '@'
                || !preg_match('/\G@([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $content, $match, 0, $i)
            ) {
                $output .= $content[$i++];
                continue;
            }

            $open = strpos($content, '(', $i);
            $close = $this->findClosingDelimiter($content, $open);
            if ($close === null) {
                $output .= $content[$i++];
                continue;
            }

            $name = $match[1];
            $arguments = substr($content, $open + 1, $close - $open - 1);
            $replacement = $this->compileDirective($name, $arguments);
            if ($replacement === null) {
                $output .= substr($content, $i, $close - $i + 1);
            } else {
                $token = "\x00__COMPILED_DIRECTIVE_" . count($compiled) . "__\x00";
                $compiled[$token] = $this->qualifyViewCalls($replacement);
                $output .= $token;
            }
            $i = $close + 1;
        }

        return [$output, $compiled];
    }

    protected function compileDirective(string $name, string $arguments): ?string
    {
        $parts = $this->splitArguments($arguments);
        $first = $parts[0] ?? '';

        $custom = $this->customDirectives[$name] ?? self::$globalDirectives[$name] ?? null;
        if ($custom !== null) {
            return (string) $custom($arguments);
        }

        return match ($name) {
            'extends' => '<?php View::extend(' . $first . '); ?>',
            'section' => count($parts) > 1
                ? '<?php View::section(' . $first . ', ' . implode(', ', array_slice($parts, 1)) . '); ?>'
                : '<?php View::section(' . $first . '); ?>',
            'yield' => count($parts) > 1
                ? '<?php View::yield(' . $first . ', ' . implode(', ', array_slice($parts, 1)) . '); ?>'
                : '<?php View::yield(' . $first . '); ?>',
            'hasSection' => '<?php if (View::hasSection(' . $first . ')): ?>',
            'sectionMissing' => '<?php if (!View::hasSection(' . $first . ')): ?>',
            'include' => $this->includeDirective('include', $parts),
            'includeIf' => $this->includeDirective('includeIf', $parts),
            'includeWhen' => $this->includeDirective('includeWhen', $parts),
            'includeUnless' => $this->includeDirective('includeUnless', $parts),
            'push' => '<?php View::push(' . $first . '); ?>',
            'prepend' => '<?php View::prepend(' . $first . '); ?>',
            'stack' => '<?php View::stack(' . $first . '); ?>',
            'if' => '<?php if (' . $arguments . '): ?>',
            'elseif' => '<?php elseif (' . $arguments . '): ?>',
            'unless' => '<?php if (!(' . $arguments . ')): ?>',
            'isset' => '<?php if (isset(' . $arguments . ')): ?>',
            'empty' => '<?php if (empty(' . $arguments . ')): ?>',
            'switch' => '<?php switch (' . $arguments . '): ?>',
            'case' => '<?php case ' . $arguments . ': ?>',
            'forelse' => '<?php $__empty = true; foreach (' . $arguments . '): $__empty = false; ?>',
            'foreach' => '<?php foreach (' . $arguments . '): ?>',
            'for' => '<?php for (' . $arguments . '): ?>',
            'while' => '<?php while (' . $arguments . '): ?>',
            'continue' => '<?php if (' . $arguments . ') continue; ?>',
            'env' => '<?php if (function_exists("env") && env("APP_ENV") === ' . $arguments . '): ?>',
            'method' => '<?php echo function_exists("method_field") ? method_field(' . $arguments . ') : ""; ?>',
            'dd' => '<?php (function_exists("dd") ? dd(' . $arguments . ') : die(var_export(' . $arguments . ', true))); ?>',
            'dump' => '<?php (function_exists("dump") ? dump(' . $arguments . ') : var_dump(' . $arguments . ')); ?>',
            'json' => '<?php echo View::json(' . $arguments . '); ?>',
            'lang' => '<?php echo View::escape(View::translate(' . $arguments . ')); ?>',
            'choice' => '<?php echo View::escape(View::translateChoice(' . $arguments . ')); ?>',
            'assetEntry' => '<?php echo View::assetEntry(' . $arguments . '); ?>',
            'component' => count($parts) > 1
                ? '<?php View::startComponent(' . $first . ', ' . implode(', ', array_slice($parts, 1)) . '); ?>'
                : '<?php View::startComponent(' . $first . '); ?>',
            'slot' => '<?php View::startSlot(' . $first . '); ?>',
            default => null,
        };
    }

    protected function includeDirective(string $directive, array $parts): string
    {
        if ($directive === 'include') {
            return count($parts) > 1
                ? '<?php View::include(' . $parts[0] . ', ' . implode(', ', array_slice($parts, 1)) . '); ?>'
                : '<?php View::include(' . ($parts[0] ?? '') . '); ?>';
        }

        if ($directive === 'includeIf') {
            $view = $parts[0] ?? '';
            $data = count($parts) > 1 ? ', ' . implode(', ', array_slice($parts, 1)) : '';
            return '<?php if (View::viewExists(' . $view . ', "fragment")) View::include(' . $view . $data . '); ?>';
        }

        $condition = $parts[0] ?? '';
        $view = $parts[1] ?? '';
        $data = count($parts) > 2 ? ', ' . implode(', ', array_slice($parts, 2)) : '';
        $check = $directive === 'includeUnless' ? '!' : '';

        return '<?php if (' . $check . '(' . $condition . ')) View::include(' . $view . $data . '); ?>';
    }

    protected function splitArguments(string $arguments): array
    {
        $parts = [];
        $start = 0;
        $length = strlen($arguments);
        $stack = [];
        $quote = null;
        $escaped = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $arguments[$i];
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
            } elseif (in_array($char, ['(', '[', '{'], true)) {
                $stack[] = $char;
            } elseif (in_array($char, [')', ']', '}'], true)) {
                array_pop($stack);
            } elseif ($char === ',' && $stack === []) {
                $parts[] = trim(substr($arguments, $start, $i - $start));
                $start = $i + 1;
            }
        }

        $last = trim(substr($arguments, $start));
        if ($last !== '' || $parts !== []) {
            $parts[] = $last;
        }

        return $parts;
    }

    protected function findClosingDelimiter(string $source, int $open): ?int
    {
        $stack = ['('];
        $quote = null;
        $escaped = false;
        $length = strlen($source);

        for ($i = $open + 1; $i < $length; $i++) {
            $char = $source[$i];
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
            } elseif ($char === '/' && ($source[$i + 1] ?? '') === '*') {
                $end = strpos($source, '*/', $i + 2);
                if ($end === false) {
                    return null;
                }
                $i = $end + 1;
            } elseif (($char === '/' && ($source[$i + 1] ?? '') === '/')
                || $char === '#'
            ) {
                $end = strpos($source, "\n", $i + 1);
                if ($end === false) {
                    return null;
                }
                $i = $end;
            } elseif (in_array($char, ['(', '[', '{'], true)) {
                $stack[] = $char;
            } elseif (in_array($char, [')', ']', '}'], true)) {
                $expected = match ($char) {
                    ')' => '(',
                    ']' => '[',
                    '}' => '{',
                };
                if (array_pop($stack) !== $expected) {
                    return null;
                }
                if ($stack === []) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Patterns applied in order. Order is critical:
     *
     *  1. Comments stripped first (see compile()).
     *  2. `{!! !!}` before `{{ }}` so `{!!` isn't swallowed.
     *  3. Two-arg variants before one-arg variants.
     *  4. `@empty($x)` before bare `@empty`.
     *  5.  `@directive` and legacy `<% directive %>` coexist freely.
     */
    protected array $patterns = [

        // =================================================================
        // ECHOES
        // =================================================================
        '/\{!!\s*(.+?)\s*!!\}/s'
            => '<?php echo $1; ?>',

        '/\{\{\s*(.+?)\s*\}\}/s'
            => '<?php echo \\Mlangeni\\Machinjiri\\Core\\Views\\View::escape($1); ?>',

        // =================================================================
        // : LAYOUT / SECTIONS
        // =================================================================
        '/@extends\s*\(\s*([^)]+?)\s*\)/'
            => '<?php View::extend($1); ?>',

        '/@section\s*\(\s*([^,)]+?)\s*,\s*(.+?)\s*\)/'
            => '<?php View::section($1, $2); ?>',

        '/@section\s*\(\s*([^,)]+?)\s*\)/'
            => '<?php View::section($1); ?>',

        '/@endsection/'
            => '<?php View::endSection(); ?>',

        '/@stop/'
            => '<?php View::endSection(); ?>',

        '/@append/'
            => '<?php View::endSection(); ?>',

        '/@overwrite/'
            => '<?php View::endSection(); ?>',

        '/@show/'
            => '<?php View::show(); ?>',

        '/@yield\s*\(\s*([^,)]+?)\s*,\s*(.+?)\s*\)/'
            => '<?php View::yield($1); ?>',

        '/@yield\s*\(\s*([^,)]+?)\s*\)/'
            => '<?php View::yield($1); ?>',

        '/@parent/'
            => '<?php View::parent(); ?>',

        '/@hasSection\s*\(\s*(.+?)\s*\)/'
            => '<?php if (View::hasSection($1)): ?>',

        '/@sectionMissing\s*\(\s*(.+?)\s*\)/'
            => '<?php if (!View::hasSection($1)): ?>',

        // =================================================================
        // : INCLUDES
        // =================================================================
        '/@includeIf\s*\(\s*([^,)]+?)\s*,\s*(.+?)\s*\)/'
            => '<?php if (View::viewExists($1)) View::include($1, $2); ?>',

        '/@includeIf\s*\(\s*([^,)]+?)\s*\)/'
            => '<?php if (View::viewExists($1)) View::include($1); ?>',

        '/@includeWhen\s*\(\s*(.+?)\s*,\s*([^,)]+?)\s*,\s*(.+?)\s*\)/'
            => '<?php if ($1) View::include($2, $3); ?>',

        '/@includeWhen\s*\(\s*(.+?)\s*,\s*([^,)]+?)\s*\)/'
            => '<?php if ($1) View::include($2); ?>',

        '/@includeUnless\s*\(\s*(.+?)\s*,\s*([^,)]+?)\s*,\s*(.+?)\s*\)/'
            => '<?php if (!$1) View::include($2, $3); ?>',

        '/@includeUnless\s*\(\s*(.+?)\s*,\s*([^,)]+?)\s*\)/'
            => '<?php if (!$1) View::include($2); ?>',

        '/@include\s*\(\s*([^,)]+?)\s*,\s*(.+?)\s*\)/'
            => '<?php View::include($1, $2); ?>',

        '/@include\s*\(\s*([^,)]+?)\s*\)/'
            => '<?php View::include($1); ?>',

        // =================================================================
        // : STACKS
        // =================================================================
        '/@push\s*\(\s*(.+?)\s*\)/'
            => '<?php View::push($1); ?>',

        '/@endpush/'
            => '<?php View::endPush(); ?>',

        '/@prepend\s*\(\s*(.+?)\s*\)/'
            => '<?php View::prepend($1); ?>',

        '/@endprepend/'
            => '<?php View::endPrepend(); ?>',

        '/@endslot/'
            => '<?php View::endSlot(); ?>',

        '/@endcomponent/'
            => '<?php View::endComponent(); ?>',

        '/@stack\s*\(\s*(.+?)\s*\)/'
            => '<?php View::stack($1); ?>',

        // =================================================================
        // : CONDITIONALS
        // =================================================================
        '/@if\s*\(\s*(.+?)\s*\)/'
            => '<?php if ($1): ?>',

        '/@elseif\s*\(\s*(.+?)\s*\)/'
            => '<?php elseif ($1): ?>',

        '/@else/'
            => '<?php else: ?>',

        '/@endif/'
            => '<?php endif; ?>',

        '/@unless\s*\(\s*(.+?)\s*\)/'
            => '<?php if (!$1): ?>',

        '/@endunless/'
            => '<?php endif; ?>',

        '/@isset\s*\(\s*(.+?)\s*\)/'
            => '<?php if (isset($1)): ?>',

        '/@endisset/'
            => '<?php endif; ?>',

        // @empty($x) — standalone; must precede bare @empty
        '/@empty\s*\(\s*(.+?)\s*\)/'
            => '<?php if (empty($1)): ?>',

        '/@endempty/'
            => '<?php endif; ?>',

        '/@auth/'
            => '<?php if (function_exists("auth") && auth()->check()): ?>',

        '/@endauth/'
            => '<?php endif; ?>',

        '/@guest/'
            => '<?php if (!function_exists("auth") || !auth()->check()): ?>',

        '/@endguest/'
            => '<?php endif; ?>',

        '/@env\s*\(\s*(.+?)\s*\)/'
            => '<?php if (function_exists("env") && env("APP_ENV") === $1): ?>',

        '/@endenv/'
            => '<?php endif; ?>',

        '/@production/'
            => '<?php if (function_exists("env") && env("APP_ENV") === "production"): ?>',

        '/@endproduction/'
            => '<?php endif; ?>',

        // =================================================================
        // : SWITCH
        // =================================================================
        '/@switch\s*\(\s*(.+?)\s*\)/'
            => '<?php switch ($1): ?>',

        '/@case\s*\(\s*(.+?)\s*\)/'
            => '<?php case $1: ?>',

        '/@default/'
            => '<?php default: ?>',

        '/@endswitch/'
            => '<?php endswitch; ?>',

        // =================================================================
        // : LOOPS
        // =================================================================
        '/@forelse\s*\(\s*(.+?)\s*\)/'
            => '<?php $__empty = true; foreach ($1): $__empty = false; ?>',

        // Bare @empty (inside @forelse) — negative lookahead excludes @empty($x)
        '/@empty\b(?!\s*\()/'
            => '<?php endforeach; if ($__empty): ?>',

        '/@endforelse/'
            => '<?php endif; ?>',

        '/@foreach\s*\(\s*(.+?)\s*\)/'
            => '<?php foreach ($1): ?>',

        '/@endforeach/'
            => '<?php endforeach; ?>',

        '/@for\s*\(\s*(.+?)\s*\)/'
            => '<?php for ($1): ?>',

        '/@endfor/'
            => '<?php endfor; ?>',

        '/@while\s*\(\s*(.+?)\s*\)/'
            => '<?php while ($1): ?>',

        '/@endwhile/'
            => '<?php endwhile; ?>',

        '/@continue\s*\(\s*(.+?)\s*\)/'
            => '<?php if ($1) continue; ?>',

        '/@continue/'
            => '<?php continue; ?>',

        '/@break/'
            => '<?php break; ?>',

        // =================================================================
        // RAW PHP + HELPERS
        // =================================================================
        '/@php\b/'
            => '<?php ',

        '/@endphp/'
            => ' ?>',

        '/@csrf/'
            => '<?php echo function_exists("csrf_field") ? csrf_field() : ""; ?>',

        '/@method\s*\(\s*(.+?)\s*\)/'
            => '<?php echo function_exists("method_field") ? method_field($1) : ""; ?>',

        '/@dd\s*\(\s*(.+?)\s*\)/'
            => '<?php (function_exists("dd") ? dd($1) : die(var_export($1, true))); ?>',

        '/@dump\s*\(\s*(.+?)\s*\)/'
            => '<?php (function_exists("dump") ? dump($1) : var_dump($1)); ?>',

        // =================================================================
        // LEGACY MACHINJIRI `<% %>` DIRECTIVES
        // =================================================================
        '/<%\s*extend\s*\(\s*([^)]+?)\s*\)\s*%>/'
            => '<?php View::extend($1); ?>',

        '/<%\s*extend\s+([^%]+?)\s*%>/'
            => '<?php View::extend($1); ?>',

        '/<%\s*section\s*\(\s*([^,)]+?)\s*,\s*(.+?)\s*\)\s*%>/'
            => '<?php View::section($1, $2); ?>',

        '/<%\s*section\s*\(\s*([^,)]+?)\s*\)\s*%>/'
            => '<?php View::section($1); ?>',

        '/<%\s*endsection\s*%>/'
            => '<?php View::endSection(); ?>',

        '/<%\s*parent\s*%>/'
            => '<?php View::parent(); ?>',

        '/<%\s*yield\s*\(\s*(.+?)\s*\)\s*%>/'
            => '<?php View::yield($1); ?>',

        '/<%\s*content\s*%>/'
            => '<?php View::yield(\'content\'); ?>',

        '/<%\s*hasSection\s*\(\s*(.+?)\s*\)\s*%>/'
            => '<?php if (View::hasSection($1)): ?>',

        '/<%\s*include\s*\(\s*([^,)]+?)\s*,\s*(.+?)\s*\)\s*%>/'
            => '<?php View::include($1, $2); ?>',

        '/<%\s*include\s*\(\s*([^,)]+?)\s*\)\s*%>/'
            => '<?php View::include($1); ?>',

        '/<%\s*include\s+([^,]+?)(?:,\s*(.+?))?\s*%>/'
            => '<?php View::include($1, $2 ?? []); ?>',

        '/<%\s*if\s+(.+?)\s*%>/'
            => '<?php if ($1): ?>',

        '/<%\s*elseif\s+(.+?)\s*%>/'
            => '<?php elseif ($1): ?>',

        '/<%\s*else\s*%>/'
            => '<?php else: ?>',

        '/<%\s*endif\s*%>/'
            => '<?php endif; ?>',

        '/<%\s*foreach\s+(.+?)\s*%>/'
            => '<?php foreach ($1): ?>',

        '/<%\s*endforeach\s*%>/'
            => '<?php endforeach; ?>',

        '/<%\s*forelse\s+(.+?)\s*%>/'
            => '<?php $__empty = true; foreach ($1): $__empty = false; ?>',

        '/<%\s*empty\s*%>/'
            => '<?php endforeach; if ($__empty): ?>',

        '/<%\s*endforelse\s*%>/'
            => '<?php endif; ?>',

        '/<%\s*for\s+(.+?)\s*%>/'
            => '<?php for ($1): ?>',

        '/<%\s*endfor\s*%>/'
            => '<?php endfor; ?>',

        '/<%\s*while\s+(.+?)\s*%>/'
            => '<?php while ($1): ?>',

        '/<%\s*endwhile\s*%>/'
            => '<?php endwhile; ?>',

        '/<%\s*push\s*\(\s*(.+?)\s*\)\s*%>/'
            => '<?php View::push($1); ?>',

        '/<%\s*endpush\s*%>/'
            => '<?php View::endPush(); ?>',

        '/<%\s*prepend\s*\(\s*(.+?)\s*\)\s*%>/'
            => '<?php View::prepend($1); ?>',

        '/<%\s*endprepend\s*%>/'
            => '<?php View::endPrepend(); ?>',

        '/<%\s*stack\s*\(\s*(.+?)\s*\)\s*%>/'
            => '<?php View::stack($1); ?>',

        '/<%\s*php\s*%>/'
            => '<?php ',

        '/<%\s*endphp\s*%>/'
            => ' ?>',
    ];

    public function compile(string $content, ?string $path = null): string
    {
        // 1. Strip  comments before anything else.
        $content = preg_replace($this->commentPattern, '', $content) ?? $content;

        // 2. Protect `@@` → literal `@` escape.
        $content = str_replace('@@', $this->literalAtToken, $content);

        // 3. Compile balanced directive expressions before applying legacy patterns.
        [$content, $compiledDirectives] = $this->compileParenthesizedDirectives($content);

        // 4. Apply every pattern in order.
        $replacements = array_map(
            fn (string $replacement): string => $this->qualifyViewCalls($replacement),
            array_values($this->patterns)
        );
        $compiled = preg_replace(
            array_keys($this->patterns),
            $replacements,
            $content
        );

        if ($compiled === null) {
            $suffix = $path ? " in {$path}" : '';
            throw new \RuntimeException(
                "View compilation failed{$suffix}: " . preg_last_error_msg()
            );
        }

        // 5. Restore parsed directives and literal `@`.
        return str_replace(
            [$this->literalAtToken, ...array_keys($compiledDirectives)],
            ['@', ...array_values($compiledDirectives)],
            $compiled
        );
    }
}