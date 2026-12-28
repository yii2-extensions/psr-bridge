<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\di;

use HttpSoft\Message\{Stream, StreamFactory};
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\{StreamFactoryInterface, StreamInterface};
use ReflectionClass;
use RuntimeException;
use TypeError;
use WeakReference;
use yii\di\Instance;
use yii2\extensions\psrbridge\di\{Container, LazyService};
use yii2\extensions\psrbridge\exception\InvalidEntryException;
use yii2\extensions\psrbridge\tests\provider\ContainerProvider;
use yii2\extensions\psrbridge\tests\support\stub\di\{
    Color,
    CountedPart,
    Crate,
    Engine,
    EngineInterface,
    PartFactory,
    Wheel,
};

/**
 * Unit tests for {@see LazyService} as a transient or shared Yii container definition.
 *
 * {@see ContainerProvider} for test case data providers.
 */
#[Group('di')]
final class LazyServiceTest extends TestCase
{
    public function testFactoryArgumentsBelongToEachGhost(): void
    {
        $container = new Container();
        $engine = new Engine();

        $container->setSingleton(
            Engine::class,
            $engine,
        );
        $container->set(
            Color::class,
            LazyService::ghost(
                Color::class,
                static fn(\yii\di\Container $di, array $params, array $config): array => [
                    [
                        'name' => [
                            $di,
                            $params,
                        ],
                        ...$config,
                    ],
                ],
            ),
            ['engine' => Instance::of(Engine::class)],
        );

        $first = $container->get(
            Color::class,
            ['visitor' => 'first'],
            ['shade' => 1],
        );
        $second = $container->get(
            Color::class,
            ['visitor' => 'second'],
            ['shade' => 2],
        );

        self::assertNotSame(
            $first,
            $second,
            'Each resolution must create its own ghost.',
        );
        self::assertSame(
            2,
            $second->shade,
            'Each initializer must get its own configuration.',
        );
        self::assertSame(
            1,
            $first->shade,
            'Later calls must preserve earlier configuration.',
        );
        self::assertSame(
            [
                $container, [
                    'engine' => $engine,
                    'visitor' => 'first',
                ],
            ],
            $first->nameSeenByInit,
            'The initializer must receive the container and resolved arguments.',
        );
        self::assertSame(
            [
                $container, [
                    'engine' => $engine,
                    'visitor' => 'second',
                ],
            ],
            $second->nameSeenByInit,
            'The second set of arguments must be separate.',
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFailedInitializationCanBeRetriedOnTheSameObject(bool $proxy): void
    {
        $attempts = 0;

        $container = new Container();

        $arguments = static function () use (&$attempts): array {
            if (++$attempts === 1) {
                throw new RuntimeException(
                    'Unavailable.',
                );
            }

            return [42];
        };

        $container->setSingleton(
            Engine::class,
            $proxy
                ? LazyService::proxy(Engine::class, static fn(): Engine => new Engine(...$arguments()))
                : LazyService::ghost(Engine::class, $arguments),
        );

        $engine = $container->get(Engine::class);

        try {
            self::fail(
                "The first access unexpectedly returned '{$engine->power}'.",
            );
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unavailable.',
                $exception->getMessage(),
                'The original error must reach the caller.',
            );
        }

        self::assertSame(
            $engine,
            $container->get(Engine::class),
            'The failed attempt must preserve identity.',
        );
        self::assertSame(
            42,
            $engine->power,
            'A later access must retry initialization.',
        );
        self::assertSame(
            2,
            $attempts,
            'The initializer must run once per attempt.',
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testFirstWriteConstructsOnceAndReleasesTheFactoryArguments(bool $proxy): void
    {
        $container = new Container();

        $container->setSingleton(
            Crate::class,
            $proxy
                ? LazyService::proxy(Crate::class, static fn(): Crate => new Crate())
                : LazyService::ghost(Crate::class, static fn(): array => []),
        );

        $before = CountedPart::$created;

        $argument = new Engine();

        $reference = WeakReference::create($argument);

        try {
            $crate = $container->get(
                Crate::class,
                [$argument],
            );

            unset($argument);

            self::assertSame(
                $before,
                CountedPart::$created,
                'The default part must still be pending.',
            );
            self::assertNotNull(
                $reference->get(),
                'The pending initializer needs the factory arguments.',
            );

            $crate->part = 'replacement';

            self::assertSame(
                'replacement',
                $crate->part,
                'The write must follow construction.',
            );
            self::assertSame(
                $before + 1,
                CountedPart::$created,
                'The constructor must run once.',
            );
            self::assertNull(
                $reference->get(),
                'The initialized service must release the factory arguments.',
            );
        } finally {
            CountedPart::$created = $before;
        }
    }

    public function testGhostAcceptsAnInvokableArgumentProvider(): void
    {
        $container = new Container();
        $arguments = new class {
            public int $calls = 0;

            /**
             * @return array{power: int}
             */
            public function __invoke(): array
            {
                $this->calls++;

                return ['power' => 42];
            }
        };

        $container->set(
            EngineInterface::class,
            LazyService::ghost(Engine::class, $arguments),
        );

        $engine = $container->get(EngineInterface::class);

        self::assertSame(
            0,
            $arguments->calls,
            'The provider must wait for the first state access.',
        );
        self::assertInstanceOf(
            Engine::class,
            $engine,
            'The interface must resolve to the configured class.',
        );
        self::assertSame(
            42,
            $engine->power,
            'The constructor must receive the named argument.',
        );
        self::assertSame(
            $engine,
            new ReflectionClass(Engine::class)->initializeLazyObject($engine),
            'The constructor must run on the injected ghost.',
        );
        self::assertSame(
            1,
            $arguments->calls,
            'The provider must run once.',
        );
    }

    public function testOnlyAnExplicitDefinitionDefersInitialization(): void
    {
        $container = new Container();

        $calls = 0;

        $container->setSingleton(
            EngineInterface::class,
            new LazyService(
                Engine::class,
                static function () use (&$calls): array {
                    $calls++;

                    return ['power' => '12'];
                },
            ),
        );

        $reflection = new ReflectionClass(Engine::class);

        self::assertInstanceOf(
            ContainerInterface::class,
            $container,
            'The container must expose PSR-11.',
        );
        self::assertTrue(
            $container->has(EngineInterface::class),
            'The service ID must be registered.',
        );

        $engine = $container->get(EngineInterface::class);

        self::assertInstanceOf(
            Engine::class,
            $engine,
            'The ghost must have the concrete class.',
        );
        self::assertTrue(
            $reflection->isUninitializedLazyObject($engine),
            'Resolution must return a native ghost.',
        );
        self::assertTrue(
            $container->hasSingleton(EngineInterface::class, true),
            'The container must own the ghost.',
        );
        self::assertSame(
            $engine,
            $container->get(EngineInterface::class),
            'Lookups must share the pending ghost.',
        );
        self::assertSame(
            0,
            $calls,
            'Looking up a service must leave its state untouched.',
        );
        self::assertSame(
            12,
            $engine->power,
            'The first read must see the initialized state.',
        );
        self::assertSame(
            12,
            $engine->power,
            'A second read must keep the same state.',
        );
        self::assertSame(
            1,
            $calls,
            'Only the first read must run the initializer.',
        );
        self::assertSame(
            $engine,
            $reflection->initializeLazyObject($engine),
            'A ghost must initialize in place.',
        );

        $container->set(
            EngineInterface::class,
            Engine::class,
        );

        self::assertFalse(
            $reflection->isUninitializedLazyObject($container->get(EngineInterface::class)),
            'An ordinary definition must build its object immediately.',
        );
    }

    public function testProxyAcceptsAFactoryForANonPublicConstructor(): void
    {
        $container = new Container();

        $container->set(
            Instance::class,
            LazyService::proxy(Instance::class, static fn(): Instance => Instance::of(Engine::class)),
        );

        self::assertSame(
            Engine::class,
            $container->get(Instance::class)->id,
            'The named factory must control construction.',
        );
    }

    public function testProxyDefersThePsr17FactoryUntilTheStreamIsRead(): void
    {
        $calls = 0;
        $container = new Container();

        $container->set(
            StreamFactoryInterface::class,
            StreamFactory::class,
        );
        $container->setSingleton(
            StreamInterface::class,
            LazyService::proxy(
                Stream::class,
                static function (\yii\di\Container $di) use (&$calls): StreamInterface {
                    $calls++;

                    return $di->get(StreamFactoryInterface::class)->createStream('Return within 30 days.');
                },
            ),
        );

        $stream = $container->get(StreamInterface::class);

        self::assertSame(
            $stream,
            $container->get(StreamInterface::class),
            'A singleton must share the pending proxy.',
        );
        self::assertSame(
            0,
            $calls,
            'Resolving the proxy must leave the stream unopened.',
        );
        self::assertSame(
            'Return within 30 days.',
            $stream->getContents(),
            'The first read must reach the real stream.',
        );
        self::assertTrue(
            $stream->eof(),
            'The proxy must preserve the stream position.',
        );
        self::assertSame(
            1,
            $calls,
            'The stream must open once.',
        );

        $stream->close();
    }

    public function testProxyForwardsWritesToADistinctInstanceWithoutAConstructor(): void
    {
        $container = new Container();
        $wheel = new Wheel();

        $container->setSingleton(
            Wheel::class,
            LazyService::proxy(Wheel::class, static fn(): Wheel => $wheel),
        );

        $proxy = $container->get(Wheel::class);
        $reflection = new ReflectionClass(Wheel::class);

        self::assertTrue(
            $reflection->isUninitializedLazyObject($proxy),
            'The proxy must start uninitialized.',
        );
        self::assertNotSame(
            $wheel,
            $proxy,
            'The proxy must have its own identity.',
        );

        $proxy->size = 17;

        self::assertSame(
            17,
            $wheel->size,
            'The first write must update the factory result.',
        );
        self::assertSame(
            $wheel,
            $reflection->initializeLazyObject($proxy),
            'Reflection must return the real instance.',
        );

        $wheel->size = 18;

        self::assertSame(
            18,
            $proxy->size,
            'Changes to the real instance must be visible.',
        );
        self::assertSame(
            $proxy,
            $container->get(Wheel::class),
            'The container must keep the proxy after initialization.',
        );
    }

    public function testProxyPassesEachResolutionToTheInvokableFactory(): void
    {
        $container = new Container();
        $engine = new Engine();

        $container->setSingleton(
            Engine::class,
            $engine,
        );
        $container->set(
            Color::class,
            LazyService::proxy(Color::class, new PartFactory()),
            ['engine' => Instance::of(Engine::class)],
        );

        $first = $container->get(
            Color::class,
            ['visitor' => 'first'],
            ['shade' => 1],
        );
        $second = $container->get(
            Color::class,
            ['visitor' => 'second'],
            ['shade' => 2],
        );

        self::assertNotSame(
            $first,
            $second,
            'Each resolution must create a fresh proxy.',
        );
        self::assertSame(
            ['shade' => 2],
            $second->shade,
            'The second configuration must reach the factory.',
        );
        self::assertSame(
            [
                'engine' => $engine,
                'visitor' => 'first',
            ],
            $first->name,
            'The first proxy must keep its resolved arguments.',
        );
        self::assertSame(
            ['shade' => 1],
            $first->shade,
            'Later resolutions must preserve earlier configuration.',
        );
    }

    /**
     * @param class-string $class
     */
    #[DataProviderExternal(ContainerProvider::class, 'unsupportedLazyServices')]
    public function testThrowInvalidEntryExceptionForUnsupportedClass(string $class): void
    {
        $this->expectException(InvalidEntryException::class);
        $this->expectExceptionMessage(
            $class,
        );

        new LazyService($class, static fn(): array => []);
    }

    /**
     * @param class-string $class
     */
    #[DataProviderExternal(ContainerProvider::class, 'unsupportedLazyProxies')]
    public function testThrowInvalidEntryExceptionForUnsupportedProxy(string $class): void
    {
        $this->expectException(InvalidEntryException::class);
        $this->expectExceptionMessage(
            $class,
        );

        LazyService::proxy($class, static fn(): never => self::fail('The factory must stay idle.'));
    }

    public function testThrowTypeErrorWhenTheProxyFactoryReturnsAnIncompatibleObject(): void
    {
        $container = new Container();

        $container->set(
            Engine::class,
            LazyService::proxy(Engine::class, static fn(): Wheel => new Wheel()),
        );

        $engine = $container->get(Engine::class);

        $this->expectException(TypeError::class);

        $engine->power = 10;
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUnusedServiceReleasesItsArgumentsWithoutInitialization(bool $proxy): void
    {
        $container = new Container();
        $initializer = static function (): never {
            self::fail('An unused instance must never be initialized.');
        };

        $container->set(
            Engine::class,
            $proxy ? LazyService::proxy(Engine::class, $initializer) : LazyService::ghost(Engine::class, $initializer),
        );

        $argument = new Engine();

        $reference = WeakReference::create($argument);

        $engine = $container->get(
            Engine::class,
            [$argument],
        );

        unset($engine, $argument);

        self::assertNull(
            $reference->get(),
            'Discarding an unused service must release its arguments.',
        );
    }
}
