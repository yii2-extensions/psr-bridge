<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\di;

use Error;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use ReflectionException;
use RuntimeException;
use stdClass;
use yii\base\InvalidConfigException;
use yii\db\Connection;
use yii\di\Instance;
use yii2\extensions\psrbridge\di\Container;
use yii2\extensions\psrbridge\exception\EntryNotInstantiableException;
use yii2\extensions\psrbridge\tests\provider\ContainerProvider;
use yii2\extensions\psrbridge\tests\support\stub\di\{
    BareConfigurable,
    BrokenPart,
    Car,
    Color,
    Door,
    Engine,
    EngineInterface,
    Garage,
    Hitch,
    HitchInterface,
    Level,
    NullConfig,
    PlainList,
    Toolbox,
    Tow,
    Wheel,
};
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, TestCase};

/**
 * Unit tests for {@see Container} definitions, constructor arguments, property values and references.
 *
 * Adapts the cases of Yii's own container and `Instance` tests.
 *
 * {@see ContainerProvider} for test case data providers.
 */
#[Group('di')]
final class ContainerTest extends TestCase
{
    public function testAliasReturnsSingletonOfItsTarget(): void
    {
        $container = new Container();

        $container->setSingletons(
            [
                'engine' => Engine::class,
                'alias' => Instance::of('engine'),
                'nested' => ['class' => Instance::of('alias')],
            ],
        );

        $engine = $container->get('engine');

        self::assertInstanceOf(
            Engine::class,
            $engine,
            'Alias must lead to the class.',
        );
        self::assertSame(
            $engine,
            $container->get('alias'),
            'Alias must share the instance of its target.',
        );
        self::assertSame(
            $engine,
            $container->get('nested'),
            "Reference under 'class' must be followed.",
        );
        self::assertSame(
            $engine,
            $container->get(Instance::of('engine')),
            'Reference must be accepted as an ID.',
        );
    }

    /**
     * @param array<mixed> $registered
     * @param array<mixed> $given
     * @param array<mixed> $expected
     */
    #[DataProviderExternal(ContainerProvider::class, 'constructorArguments')]
    public function testArgumentsAreMergedByNameOrPosition(array $registered, array $given, array $expected): void
    {
        $container = new Container();

        $container->set(
            'params',
            Door::class,
            $registered,
        );
        $container->set(
            'key',
            [
                'class' => Door::class,
                '__construct()' => $registered,
            ],
        );

        foreach (['params', 'key'] as $id) {
            $door = $container->get($id, $given);

            self::assertInstanceOf(
                Door::class,
                $door,
                'Entry must build its class.',
            );
            self::assertSame(
                $expected,
                [
                    $door->color,
                    $door->name,
                ],
                "Arguments registered as '{$id}' must be merged with those of the call.",
            );
        }
    }

    public function testArgumentsBeyondTheDeclaredOnesReachTheVariadicParameter(): void
    {
        $container = new Container();

        $container->set(
            EngineInterface::class,
            Engine::class,
        );

        $byPosition = $container->get(
            Garage::class,
            [
                2 => 'north',
                3 => 'a',
                4 => 'b',
            ],
        );
        $byName = $container->get(
            Garage::class,
            [
                'label' => 'south',
                'extra' => 'c',
            ],
        );

        self::assertSame(
            [
                'north',
                [
                    'a',
                    'b',
                ],
            ],
            [
                $byPosition->label,
                $byPosition->slots,
            ],
            'Extra positions must be kept in order.',
        );
        self::assertSame(
            [
                'south',
                ['c'],
            ],
            [
                $byName->label,
                $byName->slots,
            ],
            'Extra name must be added at the end.',
        );
    }

    public function testArgumentsOfConfigOnlyClassReplaceItsConfiguration(): void
    {
        $container = new Container();

        $byParams = $container->get(
            Color::class,
            [['name' => 'red']],
        );
        $byKey = $container->get(
            Color::class,
            [],
            ['__construct()' => [['name' => 'blue']]],
        );

        self::assertSame(
            [
                'red',
                'blue',
            ],
            [
                $byParams->name,
                $byKey->name,
            ],
            'First argument must be the configuration.',
        );
    }

    public function testArgumentsOfVariadicOnlyConstructorStayLocalToEachLookup(): void
    {
        $container = new Container();
        $service = new readonly class {
            /**
             * @var array<mixed>
             */
            public array $arguments;

            public function __construct(mixed ...$arguments)
            {
                $this->arguments = $arguments;
            }
        };

        self::assertSame(
            [],
            $container->get($service::class)->arguments,
            'A lookup without arguments must pass zero values.',
        );
        self::assertSame(
            [[], 'orders'],
            $container->get($service::class, [[], 'orders'])->arguments,
            'An explicit empty array must occupy the first position.',
        );
        self::assertSame(
            [],
            $container->get($service::class)->arguments,
            'Cached metadata must not retain the previous values.',
        );
    }

    public function testArrayReferencesAreResolvedOnlyWhenEnabled(): void
    {
        $container = new Container();

        $container->set(
            'engine',
            new Engine(3),
        );
        $container->set(
            'list',
            PlainList::class,
            [[Instance::of('engine')]],
        );
        $container->set(
            'color',
            [
                'class' => Color::class,
                'name' => ['deep' => [Instance::of('engine')]]],
        );

        $list = $container->get('list');
        $color = $container->get('color');

        self::assertInstanceOf(
            PlainList::class,
            $list,
            'Entry must build its class.',
        );
        self::assertInstanceOf(
            Color::class,
            $color,
            'Entry must build its class.',
        );
        self::assertEquals(
            [Instance::of('engine')],
            $list->items,
            'Reference in an argument must stay as it is.',
        );
        self::assertEquals(
            ['deep' => [Instance::of('engine')]],
            $color->name,
            'Reference in a property value must stay as it is.',
        );

        $container->setResolveArrays(true);

        $list = $container->get('list');
        $color = $container->get('color');

        self::assertInstanceOf(
            PlainList::class,
            $list,
            'Entry must build its class.',
        );
        self::assertInstanceOf(
            Color::class,
            $color,
            'Entry must build its class.',
        );
        self::assertSame(
            [$container->get('engine')],
            $list->items,
            'Reference in an argument must be resolved.',
        );
        self::assertSame(
            ['deep' => [$container->get('engine')]],
            $color->name,
            'Reference at any depth of a property value must be resolved.',
        );
    }

    public function testArraySettingAcceptsAnyValue(): void
    {
        $container = new Container(['resolveArrays' => 1]);

        $color = $container->get(
            Color::class,
            [],
            ['name' => [Instance::of(Engine::class)]],
        );

        self::assertEquals(
            [new Engine()],
            $color->name,
            "Value '1' must enable the setting.",
        );
    }

    public function testClearRemovesEntryArgumentsAndInstance(): void
    {
        $container = new Container();

        $container->setSingleton(
            Engine::class,
            ['class' => Engine::class],
            ['power' => 4],
        );

        $engine = $container->get(Engine::class);

        $container->clear(Engine::class);

        self::assertSame(
            [
                false,
                false,
                [],
            ],
            [
                $container->has(Engine::class),
                $container->hasSingleton(Engine::class),
                $container->getDefinitions(),
            ],
            'Entry must be gone.',
        );
        self::assertSame(
            [
                4,
                1,
            ],
            [
                $engine->power,
                $container->get(Engine::class)->power,
            ],
            'Class must be built with its own default again.',
        );
    }

    public function testConfigurableWithoutParametersIsConfiguredAfterItsConstructor(): void
    {
        $part = new Container()->get(
            BareConfigurable::class,
            [],
            ['size' => 3],
        );

        self::assertSame(
            [
                'built',
                3,
            ],
            [
                $part->trace,
                $part->size,
            ],
            'Property must be written to the built object.',
        );
    }

    public function testConfigurationIsAvailableInInit(): void
    {
        $container = new Container();

        $container->set(
            'color',
            [
                'class' => Color::class,
                'name' => 'red',
                'shade' => 1,
            ],
        );

        $color = $container->get(
            'color',
            [],
            ['shade' => 2],
        );

        self::assertInstanceOf(
            Color::class,
            $color,
            'Entry must build its class.',
        );
        self::assertSame(
            [
                'red',
                'red',
                2,
            ],
            [
                $color->name,
                $color->nameSeenByInit,
                $color->shade,
            ],
            'Call must win over the definition, and both must be applied before initialization.',
        );
    }

    public function testConfigurationReplacesLastArgumentOfConfigurable(): void
    {
        $container = new Container();

        $container->set(
            EngineInterface::class,
            Engine::class,
        );

        $car = $container->get(
            Car::class,
            [],
            ['plate' => 'A1'],
        );
        $door = $container->get(
            Door::class,
            [
                'red',
                'front',
            ],
            ['handle' => 'left'],
        );

        self::assertInstanceOf(
            Engine::class,
            $car->engine,
            'Dependency must be injected.',
        );
        self::assertSame(
            'A1',
            $car->plate,
            'Configuration must reach the constructor.',
        );
        self::assertSame(
            [
                'red',
                ['handle' => 'left'],
                null,
            ],
            [
                $door->color,
                $door->name,
                $door->handle,
            ],
            'Last argument must be the configuration, whatever its name.',
        );
    }

    public function testCopyIsIndependentOfTheContainerItComesFrom(): void
    {
        $container = new Container(['resolveArrays' => true]);

        $container->setSingleton(
            'engine',
            Engine::class,
            [2],
        );
        $container->set(
            'list',
            PlainList::class,
            [[Instance::of('engine')]],
        );

        $engine = $container->get('engine');

        $copy = Container::from($container);

        $container->clear('engine');

        self::assertSame(
            $engine,
            $copy->get('engine'),
            'Built singleton must be the same object.',
        );
        self::assertEquals(
            new PlainList([$engine]),
            $copy->get('list'),
            'Arguments and settings must be kept.',
        );
        self::assertFalse(
            $container->has('engine'),
            'Later changes must stay in the container they are made in.',
        );
    }

    public function testDefinitionsAcceptEveryArrayFormat(): void
    {
        $container = new Container();

        $container->setDefinitions(
            [
                'with arguments' => [
                    ['class' => Engine::class],
                    [6],
                ],
                Wheel::class => ['size' => 7],
                'definition of the other family' => [
                    '__class' => Color::class,
                    'name' => 'green',
                ],
            ],
        );

        $engine = $container->get('with arguments');
        $color = $container->get('definition of the other family');

        self::assertInstanceOf(
            Engine::class,
            $engine,
            "Element 'class' must be read.",
        );
        self::assertSame(
            6,
            $engine->power,
            'Second element must hold the arguments.',
        );
        self::assertSame(
            7,
            $container->get(Wheel::class)->size,
            'Class name used as the ID must be the class built.',
        );
        self::assertInstanceOf(
            Color::class,
            $color,
            "Element '__class' must be read.",
        );
        self::assertSame(
            'green',
            $color->name,
            'Remaining elements must be property values.',
        );
        self::assertEquals(
            [
                'class' => Color::class,
                'name' => 'green',
            ],
            $container->getDefinitions()['definition of the other family'] ?? null,
            'Definition must be reported in its normalized form.',
        );
    }

    public function testDependenciesAreInjectedThroughEveryLevel(): void
    {
        $container = new Container();

        $container->set(EngineInterface::class, Engine::class);

        $garage = $container->get(Garage::class);

        self::assertInstanceOf(
            Engine::class,
            $garage->car->engine,
            'Interface must lead to its class.',
        );
        self::assertInstanceOf(
            Wheel::class,
            $garage->wheel,
            'Optional class must be built when it can be.',
        );
        self::assertSame(
            [
                'main',
                [],
            ],
            [
                $garage->label,
                $garage->slots,
            ],
            'Default values must be kept.',
        );
    }

    /**
     * @phpstan-param callable(\yii\di\Container, array<mixed>, array<mixed>): mixed $factory
     */
    #[DataProviderExternal(ContainerProvider::class, 'factories')]
    public function testFactoryReceivesResolvedArgumentsAndConfiguration(callable $factory): void
    {
        $container = new Container();

        $container->set(
            'engine',
            new Engine(8),
        );
        $container->set(
            'entry',
            $factory,
            [
                'first' => Instance::of('engine'),
                'second' => 2,
            ],
        );

        $color = $container->get(
            'entry',
            ['second' => 3],
            ['shade' => 1],
        );

        self::assertInstanceOf(
            Color::class,
            $color,
            'Factory must build the object.',
        );
        self::assertSame(
            [
                'first' => $container->get('engine'),
                'second' => 3,
            ],
            $color->name,
            'References must be resolved, and the call must win over the definition.',
        );
        self::assertSame(
            ['shade' => 1],
            $color->shade,
            'Configuration of the call must be passed as it is.',
        );
    }

    public function testFactoryReceivesTheContainer(): void
    {
        $container = new Container();

        $container->set(
            'entry',
            static fn(\yii\di\Container $given): \yii\di\Container => $given,
        );

        self::assertSame(
            $container,
            $container->get('entry'),
            "Factory typed with Yii's class must receive this container.",
        );
    }

    public function testFactoryRunsAgainWhenSingletonIsNull(): void
    {
        $container = new Container();

        $calls = 0;

        $container->setSingleton(
            'entry',
            static function () use (&$calls): int|null {
                $calls++;

                return $calls === 1 ? null : 5;
            },
        );

        self::assertSame(
            [
                null,
                5,
                5,
            ],
            [
                $container->get('entry'),
                $container->get('entry'),
                $container->get('entry'),
            ],
            "Value 'null' must not be kept, and any other must.",
        );
    }

    public function testInstanceEnsureUsesTheContainer(): void
    {
        $container = new Container();

        $container->set(
            'db',
            [
                'class' => Connection::class,
                'dsn' => 'test',
            ],
        );

        self::assertSame(
            'test',
            Instance::ensure('db', Connection::class, $container)->dsn,
            'Reference must be read from the container.',
        );
        self::assertSame(
            'other',
            Instance::ensure(['dsn' => 'other'], Connection::class, $container)->dsn,
            'Configuration without a class must build the expected type.',
        );
    }

    public function testInvokeInjectsComponentsAndContainerEntries(): void
    {
        ApplicationFactory::web(['components' => ['engine' => new Engine(2)]]);

        $container = new Container();

        $container->set(
            EngineInterface::class,
            Engine::class,
            [9],
        );

        $callback = static fn(
            string $name,
            EngineInterface $engine,
            EngineInterface $spare,
            HitchInterface|null $hitch = null,
        ): array => [$name, $engine, $spare, $hitch];

        self::assertEquals(
            [
                'text',
                new Engine(2),
                new Engine(9),
                null,
            ],
            $container->invoke($callback, ['name' => 'text']),
            'Component with the name of a parameter must come before the entry of its type.',
        );
        self::assertSame(
            [
                1,
                5,
            ],
            $container->resolveCallableDependencies(static fn(int $a, int $b): int => $a + $b, ['b' => 5, 'a' => 1]),
            'Arguments must follow the order of the parameters.',
        );
    }

    public function testNullDefaultOfConfigurableIsKept(): void
    {
        $container = new Container();

        self::assertSame(
            [
                null,
                ['a' => 1],
            ],
            [
                $container->get(NullConfig::class)->received,
                $container->get(NullConfig::class, [], ['a' => 1])->received,
            ],
            'Constructor must receive its own default when there is no configuration.',
        );
    }

    public function testObjectDefaultAppliesWhenInterfaceIsNotRegistered(): void
    {
        $container = new Container();

        $toolbox = $container->get(Toolbox::class);

        self::assertInstanceOf(
            Hitch::class,
            $toolbox->hitch,
            'Declared object must be used.',
        );
        self::assertEquals(
            [
                new Engine(5),
                Level::Low,
                [new Wheel()],
            ],
            [
                $toolbox->engine,
                $toolbox->level,
                $toolbox->spares,
            ],
            'Declared object, enum case and array must be used.',
        );

        $container->set(EngineInterface::class, Engine::class, [6]);

        self::assertEquals(
            new Engine(6),
            $container->get(Toolbox::class)->engine,
            'Registered entry must come before the declared object.',
        );
    }

    public function testOptionalDependencyIsNullWhenItCannotBeBuilt(): void
    {
        $container = new Container();

        $container->set(
            'color',
            [
                'class' => Color::class,
                'name' => Instance::of('missing', true),
            ],
        );

        $tow = $container->get(Tow::class);
        $color = $container->get('color');

        self::assertNull(
            $tow->hitch,
            "Nullable parameter must be 'null' without an entry.",
        );
        self::assertInstanceOf(
            Engine::class,
            $tow->engine,
            'Nullable class must be built when it can be.',
        );
        self::assertInstanceOf(
            Color::class,
            $color,
            'Entry must build its class.',
        );
        self::assertNull(
            $color->name,
            "Optional reference must be 'null' without an entry.",
        );
    }

    public function testPlainClassReceivesConfigurationAsProperties(): void
    {
        $container = new Container();

        $list = $container->get(
            PlainList::class,
            [],
            ['title' => 'parts'],
        );

        self::assertSame(
            [
                [],
                'parts',
            ],
            [
                $list->items,
                $list->title,
            ],
            'Array parameter of a class that is not configurable must keep its default.',
        );
    }

    public function testPrebuiltObjectBecomesSingletonOnFirstUse(): void
    {
        $container = new Container();
        $engine = new Engine();

        $container->set(
            'engine',
            $engine,
        );

        self::assertFalse(
            $container->hasSingleton('engine'),
            'Object must not count as a singleton before its first use.',
        );
        self::assertSame(
            $engine,
            $container->get('engine'),
            'Object must be returned as it is.',
        );
        self::assertTrue(
            $container->hasSingleton('engine', true),
            'Object must be kept as an instance.',
        );
    }

    public function testReferenceReturnedByAFactoryIsNotFollowed(): void
    {
        $container = new Container();

        $reference = Instance::of('missing');

        $container->set(
            'reference',
            static fn(): Instance => $reference,
        );

        $color = $container->get(
            Color::class,
            [],
            ['name' => Instance::of('reference')],
        );
        $door = $container->get(
            Door::class,
            [Instance::of('reference')],
        );

        self::assertSame(
            [$reference, $reference],
            [$color->name, $door->color],
            'Each reference must be resolved once.',
        );
    }

    public function testRegisteringAgainReplacesEverythingButThePosition(): void
    {
        $container = new Container();

        $container->setSingleton(
            'first',
            Engine::class,
            [2],
        );
        $container->set(
            'second',
            Wheel::class,
        );

        $engine = $container->get('first');

        $container->set(
            'first',
            Engine::class,
        );

        $again = $container->get('first');

        self::assertInstanceOf(
            Engine::class,
            $engine,
            'Entry must build its class.',
        );
        self::assertInstanceOf(
            Engine::class,
            $again,
            'Entry must build its class.',
        );
        self::assertSame(
            [
                2,
                1,
                false,
            ],
            [
                $engine->power,
                $again->power,
                $container->hasSingleton('first'),
            ],
            'Earlier arguments and instance must be dropped.',
        );

        $container->set(
            'first',
            static fn(): Wheel => new Wheel(),
        );

        self::assertInstanceOf(
            Wheel::class,
            $container->get('first'),
            'Earlier class must be dropped.',
        );
        self::assertSame(
            [
                'first',
                'second',
            ],
            array_keys($container->getDefinitions()),
            'Order of registration must be kept.',
        );
    }

    public function testScalarValuesAreConverted(): void
    {
        $container = new Container();

        self::assertSame(
            [
                8,
                9,
            ],
            [
                $container->get(Engine::class, ['8'])->power,
                $container->get(Wheel::class, [], ['size' => '9'])->size,
            ],
            'Numeric string must suit a typed argument and a typed property.',
        );
    }

    public function testSingletonIsBuiltOnceWithTheArgumentsOfTheFirstCall(): void
    {
        $container = new Container();

        $container->setSingletons(
            ['engine' => [['class' => Engine::class], [2]]],
        );

        self::assertSame(
            [
                true,
                false,
            ],
            [
                $container->hasSingleton('engine'),
                $container->hasSingleton('engine', true),
            ],
            'Singleton must not be built when it is registered.',
        );

        $engine = $container->get(
            'engine',
            [3],
        );

        self::assertInstanceOf(
            Engine::class,
            $engine,
            'Entry must build its class.',
        );
        self::assertSame(
            3,
            $engine->power,
            'First call must build the object.',
        );
        self::assertSame(
            $engine,
            $container->get('engine', [4]),
            'Later calls must return the same object.',
        );
        self::assertTrue(
            $container->hasSingleton('engine', true),
            'Built singleton must be reported.',
        );
    }

    public function testThrowEntryNotInstantiableExceptionWhenRegisteredEntryOfDefaultIsMissing(): void
    {
        $container = new Container();

        $container->set(
            EngineInterface::class,
            'missing',
        );

        $this->expectException(EntryNotInstantiableException::class);
        $this->expectExceptionMessage(
            'Failed to instantiate component or class "missing".',
        );

        $container->get(Toolbox::class);
    }

    public function testThrowErrorForFactoryThatDoesNotExist(): void
    {
        $container = new Container();

        $container->set(
            'entry',
            [Engine::class, 'missing'],
        );

        $this->expectException(Error::class);
        $this->expectExceptionMessage(
            'Call to undefined method',
        );

        $container->get('entry');
    }

    public function testThrowInvalidConfigExceptionForDefinitionWithoutClass(): void
    {
        $container = new Container();

        $container->set(
            'engine',
            new Engine(),
        );

        try {
            $container->set(
                'engine',
                ['power' => 1],
            );

            self::fail(
                'Definition without a class must be rejected.',
            );
        } catch (InvalidConfigException $e) {
            self::assertSame(
                'A class definition requires a "class" member.',
                $e->getMessage(),
                "Error must be Yii's.",
            );
        }

        self::assertInstanceOf(
            Engine::class,
            $container->get('engine'),
            'Earlier definition must be kept.',
        );
    }

    public function testThrowInvalidConfigExceptionWhenArgumentOfInvalidFactoryIsMissing(): void
    {
        $container = new Container();

        $container->set(
            'entry',
            [
                Engine::class,
                'missing',
            ],
            [Instance::of('unknown')],
        );

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Failed to instantiate component or class "unknown".',
        );

        $container->get('entry');
    }

    public function testThrowReflectionExceptionForArgumentsOfClassWithoutConstructor(): void
    {
        $this->expectException(ReflectionException::class);
        $this->expectExceptionMessage(
            'does not have a constructor',
        );

        new Container()->get(
            stdClass::class,
            [1],
        );
    }

    public function testThrowRuntimeExceptionWhenRegisteredEntryOfDefaultFails(): void
    {
        $container = new Container();

        $container->set(
            EngineInterface::class,
            BrokenPart::class,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Broken part.',
        );

        $container->get(Toolbox::class);
    }
}
