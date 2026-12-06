<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Tests\Unit;

use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;
use Mlangeni\Machinjiri\Core\Frontend\FrontendProjectGenerator;
use PHPUnit\Framework\TestCase;

final class FrontendProjectGeneratorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/machinjiri-frontend-setup-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testReactSetupGeneratesRunnableEntryAndPackageScripts(): void
    {
        $generator = new FrontendProjectGenerator($this->root);
        $files = $generator->setup('react');
        $package = json_decode((string) file_get_contents($this->root . '/package.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertContains($this->root . '/vite.machinjiri.config.mjs', $files);
        self::assertContains($this->root . '/resources/js/main.jsx', $files);
        self::assertFileExists($this->root . '/resources/js/react/components/App.jsx');
        self::assertSame(
            'vite --config vite.machinjiri.config.mjs',
            $package['scripts']['dev']
        );
        self::assertSame(
            'vite build --config vite.machinjiri.config.mjs',
            $package['scripts']['build']
        );
        self::assertStringContainsString('import.meta.glob', (string) file_get_contents($this->root . '/resources/js/main.jsx'));
        self::assertStringContainsString('createRoot(element)', (string) file_get_contents($this->root . '/resources/js/main.jsx'));
        $config = (string) file_get_contents($this->root . '/vite.machinjiri.config.mjs');
        self::assertStringContainsString('manifest: \'manifest.json\'', $config);
        self::assertStringContainsString('`http://127.0.0.1:${port}`', $config);
        self::assertStringContainsString('publicDir: false', $config);

        $generator->setup('react');
        self::assertFileExists($this->root . '/package.json');
    }

    public function testAngularSetupGeneratesViteAndTypeScriptScaffolding(): void
    {
        (new FrontendProjectGenerator($this->root))->setup('angular');
        $package = json_decode((string) file_get_contents($this->root . '/package.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertFileExists($this->root . '/vite.machinjiri.config.mjs');
        self::assertFileExists($this->root . '/resources/js/main.ts');
        self::assertFileExists($this->root . '/resources/js/angular/components/app.component.ts');
        self::assertFileExists($this->root . '/tsconfig.app.json');
        self::assertSame('^22.0.0', $package['dependencies']['@angular/core']);
        self::assertSame('^3.0.1', $package['devDependencies']['@analogjs/vite-plugin-angular']);
        self::assertStringContainsString("import angular from '@analogjs/vite-plugin-angular';", (string) file_get_contents($this->root . '/vite.machinjiri.config.mjs'));
        $entry = (string) file_get_contents($this->root . '/resources/js/main.ts');
        self::assertStringContainsString('import.meta.glob', $entry);
        self::assertStringContainsString('createApplication()', $entry);
        self::assertStringContainsString("componentRef.setInput('props', props)", $entry);
        self::assertStringNotContainsString("@mlangeni-group/web-ux/angular", $entry);
        self::assertStringContainsString('/public/hot', (string) file_get_contents($this->root . '/.gitignore'));
    }

    public function testSetupPreservesExistingDependenciesAndRejectsConflictingScripts(): void
    {
        $packagePath = $this->root . '/package.json';
        file_put_contents($packagePath, json_encode([
            'name' => 'existing-app',
            'scripts' => ['dev' => 'custom-dev'],
            'dependencies' => ['existing-library' => '^1.2.3'],
        ], JSON_THROW_ON_ERROR));
        $generator = new FrontendProjectGenerator($this->root);

        try {
            $generator->setup('react');
            self::fail('Conflicting npm scripts should require explicit force.');
        } catch (MachinjiriException $exception) {
            self::assertStringContainsString('Use --force', $exception->getMessage());
        }

        self::assertFileDoesNotExist($this->root . '/vite.machinjiri.config.mjs');

        $generator->setup('react', true);
        $package = json_decode((string) file_get_contents($packagePath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('existing-app', $package['name']);
        self::assertSame('^1.2.3', $package['dependencies']['existing-library']);
        self::assertSame('vite --config vite.machinjiri.config.mjs', $package['scripts']['dev']);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (new \FilesystemIterator($directory) as $item) {
            if ($item->isDir() && !$item->isLink()) {
                $this->removeDirectory($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }
}
