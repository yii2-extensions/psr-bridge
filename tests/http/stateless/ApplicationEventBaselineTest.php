<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use PHPForge\Support\ReflectionHelper;
use PHPUnit\Framework\Attributes\Group;
use ReflectionException;
use yii\base\{Behavior, InvalidConfigException};
use yii\caching\ArrayCache;
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\support\stub\{BehaviorComponent, CounterBehavior};
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

/**
 * Unit tests for {@see Application} event handler state of the application and its persistent components between
 * requests in stateless mode.
 */
#[Group('http')]
final class ApplicationEventBaselineTest extends TestCase
{
    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testApplicationConfigHandlerRunsOncePerTriggerAfterRequestsWithoutTheEvent(): void
    {
        $calls = 0;

        $app = ApplicationFactory::stateless(
            [
                'on custom' => static function () use (&$calls): void {
                    $calls++;
                },
            ],
        );

        for ($i = 0; $i < 3; $i++) {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));
            $app->finalize();
        }

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));
        $app->trigger('custom');

        self::assertSame(
            1,
            $calls,
            'Config replay must not stack the handler.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     * @throws ReflectionException if the property does not exist or is inaccessible.
     */
    public function testBehaviorDeclaredByApplicationFromConfigHandlesEventInEveryRequest(): void
    {
        /**
         * @var array<string, mixed> $config
         */
        $config = ReflectionHelper::inaccessibleProperty(
            ApplicationFactory::stateless(['params' => ['withCounter' => true]]),
            'config',
        );

        $app = new class ($config) extends Application {
            /**
             * @return array<string, class-string>
             */
            public function behaviors(): array
            {
                return ($this->params['withCounter'] ?? false) === true ? ['counter' => CounterBehavior::class] : [];
            }
        };

        for ($i = 0; $i < 3; $i++) {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));
            $app->trigger('custom');

            $behavior = $app->getBehavior('counter');

            self::assertInstanceOf(
                CounterBehavior::class,
                $behavior,
                'Behavior must be declared from the configured application.',
            );
            self::assertSame(
                1,
                $behavior->calls,
                'Behavior must start each request without state and handle its event.',
            );

            $app->finalize();
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testBehaviorDeclaredByPersistentComponentKeepsHandlingEventAfterItFired(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => ['tracker' => ['class' => BehaviorComponent::class]],
                'persistentComponents' => ['tracker'],
            ],
        );

        $tracker = null;

        for ($i = 0; $i < 3; $i++) {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            $tracker = $app->get('tracker');

            self::assertInstanceOf(
                BehaviorComponent::class,
                $tracker,
                'Precondition: tracker must be the configured component.',
            );

            $tracker->trigger('custom');
            $app->finalize();
        }

        $behavior = $tracker?->getBehavior('counter');

        self::assertInstanceOf(
            CounterBehavior::class,
            $behavior,
            'Precondition: declared behavior must be attached.',
        );
        self::assertSame(
            3,
            $behavior->calls,
            'Behavior must handle the event in every request.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testBehaviorOnPersistentComponentKeepsHandlingEventAfterItFired(): void
    {
        $behavior = new class extends Behavior {
            public int $calls = 0;

            /**
             * @return array<string, string>
             */
            public function events(): array
            {
                return ['custom' => 'onCustom'];
            }

            public function onCustom(): void
            {
                $this->calls++;
            }
        };

        $app = ApplicationFactory::stateless(
            [
                'components' => ['cache' => ['class' => ArrayCache::class, 'as counter' => $behavior]],
            ],
        );

        for ($i = 0; $i < 3; $i++) {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            $cache = $app->get('cache');

            self::assertInstanceOf(
                ArrayCache::class,
                $cache,
                'Precondition: cache must be the configured component.',
            );

            $cache->trigger('custom');
            $app->finalize();
        }

        self::assertSame(
            3,
            $behavior->calls,
            'Behavior must handle the event in every request.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testHandlerAttachedToPersistentComponentDuringRequestDoesNotReachNextRequest(): void
    {
        $calls = 0;

        $app = ApplicationFactory::stateless(['components' => ['cache' => ['class' => ArrayCache::class]]]);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $cache = $app->get('cache');

        self::assertInstanceOf(
            ArrayCache::class,
            $cache,
            'Precondition: cache must be the configured component.',
        );

        // an action attaches a handler for the current visitor; the event does not fire in this request.
        $cache->on(
            'custom',
            static function () use (&$calls): void {
                $calls++;
            },
        );

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $cache->trigger('custom');

        self::assertSame(
            0,
            $calls,
            'Handler of the previous request must be detached.',
        );
    }
}
