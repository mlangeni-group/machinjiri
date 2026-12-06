<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Tests\Unit;

use Mlangeni\Machinjiri\Core\Container;
use Mlangeni\Machinjiri\Core\Exceptions\MachinjiriException;
use PHPUnit\Framework\TestCase;

class ContainerConfigTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/machinjiri-config-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function testMergeConfigFromParsesYamlAndPreservesRuntimeValues(): void
    {
        $path = $this->directory . '/services.yml';
        file_put_contents($path, "mail:\n  host: smtp.example.test\n  port: 587\n");
        $container = new class extends Container {
            public function __construct()
            {
            }
        };
        $container->configurations['services'] = ['mail' => ['port' => 2525]];

        $container->mergeConfigFrom($path, 'services');

        self::assertSame([
            'mail' => [
                'host' => 'smtp.example.test',
                'port' => 2525,
            ],
        ], $container->configurations['services']);
    }

    public function testMergeConfigFromParsesYamlExtension(): void
    {
        $path = $this->directory . '/services.yaml';
        file_put_contents($path, "enabled: true\nretries: 3\n");
        $container = new class extends Container {
            public function __construct()
            {
            }
        };

        $container->mergeConfigFrom($path, 'services');

        self::assertSame(['enabled' => true, 'retries' => 3], $container->configurations['services']);
    }

    public function testMergeConfigFromContinuesToLoadPhpFiles(): void
    {
        $path = $this->directory . '/services.php';
        file_put_contents($path, "<?php return ['enabled' => true];");
        $container = new class extends Container {
            public function __construct()
            {
            }
        };

        $container->mergeConfigFrom($path, 'services');

        self::assertSame(['enabled' => true], $container->configurations['services']);
    }

    public function testMergeConfigFromRejectsYamlThatDoesNotContainAnArray(): void
    {
        $path = $this->directory . '/services.yml';
        file_put_contents($path, "services");
        $container = new class extends Container {
            public function __construct()
            {
            }
        };

        $this->expectException(MachinjiriException::class);
        $this->expectExceptionMessage("must return an array: {$path}");

        $container->mergeConfigFrom($path, 'services');
    }
}
