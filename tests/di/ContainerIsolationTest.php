<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\di;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use PHPUnit\Framework\TestCase;
use WeakReference;
use yii2\extensions\psrbridge\di\Container;
use yii2\extensions\psrbridge\tests\provider\ContainerProvider;
use yii2\extensions\psrbridge\tests\support\stub\di\{
    Car,
    Color,
    CountedPart,
    Crate,
    Door,
    Engine,
    EngineInterface,
    Garage,
    Toolbox,
};

use function get_object_vars;
use function is_array;
use function is_object;
use function spl_object_id;

/**
 * Unit tests for the state {@see Container} must not carry from one call, and so from one request, to the next.
 *
 * {@see ContainerProvider} for test case data providers.
 */
#[Group('di')]
final class ContainerIsolationTest extends TestCase
{
    public function testArgumentsAndConfigurationOfACallDoNotReachTheNextOne(): void
    {
        $container = new Container();

        $container->set(
            'door',
            [
                'class' => Door::class,
                '__construct()' => [
                    'color' => 'red',
                    'name' => 'front',
                ],
            ],
        );
        $container->set(
            'color',
            Color::class,
            [],
        );

        $container->get(
            'door',
            ['name' => 'secret'],
        );
        $container->get(
            Door::class,
            ['secret', 'secret'],
        );
        $container->get(
            'color',
            [],
            ['name' => 'secret'],
        );
        $container->get(
            Color::class,
            [],
            ['name' => 'secret'],
        );
        $container->get(
            Engine::class,
            ['power' => 99],
        );

        self::assertEquals(
            [
                new Door('red', 'front'),
                new Door(null, null),
                new Color(),
                new Color(),
                new Engine(),
            ],
            [
                $container->get('door'),
                $container->get(Door::class),
                $container->get('color'),
                $container->get(Color::class),
                $container->get(Engine::class),
            ],
            'Later calls must see only what is registered and declared.',
        );
    }

    #[DataProviderExternal(ContainerProvider::class, 'transientEntries')]
    public function testBuiltObjectsAreReleased(string $id, mixed $definition): void
    {
        $container = $this->container(
            $id,
            $definition,
        );

        $object = $container->get($id);

        $references = array_map(WeakReference::create(...), $this->objectsIn($object));

        unset($object);

        self::assertNotSame(
            [],
            $references,
            'Entry must build at least one object.',
        );

        foreach ($references as $reference) {
            self::assertNull(
                $reference->get(),
                'Container must keep neither the object nor its dependencies.',
            );
        }
    }

    public function testClassIsReadOnce(): void
    {
        $container = new Container();

        $container->get(Crate::class);

        CountedPart::$created = 0;

        $container->get(Crate::class);
        $container->get(Crate::class);

        self::assertSame(
            2,
            CountedPart::$created,
            'Default object must be created for each object and for nothing else.',
        );
    }

    public function testClearedEntryReleasesWhatWasRegistered(): void
    {
        $container = new Container();
        $argument = new Engine();
        $property = new Engine();

        $container->set(
            'door',
            [
                'class' => Door::class,
                'handle' => $property,
            ],
            [$argument],
        );

        $references = [
            WeakReference::create($argument),
            WeakReference::create($property),
        ];

        $container->clear('door');

        unset($argument, $property);

        self::assertSame(
            [null, null],
            [
                $references[0]->get(),
                $references[1]->get(),
            ],
            'Arguments and property values must be released.',
        );
    }

    public function testDefinitionsAreNotChangedByACall(): void
    {
        $container = $this->container(
            'car',
            [
                'class' => Car::class,
                'plate' => 'A1',
            ],
        );

        $definitions = $container->getDefinitions();

        $container->get(
            'car',
            [new Engine(4)],
            ['plate' => 'B2'],
        );
        $container->get(Garage::class);

        self::assertSame(
            $definitions,
            $container->getDefinitions(),
            'Definitions must be the registered ones.',
        );
    }

    public function testObjectDefaultsAreCreatedForEachObject(): void
    {
        $container = new Container();

        $first = $container->get(Toolbox::class);
        $second = $container->get(Toolbox::class);

        self::assertEquals(
            $first,
            $second,
            'Both objects must receive equal defaults.',
        );
        self::assertNotSame(
            $first->bag,
            $second->bag,
            'Default object must not be shared.',
        );
        self::assertNotSame(
            $first->spares[0] ?? null,
            $second->spares[0] ?? null,
            'Object inside a default array must not be shared.',
        );
        self::assertNotSame(
            $first->hitch,
            $second->hitch,
            'Default object of a class-typed parameter must not be shared.',
        );
    }

    #[DataProviderExternal(ContainerProvider::class, 'transientEntries')]
    public function testTwoObjectsShareNoDependency(string $id, mixed $definition): void
    {
        $container = $this->container(
            $id,
            $definition,
        );

        $first = $container->get($id);
        $second = $container->get($id);

        self::assertEquals(
            $first,
            $second,
            'Both objects must be equal.',
        );
        self::assertSame(
            [],
            array_intersect_key($this->objectsIn($first), $this->objectsIn($second)),
            'Dependencies must be created for each object.',
        );
    }

    private function container(string $id, mixed $definition): Container
    {
        $container = new Container();

        $container->setResolveArrays(true);
        $container->set(
            EngineInterface::class,
            Engine::class,
        );

        if ($definition !== null) {
            $container->set($id, $definition);
        }

        return $container;
    }

    /**
     * Returns the objects reachable from a value, indexed by object ID.
     *
     * @return array<int, object>
     */
    private function objectsIn(mixed $value): array
    {
        $objects = is_object($value) ? [spl_object_id($value) => $value] : [];

        foreach (is_object($value) ? get_object_vars($value) : (is_array($value) ? $value : []) as $item) {
            $objects += $this->objectsIn($item);
        }

        return $objects;
    }
}
