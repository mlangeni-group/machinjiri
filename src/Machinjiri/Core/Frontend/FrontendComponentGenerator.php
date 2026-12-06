<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Frontend;

use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;

final class FrontendComponentGenerator
{
    public function __construct(private readonly string $projectRoot)
    {
    }

    public function make(string $framework, string $name, bool $force = false): string
    {
        if (!in_array($framework, ['react', 'angular'], true)) {
            throw new MachinjiriException('Frontend framework must be "react" or "angular".');
        }

        $segments = explode('/', str_replace('\\', '/', trim($name, '/\\')));
        foreach ($segments as $segment) {
            if (!preg_match('/^[A-Z][A-Za-z0-9]*$/', $segment)) {
                throw new MachinjiriException(
                    'Component names must use PascalCase segments, for example Admin/UserCard.'
                );
            }
        }

        $component = array_pop($segments);
        $relativeDirectory = $segments === [] ? '' : implode(DIRECTORY_SEPARATOR, $segments) . DIRECTORY_SEPARATOR;
        $baseDirectory = $framework === 'react'
            ? $this->projectRoot . '/resources/js/react/components/'
            : $this->projectRoot . '/resources/js/angular/components/';
        $directory = $baseDirectory . $relativeDirectory;
        $filename = $framework === 'react'
            ? $component . '.jsx'
            : $this->kebabCase($component) . '.component.ts';
        $path = $directory . $filename;

        if (is_file($path) && !$force) {
            throw new MachinjiriException(sprintf('Frontend component already exists: %s', $path));
        }
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new MachinjiriException(sprintf('Unable to create component directory: %s', $directory));
        }

        $contents = $framework === 'react'
            ? $this->reactTemplate($component)
            : $this->angularTemplate($component);
        if (file_put_contents($path, $contents, LOCK_EX) === false) {
            throw new MachinjiriException(sprintf('Unable to write frontend component: %s', $path));
        }

        return $path;
    }

    private function reactTemplate(string $component): string
    {
        return <<<JSX
export default function {$component}(props) {
  return (
    <section aria-labelledby="{$this->kebabCase($component)}-title">
      <h2 id="{$this->kebabCase($component)}-title">{props.title ?? '{$component}'}</h2>
    </section>
  );
}
JSX;
    }

    private function angularTemplate(string $component): string
    {
        $selector = 'app-' . $this->kebabCase($component);

        return <<<TS
import { Component, Input } from '@angular/core';

@Component({
  selector: '{$selector}',
  standalone: true,
  template: `
    <section aria-labelledby="{$selector}-title">
      <h2 id="{$selector}-title">{$component}</h2>
    </section>
  `,
})
export class {$component}Component {
  @Input() props: Record<string, unknown> = {};
}
TS;
    }

    private function kebabCase(string $value): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $value));
    }
}
