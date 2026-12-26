<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\di;

use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use ReflectionParameter;
use yii\base\Configurable;
use yii\di\Instance;
use yii2\extensions\psrbridge\exception\{EntryNotFoundException, InvalidEntryException, Message};

use function array_key_first;
use function count;
use function is_int;
use function is_scalar;

/**
 * Holds what the container needs to know about a class to build it: its constructor parameters and how it is configured.
 *
 * Reads the class once. Holds no object the container built and no argument of a call, so one instance serves every
 * request.
 */
final class ClassMetadata
{
    /**
     * Value of each constructor parameter when a call gives none: a constant default, `null` when there is no default,
     * or a reference to resolve.
     *
     * @var list<mixed>
     */
    public readonly array $defaults;
    /**
     * Indicates that the class is a `yii\base\Configurable`, which receives its property values in the constructor.
     */
    public readonly bool $isConfigurable;
    /**
     * Indicates that the class can be instantiated: not an interface, abstract, nor with a non-public constructor.
     */
    public readonly bool $isInstantiable;
    /**
     * @var ReflectionClass<object> Class described by the metadata.
     */
    public readonly ReflectionClass $reflection;
    /**
     * Indicates that `$config = []` is the only constructor parameter of an instantiable `yii\base\Configurable`, as in
     * most Yii classes.
     */
    public readonly bool $takesOnlyConfig;
    /**
     * Position of each constructor parameter, indexed by name.
     *
     * @var array<string, int>
     */
    private readonly array $positions;

    /**
     * Reflects a class and records the constructor parameters and their defaults.
     *
     * @param string $class Class name.
     *
     * @throws EntryNotFoundException when the class does not exist.
     */
    public function __construct(string $class)
    {
        try {
            // @phpstan-ignore argument.type (Reflection reports a name that is not a class.)
            $this->reflection = new ReflectionClass($class);
        } catch (ReflectionException $e) {
            throw new EntryNotFoundException(
                $class,
                Message::CONTAINER_CLASS_NOT_FOUND->getMessage($class),
                $e,
            );
        }

        $defaults = [];
        $positions = [];

        foreach ($this->reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            // a variadic parameter receives nothing unless a call gives more arguments than the others take.
            if (!$parameter->isVariadic()) {
                $positions[$parameter->getName()] = count($defaults);
                $defaults[] = $this->defaultFor($parameter);
            }
        }

        $this->defaults = $defaults;
        $this->positions = $positions;

        $this->isConfigurable = $this->reflection->implementsInterface(Configurable::class);
        $this->isInstantiable = $this->reflection->isInstantiable();

        $this->takesOnlyConfig = $this->isConfigurable && $this->isInstantiable && $defaults === [[]];
    }

    /**
     * Returns the constructor arguments of a call, in order, with the default of every parameter it leaves out.
     *
     * An argument whose name or position the constructor does not declare is added at the end, where a variadic
     * parameter receives it.
     *
     * @param array<mixed> $given Arguments indexed either by name or by position.
     *
     * @throws InvalidEntryException when `$given` has both kinds of index.
     *
     * @return array<int, mixed> Arguments that still hold the references to resolve.
     */
    public function arguments(array $given): array
    {
        $arguments = $this->defaults;

        $byPosition = is_int(array_key_first($given));

        foreach ($given as $key => $value) {
            if (is_int($key) !== $byPosition) {
                throw new InvalidEntryException(
                    Message::CONTAINER_ARGUMENTS_MIXED->getMessage(),
                );
            }

            $arguments[is_int($key) ? $key : $this->positions[$key] ?? count($arguments)] = $value;
        }

        return $arguments;
    }

    /**
     * Returns the value a parameter takes when a call gives none.
     *
     * A constant default is read once. Any other default, such as `new NullLogger()`, stays a reference, so two objects
     * never share it.
     */
    private function defaultFor(ReflectionParameter $parameter): mixed
    {
        $type = $parameter->getType();
        $hasDefault = $parameter->isDefaultValueAvailable();

        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            return $hasDefault && !$type->allowsNull()
                ? new ParameterDefault($parameter, $type->getName())
                : Instance::of($type->getName(), $type->allowsNull());
        }

        $default = $hasDefault ? $parameter->getDefaultValue() : null;

        return $default === null || $default === [] || is_scalar($default)
            ? $default
            : new ParameterDefault($parameter);
    }
}
