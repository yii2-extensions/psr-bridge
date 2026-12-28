<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\worker;

use function max;

/**
 * Counts the requests a worker handles and keeps its start time, starting memory and peak memory.
 *
 * One instance lives as long as the worker and holds four numbers, whatever the number of requests.
 */
final class WorkerUsage
{
    /**
     * Memory in use, in bytes, when the worker started.
     */
    private readonly int $memoryBaseline;
    /**
     * Highest peak read so far, in bytes.
     */
    private int $memoryPeak = 0;
    /**
     * Number of requests started, the current one included.
     */
    private int $requests = 0;
    /**
     * Unix timestamp of the worker start, with microseconds.
     */
    private readonly float $startedAt;

    /**
     * Records the start time and the memory in use.
     */
    public function __construct()
    {
        $this->memoryBaseline = memory_get_usage();
        $this->startedAt = microtime(true);
    }

    /**
     * Counts a request and keeps the peak memory reported so far, which the application may reset for each request.
     */
    public function countRequest(): void
    {
        $this->requests++;

        $this->recordPeak();
    }

    /**
     * Returns the usage of the worker up to now.
     *
     * @return array{requests: int, startedAt: float, memoryBaseline: int, memoryPeak: int}|null Usage, or `null` before
     *                                                                                           the first request.
     */
    public function read(): ?array
    {
        if ($this->requests === 0) {
            return null;
        }

        return [
            'requests' => $this->requests,
            'startedAt' => $this->startedAt,
            'memoryBaseline' => $this->memoryBaseline,
            'memoryPeak' => $this->recordPeak(),
        ];
    }

    /**
     * Keeps the peak PHP reports when it is the highest so far; call it before code that can reset the peak.
     *
     * @return int Peak memory of the worker in bytes.
     */
    public function recordPeak(): int
    {
        return $this->memoryPeak = max($this->memoryPeak, memory_get_peak_usage());
    }
}
