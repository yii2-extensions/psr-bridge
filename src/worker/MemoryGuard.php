<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\worker;

use function ceil;
use function gc_collect_cycles;
use function ini_get;
use function sscanf;
use function strtoupper;

use const PHP_INT_MAX;

/**
 * Decides when a worker collects reference cycles and when its memory usage asks for a recycle.
 *
 * Holds the memory limit, parsed from PHP's `memory_limit` setting on first use, and the counters of the collection
 * policy. One instance lives as long as the worker.
 */
final class MemoryGuard
{
    /**
     * Growth of allocated memory, in bytes, that makes {@see clean()} collect before the interval is reached.
     */
    private const int GC_MEMORY_GROWTH = 8_388_608;
    /**
     * Share of the memory limit that allocated memory reaches when the worker asks for a recycle.
     */
    private const float RECYCLE_RATIO = 0.9;

    /**
     * Effective memory limit in bytes. Use {@see setMemoryLimit()} to override it or invalidate the cached setting.
     */
    public private(set) int $memoryLimit {
        get => $this->cachedMemoryLimit ??= self::parseMemoryLimit(ini_get('memory_limit'));
        set {
            $this->cachedMemoryLimit = $value > 0
                ? $value
                : null;
        }
    }

    /**
     * Cached value or `null` until the next read of {@see memoryLimit}.
     */
    private int|null $cachedMemoryLimit = null;
    /**
     * Counts {@see clean()} calls since the last forced collection of reference cycles.
     */
    private int $cleanCalls = 0;
    /**
     * Allocated memory, in bytes, right after the last forced collection of reference cycles.
     */
    private int $memoryAfterCollection = 0;

    /**
     * Collects reference cycles when due and reports whether allocated memory reached 90% of the limit.
     *
     * A collection is due on every `$gcInterval` call, or sooner when allocated memory grew by 8 MiB since the last
     * one or reached 90% of the limit. Values of `$gcInterval` below `1` act as `1`.
     *
     * @param int $gcInterval Number of calls between forced collections.
     *
     * @return bool Whether allocated memory is at least 90% of {@see getMemoryLimit()} after a due collection.
     */
    public function clean(int $gcInterval): bool
    {
        if (
            ++$this->cleanCalls >= $gcInterval
            || memory_get_usage() - $this->memoryAfterCollection >= self::GC_MEMORY_GROWTH
            || $this->isMemoryThresholdReached()
        ) {
            gc_collect_cycles();

            $this->cleanCalls = 0;
            $this->memoryAfterCollection = memory_get_usage();
        }

        return $this->isMemoryThresholdReached();
    }

    /**
     * Returns the cached memory limit, parsing PHP's setting when needed.
     *
     * @return int Limit in bytes, or `PHP_INT_MAX` for an unlimited PHP setting.
     */
    public function getMemoryLimit(): int
    {
        return $this->cachedMemoryLimit ?? $this->memoryLimit;
    }

    /**
     * Returns the lowest allocated memory, in whole bytes, at which {@see clean()} asks for a recycle.
     *
     * @return int|null Threshold in bytes, or `null` when the limit is unlimited.
     */
    public function getRecycleThreshold(): int|null
    {
        $limit = $this->memoryLimit;

        return $limit === PHP_INT_MAX
            ? null
            : (int) ceil($limit * self::RECYCLE_RATIO);
    }

    /**
     * Overrides the cached memory limit or requests recalculation from PHP's setting.
     *
     * @param int $limit Limit in bytes; a non-positive value recalculates on the next {@see getMemoryLimit()} call.
     */
    public function setMemoryLimit(int $limit): void
    {
        $this->memoryLimit = $limit;
    }

    /**
     * Checks whether allocated memory reached 90% of the limit.
     *
     * @return bool Whether allocated memory is at least 90% of {@see getMemoryLimit()}.
     */
    private function isMemoryThresholdReached(): bool
    {
        // Reads the cached value directly: this runs after every request.
        return memory_get_usage(true) >= ($this->cachedMemoryLimit ?? $this->memoryLimit) * self::RECYCLE_RATIO;
    }

    /**
     * Parses a PHP memory limit string into bytes.
     *
     * @param string $limit Memory limit value such as '-1', '256M', or '1024'.
     *
     * @return int Limit in bytes, or `PHP_INT_MAX` for '-1'.
     */
    private static function parseMemoryLimit(string $limit): int
    {
        if ($limit === '-1') {
            // @codeCoverageIgnoreStart
            return PHP_INT_MAX;
            // @codeCoverageIgnoreEnd
        }

        $number = 0;
        $suffix = null;

        sscanf($limit, '%u%c', $number, $suffix);

        if ($suffix !== null) {
            $multipliers = [
                'K' => 1024,
                'M' => 1048576,
                'G' => 1073741824,
            ];

            $suffix = strtoupper((string) $suffix);
            $number = (int) $number * ($multipliers[$suffix] ?? 1);
        }

        return (int) $number;
    }
}
