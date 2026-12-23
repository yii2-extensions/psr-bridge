<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\di;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use PHPUnit\Framework\TestCase;
use Psr\Container\{ContainerExceptionInterface, ContainerInterface, NotFoundExceptionInterface};
use ReflectionException;
use yii\base\InvalidConfigException;
use yii\di\NotInstantiableException;
use yii2\extensions\psrbridge\di\Container;
use yii2\extensions\psrbridge\exception\{EntryNotFoundException, EntryNotInstantiableException, InvalidEntryException};
use yii2\extensions\psrbridge\tests\provider\ContainerProvider;
use yii2\extensions\psrbridge\tests\support\stub\di\{Color, Door};

/**
 * Unit tests for the PSR-11 contract of {@see Container} and the exceptions it shares with Yii's container.
 *
 * {@see ContainerProvider} for test case data providers.
 */
#[Group('di')]
final class ContainerPsrTest extends TestCase
{
    public function testClassIsNotReportedAsAnEntryUntilItIsRegistered(): void
    {
        $container = new Container();

        self::assertInstanceOf(
            ContainerInterface::class,
            $container,
            'Container must be usable as PSR-11.',
        );
        self::assertInstanceOf(
            Color::class,
            $container->get(Color::class),
            'Class must be created without an entry.',
        );
        self::assertFalse(
            $container->has(Color::class),
            'Creating a class must not register it.',
        );

        $container->set(Color::class);

        self::assertTrue(
            $container->has(Color::class),
            'Registered class must be reported.',
        );
    }

    #[DataProviderExternal(ContainerProvider::class, 'unknownIds')]
    public function testThrowEntryNotFoundExceptionForUnknownId(string $id, string $message): void
    {
        try {
            (new Container())->get($id);

            self::fail(
                'Unknown ID must be rejected.',
            );
        } catch (EntryNotFoundException $e) {
            self::assertInstanceOf(
                NotFoundExceptionInterface::class,
                $e,
                'Error must follow PSR-11.',
            );
            self::assertInstanceOf(
                NotInstantiableException::class,
                $e,
                "Error must be caught as Yii's.",
            );
            self::assertSame(
                [$id, $message, 0],
                [$e->id, $e->getMessage(), $e->getCode()],
                "Error must name the requested ID and keep Yii's text.",
            );
        }
    }

    public function testThrowEntryNotFoundExceptionWithReflectionErrorForMissingClass(): void
    {
        try {
            (new Container())->get('missing');

            self::fail(
                'Missing class must be rejected.',
            );
        } catch (EntryNotFoundException $e) {
            self::assertInstanceOf(
                ReflectionException::class,
                $e->getPrevious(),
                'Cause must be kept.',
            );
        }
    }

    #[DataProviderExternal(ContainerProvider::class, 'entriesThatNeedSomethingMissing')]
    public function testThrowEntryNotInstantiableExceptionWhenEntryNeedsSomethingMissing(
        string $id,
        mixed $definition,
        string $message,
    ): void {
        $container = new Container();

        if ($definition !== null) {
            $container->set($id, $definition);
        }

        try {
            $container->get($id);

            self::fail(
                'Entry that cannot be built must be rejected.',
            );
        } catch (ContainerExceptionInterface $e) {
            self::assertNotInstanceOf(
                NotFoundExceptionInterface::class,
                $e,
                'Requested ID exists, so it must not be reported as not found.',
            );
            self::assertInstanceOf(
                EntryNotInstantiableException::class,
                $e,
                'Error must have one type at every level.',
            );
            self::assertInstanceOf(
                NotInstantiableException::class,
                $e,
                "Error must be caught as Yii's.",
            );
            self::assertSame(
                [$message, 0],
                [$e->getMessage(), $e->getCode()],
                "Error must keep Yii's text.",
            );
            self::assertInstanceOf(
                EntryNotFoundException::class,
                $e->getPrevious(),
                'Cause must be kept.',
            );
        }
    }

    public function testThrowInvalidEntryExceptionForArgumentsByNameAndByPosition(): void
    {
        try {
            (new Container())->get(
                Door::class,
                [
                    'color' => 'red',
                    'front',
                ],
            );

            self::fail(
                'Arguments with both kinds of index must be rejected.',
            );
        } catch (InvalidEntryException $e) {
            self::assertInstanceOf(
                ContainerExceptionInterface::class,
                $e,
                'Error must follow PSR-11.',
            );
            self::assertInstanceOf(
                InvalidConfigException::class,
                $e,
                "Error must be caught as Yii's.",
            );
            self::assertSame(
                'Dependencies indexed by name and by position in the same array are not allowed.',
                $e->getMessage(),
                "Error must keep Yii's text.",
            );
        }
    }
}
