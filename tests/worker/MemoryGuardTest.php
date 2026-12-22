<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\worker;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use stdClass;
use yii2\extensions\psrbridge\tests\provider\MemoryGuardProvider;
use yii2\extensions\psrbridge\tests\support\stub\MockerFunctions;
use yii2\extensions\psrbridge\tests\support\TestCase;
use yii2\extensions\psrbridge\worker\MemoryGuard;

use function gc_disable;
use function gc_enable;
use function gc_status;

/**
 * Unit tests for the {@see MemoryGuard} cycle collection policy.
 *
 * {@see MemoryGuardProvider} for test case data providers.
 */
#[Group('worker')]
final class MemoryGuardTest extends TestCase
{
    #[DataProviderExternal(MemoryGuardProvider::class, 'memoryGrowth')]
    public function testCleanCollectsCyclesWhenMemoryGrowthReachesLimit(int $growth, bool $collects): void
    {
        gc_disable();

        $baseline = 16_777_216;

        $guard = new MemoryGuard();

        // the first call collects and records the reported usage as the baseline.
        MockerFunctions::setMemoryUsage($baseline);

        $guard->clean(1);

        MockerFunctions::setMemoryUsage($baseline + $growth);

        for ($i = 0; $i < 25; $i++) {
            $first = new stdClass();
            $second = new stdClass();

            $first->ref = $second;
            $second->ref = $first;
        }

        unset($first, $second);

        $collectedBefore = gc_status()['collected'];

        $guard->clean(1000);

        $collected = gc_status()['collected'] - $collectedBefore;

        MockerFunctions::setMemoryUsage(null);

        gc_enable();

        self::assertSame(
            $collects,
            $collected > 0,
            'A collection must be due only from 8 MiB of growth since the last one.',
        );
    }
}
