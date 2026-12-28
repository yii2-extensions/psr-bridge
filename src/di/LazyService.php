<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\di;

use Closure;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionProperty;
use yii\di\Container as YiiContainer;
use yii2\extensions\psrbridge\exception\{InvalidEntryException, Message};

use function array_any;

/**
 * Defines a native lazy ghost or proxy for a Yii container.
 *
 * Use {@see ghost()} to initialize a ghost in place from constructor arguments. Use {@see proxy()} when a factory
 * creates the real instance. The proxy and the factory result have different identities.
 *
 * The container determines whether to share the instance. List a singleton that uses request data in
 * `requestScopedSingletons` so the worker discards it before the next request, even if it was never initialized.
 *
 * @template T of object
 */
final readonly class LazyService
{
    /**
     * Constructor invoked on the ghost when its state is first accessed.
     */
    private ReflectionMethod $constructor;
    /**
     * @var ReflectionClass<T> Service class shared by all resolutions of this definition.
     */
    private ReflectionClass $reflection;

    /**
     * Defines a ghost and checks that its constructor can run on the ghost itself.
     *
     * @param class-string<T>                                                 $class     Concrete user-defined class with at least one backed instance property.
     * @param Closure(YiiContainer, array<mixed>, array<mixed>): array<mixed> $arguments Returns the constructor
     *                                                                                   arguments on first state access. Receives the container, resolved factory parameters and configuration.
     *
     * @throws InvalidEntryException when the class cannot be used as a lazy service.
     * @throws ReflectionException   when the class does not exist.
     */
    public function __construct(string $class, private Closure $arguments)
    {
        $this->reflection = new ReflectionClass($class);

        $constructor = $this->reflection->getConstructor();

        if (
            $constructor === null
            || !$this->reflection->isInstantiable()
            || !self::supportsLazyInitialization($this->reflection)
        ) {
            throw new InvalidEntryException(
                Message::CONTAINER_INVALID_LAZY_SERVICE->getMessage($class),
            );
        }

        $this->constructor = $constructor;
    }

    /**
     * Returns a fresh ghost without calling the service constructor.
     *
     * @param YiiContainer $container Container resolving the definition.
     * @param array<mixed> $params    Resolved factory arguments.
     * @param array<mixed> $config    Configuration passed to the factory.
     *
     * @return T Service instance.
     */
    public function __invoke(YiiContainer $container, array $params, array $config): object
    {
        return $this->reflection->newLazyGhost(
            function (object $service) use ($container, $params, $config): void {
                $this->constructor->invokeArgs($service, ($this->arguments)($container, $params, $config));
            },
        );
    }

    /**
     * Returns a Yii definition that creates a fresh ghost on each resolution.
     *
     * The callback supplies constructor arguments on first state access. The constructor runs on the injected object.
     *
     * @template TGhost of object
     *
     * @param class-string<TGhost>                                             $class     Concrete user-defined class with a public constructor and stored state.
     * @param callable(YiiContainer, array<mixed>, array<mixed>): array<mixed> $arguments Receives the container,
     *                                                                                    resolved parameters and configuration.
     *
     * @throws InvalidEntryException when the class cannot be used as a lazy service.
     * @throws ReflectionException   when the class does not exist.
     *
     * @return self<TGhost> Container definition.
     */
    public static function ghost(string $class, callable $arguments): self
    {
        return new self($class, $arguments(...));
    }

    /**
     * Returns a Yii definition that creates a fresh proxy on each resolution.
     *
     * PHP calls the factory on first state access and forwards subsequent property access to its result. The factory
     * can use a named constructor or another service to create the real instance.
     *
     * @template TProxy of object
     *
     * @param class-string<TProxy>                                       $class   Concrete user-defined class with at least one backed instance property.
     * @param callable(YiiContainer, array<mixed>, array<mixed>): TProxy $factory Receives the container, resolved
     *                                                                            parameters and configuration. Must return a compatible non-lazy instance.
     *
     * @throws InvalidEntryException when the class cannot be used as a lazy proxy.
     * @throws ReflectionException   when the class does not exist.
     *
     * @return Closure(YiiContainer, array<mixed>, array<mixed>): TProxy Container definition.
     */
    public static function proxy(string $class, callable $factory): Closure
    {
        $reflection = new ReflectionClass($class);

        if (
            $reflection->isAbstract()
            || $reflection->isEnum()
            || $reflection->isTrait()
            || !self::supportsLazyInitialization($reflection)
        ) {
            throw new InvalidEntryException(
                Message::CONTAINER_INVALID_LAZY_PROXY->getMessage($class),
            );
        }

        return static fn(YiiContainer $container, array $params, array $config): object => $reflection->newLazyProxy(
            static fn(): object => $factory($container, $params, $config),
        );
    }

    /**
     * Checks the hierarchy for internal ancestors and storage, including private properties of parent classes.
     *
     * With only static or virtual properties PHP would silently return an object without running the initializer.
     *
     * @param ReflectionClass<*> $reflection Class of the lazy object.
     */
    private static function supportsLazyInitialization(ReflectionClass $reflection): bool
    {
        $hasState = false;

        for ($type = $reflection; $type !== false; $type = $type->getParentClass()) {
            if ($type->isInternal()) {
                return false;
            }

            $hasState = $hasState || array_any(
                $type->getProperties(),
                static fn(ReflectionProperty $property): bool => !$property->isStatic() && !$property->isVirtual(),
            );
        }

        return $hasState;
    }
}
