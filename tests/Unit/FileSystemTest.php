<?php

namespace Mlangeni\Machinjiri\Tests\Unit;

use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;
use Mlangeni\Machinjiri\Core\FileSystem\Cloud\CloudAdapter;
use Mlangeni\Machinjiri\Core\FileSystem\Contracts\CloudClientInterface;
use Mlangeni\Machinjiri\Core\FileSystem\Adapters\LocalAdapter;
use Mlangeni\Machinjiri\Core\FileSystem\FileSystem;
use PHPUnit\Framework\TestCase;

class FileSystemTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/machinjiri-filesystem-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $file = $this->root . '/log.txt';
        if (is_file($file)) {
            unlink($file);
        }
        if (is_dir($this->root)) {
            rmdir($this->root);
        }
    }

    public function testFacadeAppendsStringAndStreamContents(): void
    {
        $filesystem = new FileSystem(new LocalAdapter($this->root));
        $stream = fopen('php://temp', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, ' streamed');
        rewind($stream);

        try {
            self::assertTrue($filesystem->append('log.txt', 'first'));
            self::assertTrue($filesystem->appendStream('log.txt', $stream));
            self::assertSame('first streamed', $filesystem->read('log.txt'));
        } finally {
            fclose($stream);
        }
    }

    public function testAppendStreamRejectsInvalidResources(): void
    {
        $filesystem = new FileSystem(new LocalAdapter($this->root));

        $this->expectException(MachinjiriException::class);
        $this->expectExceptionMessage('Stream must be a valid resource');

        $filesystem->appendStream('log.txt', null);
    }

    public function testCloudFacadeAppendsStreamsAndCreatesEmptyFiles(): void
    {
        $filesystem = new FileSystem(new class($this->createMock(CloudClientInterface::class)) extends CloudAdapter {
            private array $files = [];

            protected function fetchMetadata(string $path): ?array
            {
                if (!isset($this->files[$path])) {
                    return null;
                }

                return [
                    'path' => $path,
                    'type' => 'file',
                    'size' => strlen($this->files[$path]),
                    'lastModified' => 0,
                    'visibility' => 'private',
                ];
            }

            protected function fetchContents(string $path): string
            {
                return $this->files[$path] ?? '';
            }

            protected function fetchStream(string $path)
            {
                return $this->tempStream($this->fetchContents($path));
            }

            protected function uploadContents(string $path, string $contents, array $config = []): void
            {
                $this->files[$path] = $contents;
            }

            protected function uploadStream(string $path, $resource, array $config = []): void
            {
                $contents = stream_get_contents($resource);
                if ($contents === false) {
                    $this->fail("Unable to read stream for {$path}");
                }
                $this->files[$path] = $contents;
            }

            protected function removePath(string $path): bool
            {
                unset($this->files[$path]);
                return true;
            }

            protected function movePath(string $source, string $destination): bool
            {
                $this->files[$destination] = $this->files[$source];
                unset($this->files[$source]);
                return true;
            }

            protected function copyPath(string $source, string $destination): bool
            {
                $this->files[$destination] = $this->files[$source];
                return true;
            }

            protected function listPath(string $path, bool $recursive): array
            {
                return [];
            }

            protected function applyVisibility(string $path, string $visibility): bool
            {
                return true;
            }
        });
        $stream = fopen('php://temp', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, ' streamed');
        rewind($stream);

        try {
            self::assertTrue($filesystem->append('log.txt', 'first'));
            self::assertTrue($filesystem->appendStream('log.txt', $stream));
            self::assertSame('first streamed', $filesystem->read('log.txt'));
            self::assertTrue($filesystem->append('empty.txt', ''));
            self::assertTrue($filesystem->exists('empty.txt'));
            self::assertSame('', $filesystem->read('empty.txt'));
        } finally {
            fclose($stream);
        }
    }
}
