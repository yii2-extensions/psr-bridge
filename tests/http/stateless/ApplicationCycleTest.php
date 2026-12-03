<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use ArrayObject;
use PHPUnit\Framework\Attributes\Group;
use Throwable;
use yii\base\{Event, InvalidCallException, InvalidConfigException};
use yii\log\Logger;
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\http\{Application, Response};
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

use function array_filter;
use function count;

/**
 * Unit tests for overlapping {@see Application::handle()} and {@see Application::finalize()} cycles in stateless mode.
 */
#[Group('http')]
final class ApplicationCycleTest extends TestCase
{
    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testHandleClosesUnfinalizedCycleAsFailedEmission(): void
    {
        $afterSend = 0;
        $resets = 0;

        Event::on(
            Response::class,
            Response::EVENT_AFTER_SEND,
            static function () use (&$afterSend): void {
                $afterSend++;
            },
        );

        $app = ApplicationFactory::stateless(
            [
                'flushLogger' => false,
                'resetters' => [
                    static function () use (&$resets): void {
                        $resets++;
                    },
                ],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            0,
            $resets,
            'Precondition: nothing is cleaned before the cycle ends.',
        );

        $this->assertSiteIndexJsonResponse($app->handle(HelperFactory::createRequest('GET', 'site/index')));

        self::assertSame(
            1,
            $resets,
            'Cleanup of the unfinalized cycle must run.',
        );
        self::assertSame(
            0,
            $afterSend,
            'After-send must not fire for an unfinalized cycle.',
        );

        $warnings = array_filter(
            $app->getLog()->getLogger()->messages,
            static fn(array $message): bool => $message[0] === Message::HANDLE_CYCLE_NOT_FINALIZED->getMessage()
                && $message[1] === Logger::LEVEL_WARNING,
        );

        self::assertCount(
            1,
            $warnings,
            'One warning must report the unfinalized cycle.',
        );

        $app->finalize();

        self::assertSame(
            2,
            $resets,
            'Second cycle must be cleaned by its own finalization.',
        );
        self::assertSame(
            0,
            $afterSend,
            'Class-level handler is removed by the first cleanup.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testHandleDoesNotWarnAfterFinalizedCycle(): void
    {
        $app = ApplicationFactory::stateless(['flushLogger' => false]);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));
        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            0,
            count(
                array_filter(
                    $app->getLog()->getLogger()->messages,
                    static fn(array $message): bool => $message[1] === Logger::LEVEL_WARNING,
                ),
            ),
            'A finalized cycle must not be reported.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testThrowInvalidCallExceptionWhenHandleRunsInsideHandle(): void
    {
        $nested = null;
        $depth = new ArrayObject();
        $app = null;

        $app = ApplicationFactory::stateless(
            [
                'on beforeRequest' => static function () use (&$app, &$nested, $depth): void {
                    // without the guard the nested call would reach this handler again; nest once only.
                    if ($depth->count() > 0) {
                        return;
                    }

                    $depth->append(true);

                    try {
                        $app?->handle(HelperFactory::createRequest('GET', 'site/index'));
                    } catch (Throwable $e) {
                        $nested = $e;
                    } finally {
                        $depth->exchangeArray([]);
                    }
                },
            ],
        );

        $this->assertSiteIndexJsonResponse($app->handle(HelperFactory::createRequest('GET', 'site/index')));

        self::assertInstanceOf(
            InvalidCallException::class,
            $nested,
            'Nested call must be rejected.',
        );
        self::assertSame(
            Message::HANDLE_ALREADY_RUNNING->getMessage(),
            $nested->getMessage(),
            'Message must name the overlap.',
        );

        $app->finalize();

        $nested = null;

        $this->assertSiteIndexJsonResponse($app->handle(HelperFactory::createRequest('GET', 'site/index')));

        self::assertInstanceOf(
            InvalidCallException::class,
            $nested,
            'Guard must be released and applied again on the next cycle.',
        );
    }
}
