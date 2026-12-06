<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Tests\Unit;

use Mlangeni\Machinjiri\Core\Artisans\Caching\CacheManager;
use Mlangeni\Machinjiri\Core\Artisans\Events\EventListener;
use Mlangeni\Machinjiri\Core\Artisans\Logging\Logger;
use Mlangeni\Machinjiri\Core\Artisans\Contracts\BaseJob;
use Mlangeni\Machinjiri\Core\Artisans\Contracts\Drivers\MemoryQueue;
use Mlangeni\Machinjiri\Core\Authentication\AuthManager;
use Mlangeni\Machinjiri\Core\Authentication\Authenticatable;
use Mlangeni\Machinjiri\Core\Authentication\Cookie;
use Mlangeni\Machinjiri\Core\Authentication\Guards\SessionGuard;
use Mlangeni\Machinjiri\Core\Authentication\Guard;
use Mlangeni\Machinjiri\Core\Authentication\Session;
use Mlangeni\Machinjiri\Core\Authentication\UserProviders\UserProvider;
use Mlangeni\Machinjiri\Core\Container;
use Mlangeni\Machinjiri\Core\FileSystem\Adapters\LocalAdapter;
use Mlangeni\Machinjiri\Core\FileSystem\FileSystem;
use Mlangeni\Machinjiri\Core\FileSystem\FileSystemManager;
use Mlangeni\Machinjiri\Core\Forms\FormRequest;
use Mlangeni\Machinjiri\Core\Forms\FormValidator;
use Mlangeni\Machinjiri\Core\Http\HttpResponse;
use Mlangeni\Machinjiri\Core\Performance\Insight\Collectors\ApplicationHealthCollector;
use Mlangeni\Machinjiri\Core\Performance\Insight\Insight;
use Mlangeni\Machinjiri\Core\Performance\Insight\Collectors\PerformanceCollector;
use Mlangeni\Machinjiri\Core\Performance\Insight\Metrics\MetricBag;
use Mlangeni\Machinjiri\Core\Routing\RateLimiter;
use Mlangeni\Machinjiri\Core\Security\Hashing\Hasher;
use Mlangeni\Machinjiri\Core\Security\Tokens\CSRFToken;
use PDO;
use PHPUnit\Framework\TestCase;

final class CriticalWorkflowTest extends TestCase
{
    public function testSessionAuthenticationRejectsWrongPasswordAndRotatesOnLogin(): void
    {
        $container = $this->createMock(Container::class);
        $container->configurations = [
            'hashing' => [
                'default' => PASSWORD_BCRYPT,
                'algorithms' => [PASSWORD_BCRYPT => ['cost' => 4]],
            ],
        ];
        $logger = $this->createMock(Logger::class);
        $hasher = new Hasher($container, $logger);

        $user = $this->createMock(Authenticatable::class);
        $user->method('getAuthPassword')->willReturn($hasher->make('correct-password'));
        $user->method('getAuthIdentifier')->willReturn('user-1');

        $provider = $this->createMock(UserProvider::class);
        $provider->method('retrieveByCredentials')->willReturn($user);

        $session = $this->createMock(Session::class);
        $session->expects(self::once())->method('regenerateId');
        $session->expects(self::once())->method('set')->with('user_login', 'user-1');

        $guard = new SessionGuard(
            $session,
            $this->createMock(Cookie::class),
            $provider,
            $hasher,
            $this->createMock(EventListener::class),
            $logger,
            new CacheManager(['default' => 'array'])
        );

        self::assertFalse($guard->attempt(['password' => 'wrong-password']));
        self::assertTrue($guard->attempt(['password' => 'correct-password']));
    }

    public function testAuthManagerExposesRoleAndPermissionChecks(): void
    {
        $events = $this->createMock(EventListener::class);
        $logger = $this->createMock(Logger::class);
        $container = $this->createMock(Container::class);
        $container->method('resolve')->willReturnMap([
            [EventListener::class, $events],
            [Logger::class, $logger],
        ]);
        $manager = new AuthManager($container, ['default' => 'web']);

        $user = $this->createMock(Authenticatable::class);
        $user->method('hasRole')->with('admin')->willReturn(true);
        $user->method('hasPermission')->with('posts.publish')->willReturn(true);
        $guard = $this->createMock(Guard::class);
        $guard->method('user')->willReturn($user);

        $guards = new \ReflectionProperty(AuthManager::class, 'guards');
        $guards->setValue($manager, ['web' => $guard]);

        self::assertTrue($manager->hasRole('admin'));
        self::assertTrue($manager->hasPermission('posts.publish'));
    }

    public function testStringLengthValidationHandlesMinAndMaxRules(): void
    {
        $validator = new FormValidator(['name' => 'Ada']);
        $validator->addRules('name', 'required|min:2|max:4');

        self::assertTrue($validator->validate());

        $validator->setData(['name' => 'A']);
        self::assertFalse($validator->validate());
        self::assertNotEmpty($validator->getError('name'));
    }

    public function testApiPaginationResponseIncludesConsistentMetadata(): void
    {
        $response = new HttpResponse();
        $response->setPaginatedJsonBody([['id' => 1]], 5, 2, 1);
        $payload = json_decode($response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('application/json; charset=utf-8', $response->getHeader('Content-Type'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'current_page' => 1,
            'per_page' => 2,
            'total' => 5,
            'last_page' => 3,
        ], $payload['meta']);
        self::assertSame([['id' => 1]], $payload['data']);
    }

    public function testPaginationRejectsInvalidPageValues(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new HttpResponse())->setPaginatedJsonBody([], 0, 0, 1);
    }

    public function testHealthCollectorReportsDatabaseCacheAndQueueProbes(): void
    {
        $collector = new ApplicationHealthCollector();
        $collector
            ->registerDatabase('primary', new PDO('sqlite::memory:'))
            ->registerCache('array', static fn (): bool => true)
            ->registerQueue('default', static fn (): array => ['healthy' => false, 'workers' => 0]);

        $metrics = new MetricBag();
        $collector->collect($metrics);

        self::assertTrue($metrics->get('health.database')['primary']['healthy']);
        self::assertTrue($metrics->get('health.cache')['array']['healthy']);
        self::assertFalse($metrics->get('health.queue')['default']['healthy']);
    }

    public function testInsightRecordsRequestQueriesResponsesAndIssuesInRealTime(): void
    {
        $insight = new Insight(withDefaults: false);
        $insight->register(new PerformanceCollector());

        $insight->startRequest('GET', '/orders?token=must-not-be-recorded');
        $insight->recordQuery(125.5);
        $insight->recordQuery(3.5, false);
        $insight->recordResponse(503, 64);
        $insight->recordException(new \RuntimeException('request failed'));

        $metrics = $insight->bag()->all();

        self::assertSame([
            'method' => 'GET',
            'path' => '/orders',
            'duration_ms' => $metrics['performance.request']['duration_ms'],
        ], $metrics['performance.request']);
        self::assertSame([
            'count' => 2,
            'time_ms' => 129.0,
            'failed' => 1,
            'slowest_ms' => 125.5,
        ], $metrics['performance.db_queries']);
        self::assertSame(['status' => 503, 'body_bytes' => 64], $metrics['performance.response']);
        self::assertSame(1, $metrics['performance.exceptions']['count']);
        self::assertSame(
            ['slow_query', 'query_failure', 'http_server_error', 'exception'],
            array_column($metrics['performance.issues'], 'type')
        );

        $insight->startRequest('POST', '/health');
        self::assertSame(0, $insight->bag()->get('performance.db_queries')['count']);
        self::assertSame([], $insight->bag()->get('performance.issues'));
    }

    public function testFormRequestValidatesAndStoresAnUpload(): void
    {
        $root = sys_get_temp_dir() . '/machinjiri-upload-' . bin2hex(random_bytes(6));
        $tmpFile = tempnam(sys_get_temp_dir(), 'machinjiri-upload-');
        self::assertNotFalse($tmpFile);
        file_put_contents($tmpFile, 'avatar-data');
        $token = str_repeat('a', 64);
        $files = $_FILES;
        $_FILES = [
            'avatar' => [
                'tmp_name' => $tmpFile,
                'name' => 'avatar.txt',
                'type' => 'text/plain',
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($tmpFile),
            ],
        ];

        try {
            $session = $this->createMock(Session::class);
            $session->method('get')->willReturnCallback(
                static fn (string $key, mixed $default = null): mixed => $key === 'csrf_token'
                    ? ['value' => $token, 'expires' => time() + 3600]
                    : $default
            );
            $request = new \Mlangeni\Machinjiri\Core\Http\HttpRequest(
                'POST',
                '/posts',
                [],
                ['_token' => $token]
            );
            $filesystem = new FileSystem(new LocalAdapter($root));
            $fileSystemManager = $this->createMock(FileSystemManager::class);
            $fileSystemManager->method('disk')->with('local')->willReturn($filesystem);
            $form = new class(
                $request,
                new HttpResponse(),
                $session,
                new CSRFToken($session, $this->createMock(\Mlangeni\Machinjiri\Core\Authentication\Cookie::class)),
                $fileSystemManager
            ) extends FormRequest {
                public function rules(): array
                {
                    return ['avatar' => 'required|file|mimes:txt|maxSize:1'];
                }
            };

            self::assertTrue($form->validate());
            self::assertSame('uploads/avatar.txt', $form->validated()['avatar']);
            self::assertSame('avatar-data', $filesystem->read('uploads/avatar.txt'));
        } finally {
            $_FILES = $files;
            if (is_file($tmpFile)) {
                unlink($tmpFile);
            }
            $this->removeDirectory($root);
        }
    }

    public function testQueueSupportsFailedJobRetryWorkflow(): void
    {
        $storage = sys_get_temp_dir() . '/machinjiri-queue-' . bin2hex(random_bytes(6));
        $previousContainer = Container::instancePresent() ? Container::getInstance() : null;
        $container = $this->createMock(Container::class);
        $container->storage = $storage;
        Container::setInstance($container);

        try {
            $queue = new MemoryQueue($container, 'memory');
            $job = new class($container, [], ['id' => 'job-1', 'queue' => 'emails']) extends BaseJob {
                public function handle(): void {}
            };

            $queue->push($job, 'emails');
            self::assertSame($job, $queue->pop('emails'));
            $queue->markAsFailed($job->getId(), 'temporary provider failure');

            self::assertCount(1, $queue->getFailed('emails'));
            self::assertTrue($queue->retryFailed($job->getId(), 'emails'));
            self::assertSame($job, $queue->pop('emails'));
        } finally {
            if ($previousContainer !== null) {
                Container::setInstance($previousContainer);
            } else {
                Container::forgetInstance();
            }
            $this->removeDirectory($storage);
        }
    }

    public function testCachePresenceAndRouteRateLimitingUseConfiguredStore(): void
    {
        $cacheRoot = sys_get_temp_dir() . '/machinjiri-cache-' . bin2hex(random_bytes(6));
        $cache = new CacheManager([
            'default' => 'array',
            'stores' => [
                'array' => ['driver' => 'array', 'path' => $cacheRoot],
            ],
        ]);

        try {
            $cache->set('present', ['value' => 1]);
            self::assertTrue($cache->has('present'));
            self::assertFalse($cache->has('missing'));

            $limiter = new RateLimiter($cache, [
                'login' => ['max_requests' => 2, 'period' => 60],
            ]);
            self::assertTrue($limiter->attempt('login', 'client-1'));
            self::assertTrue($limiter->attempt('login', 'client-1'));
            self::assertFalse($limiter->attempt('login', 'client-1'));
        } finally {
            if (is_dir($cacheRoot . '/app')) {
                rmdir($cacheRoot . '/app');
            }
            if (is_dir($cacheRoot)) {
                rmdir($cacheRoot);
            }
        }
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (new \FilesystemIterator($path) as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                $this->removeDirectory($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }

        rmdir($path);
    }
}
