<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use PHPForge\Support\ReflectionHelper;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, PreserveGlobalState, RunTestsInSeparateProcesses, TestWith};
use ReflectionException;
use ReflectionMethod;
use stdClass;
use yii\base\InvalidConfigException;
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\provider\ApplicationProvider;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, MockerExtension, TestCase};
use yii2\extensions\psrbridge\worker\MemoryGuard;

use function array_fill;
use function array_map;
use function end;
use function gc_disable;
use function gc_enable;
use function gc_status;
use function ini_get;
use function ini_set;
use function memory_get_usage;
use function ob_get_level;
use function ob_start;
use function restore_error_handler;
use function set_error_handler;
use function str_repeat;
use function strlen;

use const PHP_INT_MAX;

/**
 * Unit tests for {@see \yii2\extensions\psrbridge\http\Application} memory handling in stateless mode.
 *
 * Runs each case in a fresh process so suite coverage cannot affect PHP memory-limit changes.
 *
 * {@see ApplicationProvider} for test case data providers.
 */
#[Group('http')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ApplicationMemoryTest extends TestCase
{
    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(ApplicationProvider::class, 'memoryThreshold')]
    public function testCleanBehaviorWithDifferentMemoryLimits(string $memoryLimit, string $assertionMessage): void
    {
        $originalLimit = ini_get('memory_limit');

        ini_set('memory_limit', $memoryLimit);

        $app = ApplicationFactory::stateless();

        $app->handle(HelperFactory::createServerRequestCreator()->createFromGlobals());

        self::assertFalse($app->clean(), $assertionMessage);

        ini_set('memory_limit', $originalLimit);
    }

    #[DataProviderExternal(ApplicationProvider::class, 'everyCallCollectionIntervals')]
    public function testCleanCollectsCyclesOnEveryCallForInterval(int $gcInterval): void
    {
        gc_disable();

        $app = ApplicationFactory::stateless();

        $app->gcInterval = $gcInterval;

        $collected = [];

        for ($call = 0; $call < 3; $call++) {
            $collected[] = $this->collectedByClean($app);
        }

        gc_enable();

        foreach ($collected as $call => $count) {
            self::assertGreaterThan(
                0,
                $count,
                "Call #{$call} must collect the cycles left before it.",
            );
        }
    }

    public function testCleanCollectsCyclesOnEveryTenthCallByDefault(): void
    {
        gc_disable();

        $app = ApplicationFactory::stateless();

        // the first call of a worker collects whatever the interval is, because memory growth is measured from zero;
        // it restarts the count and sets the baseline for the calls below.
        $primed = $this->collectedByClean($app);

        $collected = [];

        for ($call = 1; $call <= 10; $call++) {
            $collected[$call] = $this->collectedByClean($app);
        }

        gc_enable();

        self::assertGreaterThan(
            0,
            $primed,
            'Setup: the priming call must collect.',
        );
        self::assertSame(
            [
                1 => false,
                2 => false,
                3 => false,
                4 => false,
                5 => false,
                6 => false,
                7 => false,
                8 => false,
                9 => false,
                10 => true,
            ],
            array_map(static fn(int $count): bool => $count > 0, $collected),
            'Only the tenth call must collect.',
        );
    }

    public function testCleanCollectsCyclesOnlyOnEveryIntervalCall(): void
    {
        gc_disable();

        $app = ApplicationFactory::stateless();

        // with an interval of one the call collects whatever the memory usage is, so the calls below start counting
        // from a known baseline.
        $app->gcInterval = 1;

        $app->clean();

        $app->gcInterval = 3;

        $collected = [];

        for ($call = 1; $call <= 6; $call++) {
            $collected[$call] = $this->collectedByClean($app);
        }

        gc_enable();

        self::assertSame(
            [1 => false, 2 => false, 3 => true, 4 => false, 5 => false, 6 => true],
            array_map(static fn(int $count): bool => $count > 0, $collected),
            'Only every third call must collect.',
        );
    }

    public function testCleanCollectsCyclesWhenMemoryGrowsBeforeTheInterval(): void
    {
        gc_disable();

        $app = ApplicationFactory::stateless();

        // collects with an interval of one, which sets the memory baseline the growth is measured from.
        $app->gcInterval = 1;

        $app->clean();

        $app->gcInterval = 1000;

        $withoutGrowth = $this->collectedByClean($app);

        // 9 MiB held by the test, above the 8 MiB of growth that makes a collection due.
        $block = str_repeat('x', 9 * 1_048_576);

        $withGrowth = $this->collectedByClean($app);
        $afterGrowth = $this->collectedByClean($app);

        gc_enable();

        self::assertSame(
            9 * 1_048_576,
            strlen($block),
            'Setup: the block must still be allocated.',
        );
        self::assertSame(
            0,
            $withoutGrowth,
            'No collection is due before the interval without growth.',
        );
        self::assertGreaterThan(
            0,
            $withGrowth,
            'Memory growth must make a collection due.',
        );
        self::assertSame(
            0,
            $afterGrowth,
            'Growth is measured from the last collection.',
        );
    }

    public function testCleanCollectsCyclesWhenMemoryReachesTheThresholdBeforeTheInterval(): void
    {
        gc_disable();

        $app = ApplicationFactory::stateless();

        // collects with an interval of one, which sets the memory baseline the growth is measured from.
        $app->gcInterval = 1;

        $app->clean();

        $app->gcInterval = 1000;

        // one byte: any usage is above the threshold.
        $app->setMemoryLimit(1);

        $this->createReferenceCycles();

        $collectedBefore = gc_status()['collected'];

        $recycle = $app->clean();

        $collected = gc_status()['collected'] - $collectedBefore;

        gc_enable();

        self::assertGreaterThan(
            0,
            $collected,
            'Threshold must force a collection.',
        );
        self::assertTrue(
            $recycle,
            "Usage still above the threshold must yield 'true'.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testCleanReturnsTrueWhenMemoryUsageIsExactlyPercentThreshold(): void
    {
        $app = ApplicationFactory::stateless();

        $app->handle(HelperFactory::createServerRequestCreator()->createFromGlobals());

        $currentUsage = memory_get_usage(true);

        $exactLimit = (int) ($currentUsage / 0.9);

        $app->setMemoryLimit($exactLimit);

        self::assertTrue(
            $app->clean(),
            "Should return 'true' when memory usage is exactly at '90%' threshold (boundary condition).",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testClearOutputCleansLocalBuffers(): void
    {
        $levels = [];

        ob_start();
        $levels[] = ob_get_level();
        ob_start();
        $levels[] = ob_get_level();
        ob_start();
        $levels[] = ob_get_level();

        $app = ApplicationFactory::stateless();

        $app->handle(HelperFactory::createServerRequestCreator()->createFromGlobals());

        self::assertGreaterThanOrEqual(
            3,
            end($levels),
            "Should have at least '3' output buffer levels before clearing output.",
        );

        $app->errorHandler->clearOutput();

        $closed = true;

        foreach ($levels as $level) {
            $closed = $closed && (ob_get_level() < $level);
        }

        self::assertTrue(
            $closed,
            "Should close all local output buffers after calling 'clearOutput()'.",
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFixtureCleanupRestoresErrorHandler(bool $alreadyUnregistered): void
    {
        $before = set_error_handler(static fn(): bool => false);

        restore_error_handler();

        $app = ApplicationFactory::stateless();

        $app->handle(HelperFactory::createServerRequestCreator()->createFromGlobals());

        if ($alreadyUnregistered) {
            $app->errorHandler->unregister();
        }

        $this->closeApplication();

        $after = set_error_handler(static fn(): bool => false);
        restore_error_handler();

        self::assertTrue(
            $before === $after,
            'Fixture cleanup must restore the original error handler exactly once.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(ApplicationProvider::class, 'garbageCollection')]
    public function testGarbageCollectionWithDifferentLoads(
        string $memoryLimit,
        int $iterations,
        bool $shouldCollectCycles,
        string $assertionMessage,
    ): void {
        $originalLimit = ini_get('memory_limit');

        ini_set('memory_limit', $memoryLimit);

        gc_disable();

        $app = ApplicationFactory::stateless();

        // collects on every call, so the single call below does not depend on the default interval.
        $app->gcInterval = 1;

        for ($i = 0; $i < $iterations; $i++) {
            $circular = new stdClass();

            $circular->self = $circular;

            $circular->data = array_fill(0, 100, "data-{$i}");

            $_SERVER = [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => "site/index?iteration={$i}",
            ];

            $response = $app->handle(HelperFactory::createServerRequestCreator()->createFromGlobals());

            $obj1 = new stdClass();
            $obj2 = new stdClass();

            $obj1->ref = $obj2;
            $obj2->ref = $obj1;
            $obj1->circular = $circular;

            unset($circular, $obj1, $obj2, $response);
        }

        if ($shouldCollectCycles === false) {
            $this->expectNotToPerformAssertions();
        }

        $gcStatsBefore = gc_status();

        // allocated bytes, not the memory obtained from the system: that one moves in whole 2 MiB chunks, so a
        // single chunk taken while collecting would look like growth although the cycles were freed.
        $memoryBefore = memory_get_usage();

        $app->clean();

        $memoryAfter = memory_get_usage();
        $gcStatsAfter = gc_status();

        gc_enable();

        $cyclesCollected = $gcStatsAfter['collected'] - $gcStatsBefore['collected'];

        if ($shouldCollectCycles) {
            self::assertGreaterThan(0, $cyclesCollected, $assertionMessage);
            self::assertLessThan($memoryBefore, $memoryAfter, $assertionMessage);
        }

        ini_set('memory_limit', $originalLimit);
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testMemoryLimitHandlesUnlimitedValues(): void
    {
        $originalLimit = ini_get('memory_limit');

        ini_set('memory_limit', '-1');

        $app = ApplicationFactory::stateless();

        self::assertSame(
            PHP_INT_MAX,
            $app->getMemoryLimit(),
            "Before 'handle()' memory limit should be PHP_INT_MAX when set to '-1' (unlimited).",
        );

        $app->handle(HelperFactory::createServerRequestCreator()->createFromGlobals());
        $app->clean();

        self::assertSame(
            PHP_INT_MAX,
            $app->getMemoryLimit(),
            "After 'clean()' memory limit should remain PHP_INT_MAX when set to '-1'.",
        );

        ini_set('memory_limit', $originalLimit);
    }

    /**
     * @throws ReflectionException if the method does not exist or is inaccessible.
     */
    #[DataProviderExternal(ApplicationProvider::class, 'parseMemoryLimit')]
    public function testParseMemoryLimitHandlesAllCasesCorrectly(
        string $input,
        int $expected,
        string $assertionMessage,
    ): void {
        // invoke the static method without an object, which PHP 8.6 deprecates for static methods.
        self::assertSame(
            $expected,
            (new ReflectionMethod(MemoryGuard::class, 'parseMemoryLimit'))->invoke(null, $input),
            $assertionMessage,
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     * @throws ReflectionException if the property does not exist or is inaccessible.
     */
    #[TestWith([-1])]
    #[TestWith([0])]
    public function testSetMemoryLimitWithNonPositiveValueTriggersRecalculation(int $memoryLimit): void
    {
        $originalLimit = ini_get('memory_limit');

        ini_set('memory_limit', '256M');

        $app = ApplicationFactory::stateless();

        $app->handle(HelperFactory::createServerRequestCreator()->createFromGlobals());

        $firstMemoryLimit = $app->getMemoryLimit();
        $memoryGuard = ReflectionHelper::inaccessibleProperty($app, 'memoryGuard');

        self::assertInstanceOf(
            MemoryGuard::class,
            $memoryGuard,
            'Memory state must live in the memory guard.',
        );

        $shouldRecalculateMemoryLimit = ReflectionHelper::inaccessibleProperty(
            $memoryGuard,
            'shouldRecalculateMemoryLimit',
        );

        self::assertFalse(
            $shouldRecalculateMemoryLimit,
            "'shouldRecalculateMemoryLimit' should remain 'false' after 'handle()' if 'setMemoryLimit()' was not "
            . 'called.',
        );
        self::assertSame(
            268_435_456,
            $firstMemoryLimit,
            "Baseline should reflect '256M' ('268_435_456 bytes') before triggering recalculation.",
        );

        $app->setMemoryLimit($memoryLimit);
        $shouldRecalculateMemoryLimit = ReflectionHelper::inaccessibleProperty(
            $memoryGuard,
            'shouldRecalculateMemoryLimit',
        );

        self::assertTrue(
            $shouldRecalculateMemoryLimit,
            "'shouldRecalculateMemoryLimit' should be 'true' after calling 'setMemoryLimit()' with a non-positive "
            . 'value.',
        );

        ini_set('memory_limit', '128M');

        // after setting non-positive value, it should recalculate from the system
        $secondMemoryLimit = $app->getMemoryLimit();

        self::assertSame(
            134_217_728,
            $secondMemoryLimit,
            "'getMemoryLimit()' should return '128M' ('134_217_728 bytes') after recalculation from system when a "
            . 'non-positive override is applied.',
        );
        self::assertNotSame(
            $firstMemoryLimit,
            $secondMemoryLimit,
            "'getMemoryLimit()' should return a different value after recalculation when the system limit changes.",
        );

        ini_set('memory_limit', $originalLimit);
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(ApplicationProvider::class, 'memoryLimitPositive')]
    public function testSetMemoryLimitWithPositiveValueSetsLimitDirectly(
        int $memoryLimit,
        string $assertionMessage,
    ): void {
        $app = ApplicationFactory::stateless();

        $app->setMemoryLimit($memoryLimit);

        $limitBeforeRequest = $app->getMemoryLimit();

        self::assertSame(
            $memoryLimit,
            $limitBeforeRequest,
            $assertionMessage,
        );

        $app->handle(HelperFactory::createServerRequestCreator()->createFromGlobals());

        $limitAfterRequest = $app->getMemoryLimit();

        self::assertSame(
            $memoryLimit,
            $limitAfterRequest,
            'Explicit limit must survive request handling.',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        MockerExtension::load();
    }

    /**
     * Leaves unreachable reference cycles, calls `clean()` and returns how many values the collector reclaimed.
     *
     * @param Application<\yii\web\IdentityInterface> $app Application under test.
     */
    private function collectedByClean(Application $app): int
    {
        $this->createReferenceCycles();

        $before = gc_status()['collected'];

        $app->clean();

        return gc_status()['collected'] - $before;
    }

    /**
     * Leaves unreachable reference cycles for the collector.
     */
    private function createReferenceCycles(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $first = new stdClass();
            $second = new stdClass();

            $first->ref = $second;
            $second->ref = $first;
        }
    }
}
