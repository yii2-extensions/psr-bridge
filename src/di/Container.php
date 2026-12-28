<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\di;

use Psr\Container\ContainerInterface;
use Yii;
use yii\base\InvalidConfigException;
use yii\di\Instance;
use yii2\extensions\psrbridge\exception\{
    EntryNotFoundException,
    EntryNotInstantiableException,
    InvalidEntryException,
    Message,
};
use yii2\extensions\psrbridge\worker\YiiInternals;

use function array_key_exists;
use function array_replace;
use function count;
use function is_array;
use function is_callable;
use function is_object;

/**
 * Builds services from Yii definitions and implements {@see ContainerInterface}.
 *
 * Accepts the definitions `yii\di\Container` accepts, so it can replace it in `Yii::$container`. Between calls it keeps
 * the registered definitions, what each class declares and the singletons; never another object it built or the
 * arguments of a call.
 *
 * {@see has()} reports registered entries only, as in Yii, although {@see get()} also creates a class that is not
 * registered. A PSR-11 consumer that asks {@see has()} first needs the class registered.
 */
final class Container extends \yii\di\Container implements ContainerInterface
{
    /**
     * Constructor arguments registered next to a definition, indexed by entry ID.
     *
     * @var array<string, array<mixed>>
     */
    private array $arguments = [];
    /**
     * Definitions in the form Yii normalizes them to, indexed by entry ID.
     *
     * @var array<string, array<mixed>|(callable(self, array<mixed>, array<mixed>): mixed)|object>
     */
    private array $definitions = [];
    /**
     * What each class built so far declares, indexed by class name.
     *
     * @var array<string, ClassMetadata>
     */
    private array $metadata = [];
    /**
     * Indicates that references inside array values are resolved too.
     */
    private bool $resolvesArrays = false;
    /**
     * Singletons indexed by entry ID; `null` until the instance is built.
     *
     * @var array<string, object|null>
     */
    private array $shared = [];
    /**
     * ID and configuration that each definition naming a class or another entry builds, indexed by entry ID.
     *
     * @var array<string, array{string, array<mixed>}>
     */
    private array $targets = [];

    /**
     * Removes an entry and its singleton instance.
     *
     * @param string $class Entry ID.
     */
    public function clear($class): void
    {
        unset($this->arguments[$class], $this->definitions[$class], $this->shared[$class], $this->targets[$class]);
    }

    /**
     * Creates a container that holds the definitions, singletons and settings of another one.
     *
     * Later changes to either container do not reach the other; the singletons already built are the same objects.
     *
     * @param \yii\di\Container $container Container to copy.
     */
    public static function from(\yii\di\Container $container): self
    {
        if ($container instanceof self) {
            return clone $container;
        }

        [$definitions, $arguments, $shared, $resolvesArrays] = YiiInternals::containerState($container);

        $copy = new self();

        foreach ($definitions as $id => $definition) {
            $copy->set(
                $id,
                $definition,
                $arguments[$id] ?? [],
            );
        }

        $copy->shared = $shared;
        $copy->resolvesArrays = $resolvesArrays;

        return $copy;
    }

    /**
     * Returns the singleton or a new object for an entry ID, or for a class that is not registered.
     *
     * @template T of object
     *
     * @param class-string<T>|Instance|string $class  Entry ID, class name or reference to one.
     * @param array<mixed>                    $params Constructor arguments, indexed either by name or by position; they replace the
     *                                                registered ones with the same index.
     * @param array<mixed>                    $config Property values, passed as the last constructor argument of a
     *                                                `yii\base\Configurable` and written to the object otherwise.
     *
     * @throws EntryNotFoundException        when `$class` is not registered and is not a class that can be created.
     * @throws EntryNotInstantiableException when something the entry needs is not found.
     * @throws InvalidEntryException         when constructor arguments are indexed by name and by position.
     *
     * @return ($class is class-string<T> ? T : object) Object, or whatever value a registered factory returned.
     */
    public function get($class, $params = [], $config = []): mixed
    {
        if ($class instanceof Instance) {
            $class = $class->id;
        }

        if (isset($this->shared[$class])) {
            return $this->shared[$class];
        }

        try {
            return isset($this->definitions[$class])
                ? $this->createEntry($class, $this->definitions[$class], $params, $config)
                : $this->createObject($class, $params, $config);
        } catch (EntryNotFoundException $e) {
            // PSR-11 reserves "not found" for the requested ID: an entry that exists but needs a missing one failed.
            if ($e->id === $class && !isset($this->definitions[$class])) {
                throw $e;
            }

            throw new EntryNotInstantiableException(
                $e->id,
                $e->getMessage(),
                0,
                $e,
            );
        }
    }

    /**
     * Returns the registered definitions.
     *
     * @return array<string, mixed> Definitions in their normalized form, indexed by entry ID.
     */
    public function getDefinitions(): array
    {
        return $this->definitions;
    }

    /**
     * Checks whether an entry is registered.
     *
     * Returns `false` for a class that is not registered, although {@see get()} can create it: Yii injects a
     * class-typed action parameter only when this method returns `true`.
     *
     * @param string $class Entry ID.
     */
    public function has($class): bool
    {
        return isset($this->definitions[$class]);
    }

    /**
     * Checks whether an entry is registered as a singleton.
     *
     * @param string $class         Entry ID.
     * @param bool   $checkInstance Whether the instance must be built already.
     */
    public function hasSingleton($class, $checkInstance = false): bool
    {
        return $checkInstance
            ? isset($this->shared[$class])
            : array_key_exists($class, $this->shared);
    }

    /**
     * Registers an entry that is built on every {@see get()} call, and drops the singleton it replaces.
     *
     * @param string       $class      Entry ID.
     * @param mixed        $definition Class name, configuration array, factory, instance or reference to another entry.
     * @param array<mixed> $params     Constructor arguments, indexed either by name or by position.
     *
     * @throws InvalidConfigException when the definition is invalid.
     */
    public function set($class, $definition = [], array $params = []): static
    {
        // @phpstan-ignore argument.type (Yii's method rejects a value of any other type.)
        $definition = $this->normalizeDefinition($class, $definition);

        // written in place, so an entry registered again keeps its position in `getDefinitions()`.
        $this->definitions[$class] = $definition;

        unset(
            $this->arguments[$class],
            $this->shared[$class],
            $this->targets[$class],
        );

        if ($params !== []) {
            $this->arguments[$class] = $params;
        }

        if (is_array($definition) && isset($definition['class'])) {
            /** @var Instance|string $target */
            $target = $definition['class'];

            unset($definition['class']);

            $this->targets[$class] = [$target instanceof Instance ? $target->id : $target, $definition];
        }

        return $this;
    }

    /**
     * Sets whether references inside array values are resolved, in constructor arguments and in property values.
     *
     * @param bool $value Whether to resolve them.
     */
    public function setResolveArrays($value): void
    {
        // @phpstan-ignore cast.useless (Yii accepts a value of any type.)
        $this->resolvesArrays = (bool) $value;
    }

    /**
     * Registers an entry that is built once, and drops the instance it replaces.
     *
     * @param string       $class      Entry ID.
     * @param mixed        $definition Class name, configuration array, factory, instance or reference to another entry.
     * @param array<mixed> $params     Constructor arguments, indexed either by name or by position.
     *
     * @throws InvalidConfigException when the definition is invalid.
     */
    public function setSingleton($class, $definition = [], array $params = []): static
    {
        $this->set(
            $class,
            $definition,
            $params,
        );

        $this->shared[$class] = null;

        return $this;
    }

    /**
     * Returns the object of a registered entry, and keeps it when the entry is a singleton.
     *
     * @param string                                                                  $class      Entry ID.
     * @param array<mixed>|(callable(self, array<mixed>, array<mixed>): mixed)|object $definition Definition registered
     *                                                                                            for the entry.
     * @param array<mixed>                                                            $params     Constructor arguments that replace the registered ones with the same index.
     * @param array<mixed>                                                            $config     Property values that replace the registered ones with the same name.
     *
     * @return object Object, or whatever value a registered factory returned.
     */
    private function createEntry(
        string $class,
        array|callable|object $definition,
        array $params,
        array $config,
    ): mixed {
        if (isset($this->arguments[$class])) {
            $params = array_replace($this->arguments[$class], $params);
        }

        if (isset($this->targets[$class])) {
            [$target, $defaults] = $this->targets[$class];

            if ($defaults !== []) {
                $config = [
                    ...$defaults,
                    ...$config,
                ];
            }

            $object = $target === $class || !isset($this->definitions[$target])
                ? $this->createObject($target, $params, $config)
                : $this->get($target, $params, $config);
        } elseif (is_object($definition) && !is_callable($definition)) {
            return $this->shared[$class] = $definition;
        } else {
            if ($params !== []) {
                $params = $this->resolve($params);
            }

            /** @var callable(self, array<mixed>, array<mixed>): object $definition */
            $object = $definition($this, $params, $config);
        }

        if (array_key_exists($class, $this->shared)) {
            $this->shared[$class] = $object;
        }

        return $object;
    }

    /**
     * Creates an instance of a class, whether or not an entry is registered under its name.
     *
     * @param string       $class  Class name.
     * @param array<mixed> $params Constructor arguments.
     * @param array<mixed> $config Property values, and constructor arguments under the `__construct()` key.
     *
     * @throws EntryNotFoundException when the class does not exist or cannot be instantiated.
     * @throws InvalidEntryException  when constructor arguments are indexed by name and by position.
     */
    private function createObject(string $class, array $params, array $config): object
    {
        $metadata = $this->metadata[$class] ??= new ClassMetadata($class);

        if (isset($config['__construct()'])) {
            /** @var array<mixed> $arguments */
            $arguments = $config['__construct()'];

            $params = array_replace($arguments, $params);

            unset($config['__construct()']);
        }

        if ($params !== []) {
            $arguments = $this->resolve($metadata->arguments($params));
        } elseif ($metadata->takesOnlyConfig) {
            // Most Yii components take just a configuration array. Resolve its references in place.
            foreach ($config as $name => $value) {
                if ($value instanceof Instance) {
                    $config[$name] = $value->get($this);
                } elseif ($this->resolvesArrays && is_array($value)) {
                    $config[$name] = $this->resolve($value);
                }
            }

            return new $class($config);
        } else {
            $arguments = $metadata->defaults === []
                ? []
                : $this->resolve($metadata->defaults);
        }

        // checked after the arguments, as Yii does, so a missing dependency is the error reported first.
        if (!$metadata->isInstantiable) {
            throw new EntryNotFoundException(
                $class,
                Message::CONTAINER_CLASS_NOT_INSTANTIABLE->getMessage($metadata->reflection->name),
            );
        }

        if ($config !== []) {
            $config = $this->resolve($config);

            if ($metadata->isConfigurable && $arguments !== []) {
                $arguments[count($arguments) - 1] = $config;
                $config = [];
            }
        }

        // Reflection and `Yii::configure()` let Yii pass a numeric string to an integer parameter or property.
        $object = $arguments === []
            ? new $class()
            : $metadata->reflection->newInstanceArgs($arguments);

        return $config === []
            ? $object
            : Yii::configure($object, $config);
    }

    /**
     * Replaces each reference with the object it points to.
     *
     * @param array<mixed> $values Constructor arguments or property values.
     *
     * @return array<mixed> Values with the same keys.
     */
    private function resolve(array $values): array
    {
        foreach ($values as $key => $value) {
            if ($value instanceof Instance) {
                $values[$key] = $value->get($this);
            } elseif ($value instanceof ParameterDefault) {
                $values[$key] = $value->evaluate($this);
            } elseif ($this->resolvesArrays && is_array($value)) {
                $values[$key] = $this->resolve($value);
            }
        }

        return $values;
    }
}
