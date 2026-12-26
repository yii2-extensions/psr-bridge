<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use PHPUnit\Framework\Attributes\{Group, TestWith};
use yii\base\{InvalidCallException, InvalidConfigException};
use yii\web\Application as WebApplication;
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

use function array_diff_key;
use function array_flip;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function microtime;
use function str_repeat;
use function strlen;

use const PHP_INT_MAX;

/**
 * Unit tests for the worker statistics that {@see Application::getWorkerStats()} returns in stateless mode.
 */
#[Group('http')]
final class ApplicationWorkerStatsTest extends TestCase
{
    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testCountIncludesCurrentAndFailedRequests(): void
    {
        $app = ApplicationFactory::stateless();

        $counts = [];

        $app->resetters[] = static function (Application $app) use (&$counts): void {
            $counts[] = $app->getWorkerStats()['requests'] ?? null;
        };

        foreach (['site/index', 'site/missing-action', 'site/index'] as $route) {
            $app->handle(HelperFactory::createRequest('GET', $route));
            $app->finalize();
            $app->clean();
        }

        self::assertSame(
            [1, 2, 3],
            $counts,
            'Each request must add one, whatever its outcome.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testCountSkipsRequestRejectedWhileAnotherRuns(): void
    {
        $app = ApplicationFactory::stateless();

        $rejected = 0;

        $app->on(
            WebApplication::EVENT_BEFORE_REQUEST,
            static function () use ($app, &$rejected): void {
                try {
                    $app->handle(HelperFactory::createRequest('GET', 'site/index'));
                } catch (InvalidCallException) {
                    $rejected++;
                }
            },
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            1,
            $rejected,
            'Nested request must be rejected.',
        );
        self::assertSame(
            1,
            $app->getWorkerStats()['requests'] ?? null,
            'Rejected request must not count.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testPeakCoversEarlierRequestsAfterApplicationResetsIt(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'on beforeRequest' => static function (): void {
                    memory_reset_peak_usage();
                },
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $block = str_repeat('x', 33_554_432);
        $usage = memory_get_usage();

        self::assertGreaterThanOrEqual(
            $usage,
            $app->getWorkerStats()['memoryPeak'] ?? null,
            'Peak of the current request must be read.',
        );

        self::assertSame(33_554_432, strlen($block), 'Block must stay allocated until here.');

        unset($block);

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertGreaterThanOrEqual(
            $usage,
            $app->getWorkerStats()['memoryPeak'] ?? null,
            'Peak of an earlier request must be kept.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[TestWith([-1, 1])]
    #[TestWith([1, 1])]
    #[TestWith([25, 25])]
    public function testReportsCollectionIntervalInEffect(int $gcInterval, int $expected): void
    {
        $app = ApplicationFactory::stateless(['gcInterval' => $gcInterval]);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            $expected,
            $app->getWorkerStats()['gcInterval'] ?? null,
            'Values below one must read as one.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReportsSettingsAndStart(): void
    {
        $before = microtime(true);

        $app = ApplicationFactory::stateless(
            [
                'persistentComponents' => [3 => 'db', 7 => 'redis*'],
                'resetters' => ['tenant' => static fn(): null => null, 'locale' => static fn(): null => null],
            ],
        );

        $after = microtime(true);

        $app->setMemoryLimit(134_217_728);
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $stats = $app->getWorkerStats();

        self::assertSame(
            [
                'requests' => 1,
                'gcInterval' => 10,
                'persistentComponents' => ['db', 'redis*'],
                'resetters' => 2,
                'memoryLimit' => 120_795_955,
            ],
            array_diff_key($stats, array_flip(['startedAt', 'memoryBaseline', 'memoryPeak'])),
            'Settings of the application must be reported, with 90% of the memory limit.',
        );

        $startedAt = $stats['startedAt'] ?? null;
        $memoryBaseline = $stats['memoryBaseline'] ?? null;

        self::assertGreaterThanOrEqual(
            $before,
            $startedAt,
            'Worker must not start before its application.',
        );
        self::assertLessThanOrEqual(
            $after,
            $startedAt,
            'Start time must be reported and not move with the requests.',
        );
        self::assertGreaterThan(
            0,
            $memoryBaseline,
            'Starting memory must be reported.',
        );
        self::assertGreaterThan(
            $memoryBaseline,
            $stats['memoryPeak'] ?? null,
            'A request must raise the memory.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnsEmptyArrayBeforeFirstRequest(): void
    {
        self::assertSame(
            [],
            ApplicationFactory::stateless()->getWorkerStats(),
            'An application that handled no request is not a worker.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testUnlimitedMemoryReportsNoThreshold(): void
    {
        $app = ApplicationFactory::stateless();

        $app->setMemoryLimit(PHP_INT_MAX);
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertArrayNotHasKey(
            'memoryLimit',
            $app->getWorkerStats(),
            'A worker without a limit is never replaced for its memory.',
        );
    }
}
