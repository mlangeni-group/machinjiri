<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Performance\Insight\Collectors;

use Mlangeni\Machinjiri\Core\Performance\Insight\Contracts\CollectorInterface;
use Mlangeni\Machinjiri\Core\Performance\Insight\Metrics\MetricBag;

/**
 * Tracks request-level performance. Designed to be started at the beginning of a
 * request and finished at the end. Also captures DB query counts if a counter
 * has been registered.
 */
final class PerformanceCollector implements CollectorInterface
{
    private const SLOW_QUERY_THRESHOLD_MS = 100.0;
    private const SLOW_REQUEST_THRESHOLD_MS = 1000.0;

    private float $startTime;

    private int $queryCount = 0;

    private float $queryTime = 0.0;

    private int $failedQueries = 0;

    private float $slowestQuery = 0.0;

    /** @var array{method?: string, path?: string} */
    private array $request = [];

    private ?int $responseStatus = null;

    private int $responseBytes = 0;

    /** @var array<class-string<\Throwable>, int> */
    private array $exceptions = [];

    public function __construct(
        private readonly ?float $externalStart = null,
    ) {
        $this->startTime = $externalStart ?? microtime(true);
    }

    public function key(): string
    {
        return 'performance';
    }

    /** @param array{method?: string, path?: string} $request */
    public function start(array $request = []): void
    {
        $this->startTime = microtime(true);
        $this->queryCount = 0;
        $this->queryTime = 0.0;
        $this->failedQueries = 0;
        $this->slowestQuery = 0.0;
        $this->request = $request;
        $this->responseStatus = null;
        $this->responseBytes = 0;
        $this->exceptions = [];
    }

    public function recordQuery(float $durationMs = 0.0, bool $successful = true): void
    {
        $durationMs = max(0.0, $durationMs);
        $this->queryCount++;
        $this->queryTime += $durationMs;
        $this->slowestQuery = max($this->slowestQuery, $durationMs);
        if (!$successful) {
            $this->failedQueries++;
        }
    }

    public function recordResponse(int $statusCode, int $bodyBytes): void
    {
        $this->responseStatus = $statusCode;
        $this->responseBytes = max(0, $bodyBytes);
    }

    public function recordException(\Throwable $exception): void
    {
        $class = $exception::class;
        $this->exceptions[$class] = ($this->exceptions[$class] ?? 0) + 1;
    }

    public function collect(MetricBag $bag): void
    {
        $durationMs = round((microtime(true) - $this->startTime) * 1000, 2);
        $issues = [];

        if ($this->request !== [] && $durationMs >= self::SLOW_REQUEST_THRESHOLD_MS) {
            $issues[] = [
                'type' => 'slow_request',
                'value' => $durationMs,
                'unit' => 'ms',
            ];
        }
        if ($this->slowestQuery >= self::SLOW_QUERY_THRESHOLD_MS) {
            $issues[] = [
                'type' => 'slow_query',
                'value' => round($this->slowestQuery, 2),
                'unit' => 'ms',
            ];
        }
        if ($this->failedQueries > 0) {
            $issues[] = [
                'type' => 'query_failure',
                'count' => $this->failedQueries,
            ];
        }
        if (($this->responseStatus ?? 0) >= 500) {
            $issues[] = [
                'type' => 'http_server_error',
                'status' => $this->responseStatus,
            ];
        }
        if ($this->exceptions !== []) {
            $issues[] = [
                'type' => 'exception',
                'count' => array_sum($this->exceptions),
            ];
        }

        $bag->set('performance.request_duration_ms', $durationMs);
        $bag->set('performance.memory_peak_bytes', memory_get_peak_usage(true));
        $bag->set('performance.memory_peak_mb', round(memory_get_peak_usage(true) / 1048576, 2));
        $bag->set('performance.request', [
            ...$this->request,
            'duration_ms' => $durationMs,
        ]);
        $bag->set('performance.response', [
            'status' => $this->responseStatus,
            'body_bytes' => $this->responseBytes,
        ]);
        $bag->set('performance.db_queries', [
            'count'      => $this->queryCount,
            'time_ms'    => round($this->queryTime, 2),
            'failed'     => $this->failedQueries,
            'slowest_ms' => round($this->slowestQuery, 2),
        ]);
        $bag->set('performance.exceptions', [
            'count' => array_sum($this->exceptions),
            'types' => $this->exceptions,
        ]);
        $bag->set('performance.issues', $issues);
    }
}