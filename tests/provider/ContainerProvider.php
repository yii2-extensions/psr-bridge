<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use ArrayObject;
use HttpSoft\Message\StreamTrait;
use yii\base\InvalidConfigException;
use yii\di\{Container, Instance};
use yii2\extensions\psrbridge\tests\support\stub\di\{
    AbstractColor,
    AbstractPart,
    Car,
    Color,
    CountedPart,
    Door,
    Engine,
    EngineInterface,
    Garage,
    HiddenPart,
    Hitch,
    HitchInterface,
    Level,
    PartFactory,
    Trailer,
    Wheel,
};

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\di\ContainerTest},
 * {@see \yii2\extensions\psrbridge\tests\di\ContainerIsolationTest},
 * {@see \yii2\extensions\psrbridge\tests\di\ContainerPsrTest},
 * {@see \yii2\extensions\psrbridge\tests\di\LazyServiceTest} and
 * {@see \yii2\extensions\psrbridge\tests\http\stateless\ApplicationContainerReplacementTest} test cases.
 */
final class ContainerProvider
{
    /**
     * @return array<string, array{array<mixed>, array<mixed>, array<mixed>}>
     */
    public static function constructorArguments(): array
    {
        return [
            'call replaces a registered name' => [
                [
                    'color' => 'red',
                    'name' => 'front',
                ],
                ['name' => 'back'],
                [
                    'red',
                    'back',
                ],
            ],
            'call replaces a registered position' => [
                [
                    'red',
                    'front',
                ],
                [1 => 'back'],
                [
                    'red',
                    'back',
                ],
            ],
            'missing arguments are null' => [
                [],
                [],
                [
                    null,
                    null,
                ],
            ],
            'names in another order' => [
                [],
                [
                    'name' => 'front',
                    'color' => 'red',
                ],
                [
                    'red',
                    'front',
                ],
            ],
            'only the last position' => [
                [],
                [1 => 'front'],
                [
                    null,
                    'front',
                ],
            ],
            'registered arguments' => [
                [
                    'red',
                    'front',
                ],
                [],
                [
                    'red',
                    'front',
                ],
            ],
            'unknown name is ignored' => [
                [],
                [
                    'color' => 'red',
                    'unknown' => 1,
                    'name' => 'front',
                ],
                [
                    'red',
                    'front',
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function entriesThatNeedSomethingMissing(): array
    {
        return [
            'abstract class whose dependency is missing' => [
                AbstractPart::class,
                null,
                'Can not instantiate '.EngineInterface::class.'.',
            ],
            'alias of a missing class' => [
                'alias',
                'missing\Part',
                'Failed to instantiate component or class "missing\Part".',
            ],
            'alias of an interface' => [
                'alias',
                EngineInterface::class,
                'Can not instantiate '.EngineInterface::class.'.',
            ],
            'class whose dependency is missing' => [
                Trailer::class,
                null,
                'Can not instantiate '.HitchInterface::class.'.',
            ],
            'factory that asks for a missing class' => [
                'factory',
                static fn(Container $container): object => $container->get('missing\Part'),
                'Failed to instantiate component or class "missing\Part".',
            ],
            'missing class registered under its name' => [
                'missing\Part',
                ['class' => 'missing\Part'],
                'Failed to instantiate component or class "missing\Part".',
            ],
        ];
    }

    /**
     * @return array<string, array{callable(object, array<mixed>, array<mixed>): Color}>
     */
    public static function factories(): array
    {
        return [
            'closure' => [
                static fn(object $container, array $params, array $config): Color => PartFactory::create(
                    $container,
                    $params,
                    $config,
                ),
            ],
            'invokable object' => [new PartFactory()],
            'static method' => [
                [
                    PartFactory::class,
                    'create',
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function lazyServiceContainers(): array
    {
        return [
            'bridge ghost' => [
                true,
                false,
            ],
            'bridge proxy' => [
                true,
                true,
            ],
            'Yii ghost' => [
                false,
                false,
            ],
            'Yii proxy' => [
                false,
                true,
            ],
        ];
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function transientEntries(): array
    {
        return [
            'class built without a definition' => [Garage::class, null],
            'configuration with a reference' => [
                'entry',
                [
                    'class' => Color::class,
                    'name' => Instance::of(Engine::class),
                ],
            ],
            'constructor arguments' => [
                'entry',
                [
                    'class' => Door::class,
                    '__construct()' => [
                        Instance::of(Engine::class),
                        'front',
                    ],
                ],
            ],
            'factory' => [
                'entry',
                static fn(): Car => new Car(new Engine()),
            ],
            'reference inside an array' => [
                'entry',
                [
                    'class' => Color::class,
                    'name' => ['part' => [Instance::of(Engine::class)]],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unknownIds(): array
    {
        return [
            'abstract class' => [
                AbstractColor::class,
                'Can not instantiate '.AbstractColor::class.'.',
            ],
            'class with a private constructor' => [
                HiddenPart::class,
                'Can not instantiate '.HiddenPart::class.'.',
            ],
            'enum' => [
                Level::class,
                'Can not instantiate '.Level::class.'.',
            ],
            'interface' => [
                HitchInterface::class,
                'Can not instantiate '.HitchInterface::class.'.',
            ],
            'interface with a leading backslash' => [
                '\\'.HitchInterface::class,
                'Can not instantiate '.HitchInterface::class.'.',
            ],
            'name of nothing' => [
                'missing',
                'Failed to instantiate component or class "missing".',
            ],
        ];
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function unsupportedLazyProxies(): array
    {
        return [
            'abstract class with state' => [AbstractPart::class],
            'enum' => [Level::class],
            'interface' => [EngineInterface::class],
            'internal class' => [ArrayObject::class],
            'internal ancestor' => [InvalidConfigException::class],
            'no properties' => [Hitch::class],
            'static state only' => [CountedPart::class],
            'trait with state' => [StreamTrait::class],
            'virtual state only' => [
                new class {
                    public int $value {
                        get => 1;
                    }

                    public function __construct()
                    {
                    }
                }::class,
            ],
        ];
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function unsupportedLazyServices(): array
    {
        return [
            ...self::unsupportedLazyProxies(),
            'no constructor' => [Wheel::class],
            'non-public constructor' => [Instance::class],
        ];
    }
}
