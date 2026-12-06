<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Frontend;

use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;

final class FrontendProjectGenerator
{
    public function __construct(private readonly string $projectRoot)
    {
    }

    /**
     * @return list<string> Generated or updated file paths.
     */
    public function setup(string $framework, bool $force = false): array
    {
        if (!in_array($framework, ['react', 'angular'], true)) {
            throw new MachinjiriException('Frontend framework must be "react" or "angular".');
        }

        $files = $framework === 'react' ? $this->reactFiles() : $this->angularFiles();
        $packagePath = $this->projectRoot . '/package.json';
        $package = $this->loadPackage($packagePath);
        $files[$packagePath] = $this->encodePackage($package, $framework, $force);
        $gitignorePath = $this->projectRoot . '/.gitignore';
        $files[$gitignorePath] = $this->gitignoreContents($gitignorePath);

        foreach ($files as $path => $contents) {
            if ($path === $packagePath || $path === $gitignorePath || !file_exists($path)) {
                continue;
            }
            if (!is_file($path)) {
                throw new MachinjiriException(sprintf('Frontend scaffold path is not a file: %s', $path));
            }
            if (!$force && file_get_contents($path) !== $contents) {
                throw new MachinjiriException(sprintf(
                    'Refusing to overwrite existing frontend file "%s". Rerun with --force to replace it.',
                    $path
                ));
            }
        }

        $starterPath = $framework === 'react'
            ? $this->projectRoot . '/resources/js/react/components/App.jsx'
            : $this->projectRoot . '/resources/js/angular/components/app.component.ts';
        $generated = [];
        if (!is_file($starterPath) || $force) {
            $generated[] = (new FrontendComponentGenerator($this->projectRoot))->make(
                $framework,
                'App',
                $force
            );
        }

        foreach ($files as $path => $contents) {
            $directory = dirname($path);
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new MachinjiriException(sprintf('Unable to create frontend directory: %s', $directory));
            }
            if (file_put_contents($path, $contents, LOCK_EX) === false) {
                throw new MachinjiriException(sprintf('Unable to write frontend scaffold file: %s', $path));
            }
            $generated[] = $path;
        }

        return $generated;
    }

    private function loadPackage(string $packagePath): array
    {
        if (!is_file($packagePath)) {
            $name = strtolower((string) preg_replace(
                '/[^a-z0-9._-]+/i',
                '-',
                basename($this->projectRoot)
            ));

            return [
                'name' => trim($name, '-') ?: 'machinjiri-frontend',
                'private' => true,
                'type' => 'module',
            ];
        }

        $contents = file_get_contents($packagePath);
        if ($contents === false) {
            throw new MachinjiriException(sprintf('Unable to read frontend package manifest: %s', $packagePath));
        }

        try {
            $package = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new MachinjiriException('Existing package.json contains invalid JSON.', 0, $exception);
        }

        if (!is_array($package) || (array_is_list($package) && $package !== [])) {
            throw new MachinjiriException('Existing package.json must contain a JSON object.');
        }

        return $package;
    }

    private function encodePackage(array $package, string $framework, bool $force): string
    {
        $viteConfig = 'vite.machinjiri.config.mjs';
        $scripts = [
            'dev' => "vite --config {$viteConfig}",
            'build' => "vite build --config {$viteConfig}",
        ];
        $packageScripts = $package['scripts'] ?? [];
        if (!is_array($packageScripts)) {
            throw new MachinjiriException('package.json "scripts" must be an object.');
        }
        foreach ($scripts as $name => $value) {
            if (isset($packageScripts[$name]) && $packageScripts[$name] !== $value && !$force) {
                throw new MachinjiriException(sprintf(
                    'Existing npm script "%s" conflicts with the frontend setup. Use --force to replace it.',
                    $name
                ));
            }
            $packageScripts[$name] = $value;
        }
        $package['scripts'] = $packageScripts;

        $requirements = $this->dependencies($framework);
        foreach (['dependencies', 'devDependencies'] as $group) {
            $current = $package[$group] ?? [];
            if (!is_array($current)) {
                throw new MachinjiriException(sprintf('package.json "%s" must be an object.', $group));
            }
            $package[$group] = $current;
        }
        foreach ($requirements['dependencies'] as $name => $version) {
            if (!isset($package['dependencies'][$name]) && !isset($package['devDependencies'][$name])) {
                $package['dependencies'][$name] = $version;
            }
        }
        foreach ($requirements['devDependencies'] as $name => $version) {
            if (!isset($package['dependencies'][$name]) && !isset($package['devDependencies'][$name])) {
                $package['devDependencies'][$name] = $version;
            }
        }

        $package['engines'] ??= [];
        if (!is_array($package['engines'])) {
            throw new MachinjiriException('package.json "engines" must be an object.');
        }
        $package['engines']['node'] ??= $framework === 'angular'
            ? '^22.22.3 || ^24.15.0 || >=26.0.0'
            : '^20.19.0 || >=22.12.0';

        return json_encode(
            $package,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . PHP_EOL;
    }

    private function dependencies(string $framework): array
    {
        if ($framework === 'react') {
            return [
                'dependencies' => [
                    'react' => '^19.0.0',
                    'react-dom' => '^19.0.0',
                ],
                'devDependencies' => [
                    '@vitejs/plugin-react' => '^6.0.0',
                    'vite' => '^8.0.0',
                ],
            ];
        }

        return [
            'dependencies' => [
                '@angular/common' => '^22.0.0',
                '@angular/compiler' => '^22.0.0',
                '@angular/core' => '^22.0.0',
                '@angular/platform-browser' => '^22.0.0',
                '@mlangeni-group/web-ux' => '^1.4.4',
                'bootstrap' => '^5.3.9',
                'jquery' => '^3.7.1',
                'rxjs' => '^7.8.2',
                'tslib' => '^2.9.1',
                'zone.js' => '^0.16.3',
            ],
            'devDependencies' => [
                '@analogjs/vite-plugin-angular' => '^3.0.1',
                '@angular/build' => '^22.0.0',
                '@angular/compiler-cli' => '^22.0.0',
                'typescript' => '^6.0.0',
                'vite' => '^8.0.0',
            ],
        ];
    }

    private function reactFiles(): array
    {
        return [
            $this->projectRoot . '/vite.machinjiri.config.mjs' => $this->viteConfig('react'),
            $this->projectRoot . '/resources/js/main.jsx' => $this->reactEntry(),
        ];
    }

    private function angularFiles(): array
    {
        return [
            $this->projectRoot . '/vite.machinjiri.config.mjs' => $this->viteConfig('angular'),
            $this->projectRoot . '/resources/js/main.ts' => $this->angularEntry(),
            $this->projectRoot . '/tsconfig.json' => $this->angularTsconfig(),
            $this->projectRoot . '/tsconfig.app.json' => $this->angularAppTsconfig(),
        ];
    }

    private function viteConfig(string $framework): string
    {
        $pluginImport = $framework === 'react'
            ? "import react from '@vitejs/plugin-react';"
            : "import angular from '@analogjs/vite-plugin-angular';";
        $frameworkPlugin = $framework === 'react' ? 'react()' : 'angular()';
        $entry = $framework === 'react' ? 'resources/js/main.jsx' : 'resources/js/main.ts';
        $resolve = $framework === 'angular' ? "  resolve: { mainFields: ['module'] },\n" : '';

        return str_replace(
            ['__FRAMEWORK_PLUGIN_IMPORT__', '__FRAMEWORK_PLUGIN__', '__ENTRY__', '__RESOLVE__'],
            [$pluginImport, $frameworkPlugin, $entry, $resolve],
            <<<'MJS'
import { mkdir, rm, writeFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';
__FRAMEWORK_PLUGIN_IMPORT__

const root = dirname(fileURLToPath(import.meta.url));
const hotFile = resolve(root, 'public/hot');
const port = Number(process.env.MACHINJIRI_VITE_PORT || 5173);
const devOrigin = process.env.MACHINJIRI_VITE_ORIGIN || `http://127.0.0.1:${port}`;
const machinjiriHotFile = {
  name: 'machinjiri-hot-file',
  async configureServer(server) {
    await mkdir(dirname(hotFile), { recursive: true });
    await writeFile(hotFile, devOrigin, 'utf8');
    server.httpServer?.once('close', () => {
      void rm(hotFile, { force: true }).catch(error => {
        console.error('Could not remove public/hot:', error);
      });
    });
  },
};

export default defineConfig({
__RESOLVE__  plugins: [__FRAMEWORK_PLUGIN__, machinjiriHotFile],
  publicDir: false,
  server: {
    host: process.env.MACHINJIRI_VITE_HOST || '127.0.0.1',
    port,
    strictPort: true,
  },
  build: {
    outDir: 'public/build',
    emptyOutDir: true,
    manifest: 'manifest.json',
    rollupOptions: { input: '__ENTRY__' },
  },
});
MJS
        ) . PHP_EOL;
    }

    private function reactEntry(): string
    {
        return <<<'JSX'
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';

const prefix = './react/components/';
const componentModules = import.meta.glob('./react/components/**/*.jsx', {
  eager: true,
  import: 'default',
});
const components = Object.fromEntries(
  Object.entries(componentModules).map(([path, component]) => [
    path.slice(prefix.length, -'.jsx'.length),
    component,
  ]),
);

for (const element of document.querySelectorAll('[data-frontend="react"]')) {
  const name = element.dataset.component;
  if (!Object.hasOwn(components, name)) {
    throw new Error(`Unknown React component: ${name}`);
  }

  const props = JSON.parse(element.dataset.props || '{}');
  createRoot(element).render(createElement(components[name], props));
}
JSX . "\n";
    }

    private function angularEntry(): string
    {
        return <<<'TS'
import 'zone.js';
import type { Type } from '@angular/core';
import { createApplication } from '@angular/platform-browser';

const prefix = './angular/components/';
const componentModules = import.meta.glob<Record<string, unknown>>(
  './angular/components/**/*.component.ts',
  { eager: true },
);
const components: Record<string, Type<unknown>> = {};

for (const [path, module] of Object.entries(componentModules)) {
  const key = path
    .slice(prefix.length)
    .replace(/\.component\.ts$/, '')
    .split('/')
    .map(segment => segment.split('-').map(
      word => word.charAt(0).toUpperCase() + word.slice(1),
    ).join(''))
    .join('/');
  const component = Object.values(module).find(
    (value): value is Type<unknown> => typeof value === 'function',
  );
  if (!component) throw new Error(`No Angular component export found in ${path}`);
  components[key] = component;
}

const mountElements = document.querySelectorAll('[data-frontend="angular"]');
if (mountElements.length > 0) {
  const application = await createApplication();
  for (const element of mountElements) {
    const name = element.getAttribute('data-component');
    if (!name || !Object.hasOwn(components, name)) {
      throw new Error(`Unknown Angular component: ${name}`);
    }
    const props = JSON.parse(element.getAttribute('data-props') || '{}');
    const componentRef = application.bootstrap(components[name], element);
    componentRef.setInput('props', props);
  }
}
TS . "\n";
    }

    private function angularTsconfig(): string
    {
        return <<<'JSON'
{
  "compilerOptions": {
    "target": "ES2022",
    "module": "ES2022",
    "moduleResolution": "bundler",
    "lib": ["ES2022", "DOM"],
    "strict": true,
    "skipLibCheck": true,
    "experimentalDecorators": true,
    "useDefineForClassFields": false,
    "types": ["vite/client"]
  },
  "angularCompilerOptions": {
    "strictTemplates": true,
    "strictInjectionParameters": true
  }
}
JSON . "\n";
    }

    private function angularAppTsconfig(): string
    {
        return <<<'JSON'
{
  "extends": "./tsconfig.json",
  "compilerOptions": {
    "outDir": "./dist/out-tsc",
    "declaration": false,
    "types": ["vite/client"]
  },
  "files": [],
  "include": ["resources/js/**/*.ts"]
}
JSON . "\n";
    }

    private function gitignoreContents(string $path): string
    {
        $contents = is_file($path) ? file_get_contents($path) : '';
        if ($contents === false) {
            throw new MachinjiriException(sprintf('Unable to read .gitignore: %s', $path));
        }

        $existing = array_map(
            static fn (string $line): string => trim($line),
            preg_split('/\R/', $contents) ?: []
        );
        foreach (['/node_modules/', '/public/build/', '/public/hot'] as $rule) {
            $normalized = ltrim(rtrim($rule, '/'), '/');
            $alreadyIgnored = false;
            foreach ($existing as $line) {
                if (ltrim(rtrim($line, '/'), '/') === $normalized) {
                    $alreadyIgnored = true;
                    break;
                }
            }
            if (!$alreadyIgnored) {
                $contents .= ($contents !== '' && !str_ends_with($contents, "\n") ? PHP_EOL : '') . $rule . PHP_EOL;
            }
        }

        return $contents;
    }

}
