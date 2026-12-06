<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Tests\Unit;

use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;
use Mlangeni\Machinjiri\Core\Frontend\FrontendBridge;
use Mlangeni\Machinjiri\Core\Frontend\FrontendComponentGenerator;
use PHPUnit\Framework\TestCase;

final class FrontendBridgeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/machinjiri-frontend-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/public/build', 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testProductionAssetsIncludeEntryStylesAndImportedModules(): void
    {
        file_put_contents(
            $this->root . '/public/build/manifest.json',
            json_encode([
                'resources/js/app.jsx' => [
                    'file' => 'assets/app.js',
                    'css' => ['assets/app.css'],
                    'imports' => ['_shared.js'],
                ],
                '_shared.js' => [
                    'file' => 'assets/shared.js',
                    'css' => ['assets/shared.css'],
                ],
            ], JSON_THROW_ON_ERROR)
        );

        $tags = (new FrontendBridge($this->root))->assets('resources/js/app.jsx');

        self::assertStringContainsString('<link rel="modulepreload" href="/build/assets/shared.js">', $tags);
        self::assertStringContainsString('<link rel="stylesheet" href="/build/assets/app.css">', $tags);
        self::assertStringContainsString('<link rel="stylesheet" href="/build/assets/shared.css">', $tags);
        self::assertStringContainsString('<script type="module" src="/build/assets/app.js"></script>', $tags);
    }

    public function testDevelopmentAssetsUseTheViteHotFile(): void
    {
        file_put_contents($this->root . '/public/hot', 'http://localhost:5173/');

        $tags = (new FrontendBridge($this->root))->assets('resources/js/main.tsx');

        self::assertStringContainsString('http://localhost:5173/@vite/client', $tags);
        self::assertStringContainsString('http://localhost:5173/resources/js/main.tsx', $tags);
    }

    public function testManifestRejectsUnsafeOutputPaths(): void
    {
        file_put_contents(
            $this->root . '/public/build/manifest.json',
            json_encode([
                'resources/js/app.jsx' => ['file' => '../private/app.js'],
            ], JSON_THROW_ON_ERROR)
        );

        $this->expectException(MachinjiriException::class);
        (new FrontendBridge($this->root))->assets('resources/js/app.jsx');
    }

    public function testMountPointEscapesComponentMetadataAndSerializedProps(): void
    {
        $markup = (new FrontendBridge($this->root))->mount(
            'react',
            'Admin/UserCard',
            ['name' => '<script>alert(1)</script>'],
            'profile'
        );

        self::assertStringContainsString('data-frontend="react"', $markup);
        self::assertStringContainsString('data-component="Admin/UserCard"', $markup);
        self::assertStringContainsString('\u003Cscript\u003E', $markup);
        self::assertStringNotContainsString('<script>', $markup);
    }

    public function testComponentGeneratorCreatesReactAndAngularComponents(): void
    {
        $generator = new FrontendComponentGenerator($this->root);
        $reactPath = $generator->make('react', 'Admin/UserCard');
        $angularPath = $generator->make('angular', 'Admin/UserCard');

        self::assertSame(
            $this->root . '/resources/js/react/components/Admin/UserCard.jsx',
            $reactPath
        );
        self::assertStringContainsString('export default function UserCard', (string) file_get_contents($reactPath));
        self::assertStringContainsString(
            "selector: 'app-user-card'",
            (string) file_get_contents($angularPath)
        );
        self::assertStringContainsString('standalone: true', (string) file_get_contents($angularPath));
    }

    public function testComponentGeneratorRejectsUnsafeNamesAndExistingFiles(): void
    {
        $generator = new FrontendComponentGenerator($this->root);

        try {
            $generator->make('react', '../Unsafe');
            self::fail('Unsafe component names must be rejected.');
        } catch (MachinjiriException $exception) {
            self::assertStringContainsString('PascalCase', $exception->getMessage());
        }

        $generator->make('react', 'Card');
        $this->expectException(MachinjiriException::class);
        $generator->make('react', 'Card');
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = new \FilesystemIterator($directory);
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                $this->removeDirectory($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }
}
