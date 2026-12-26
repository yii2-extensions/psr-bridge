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
     * Highest peak read at the start of a request, in bytes.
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
        $this->memoryPeak = $this->readMemoryPeak();
    }

    /**
     * Returns the usage of the worker up to now.
     *
     * @return array{requests: int, startedAt: float, memoryBaseline: int, memoryPeak: int}|null Usage, or `null` before
     * the first request.
     */
    public function read(): array|null
    {
        if ($this->requests === 0) {
            return null;
        }

        return [
            'requests' => $this->requests,
            'startedAt' => $this->startedAt,
            'memoryBaseline' => $this->memoryBaseline,
            'memoryPeak' => $this->readMemoryPeak(),
        ];
    }

    /**
     * Returns the highest of the kept peak and the one PHP reports now.
     *
     * @return int Peak memory of the worker in bytes.
     */
    private function readMemoryPeak(): int
    {
        return max($this->memoryPeak, memory_get_peak_usage());
    }
}
