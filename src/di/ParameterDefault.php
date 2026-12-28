<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\di;

use ReflectionParameter;
use yii\di\NotInstantiableException;

/**
 * Stands for a constructor parameter whose default value is evaluated for each object, such as `new NullLogger()`.
 */
final class ParameterDefault
{
    /**
     * Stores the parameter and optional class to resolve before evaluating its default.
     *
     * @param ReflectionParameter $parameter Parameter that declares the default value.
     * @param string|null         $class     Class the container is asked for before the default applies, if any.
     */
    public function __construct(
        private readonly ReflectionParameter $parameter,
        private readonly ?string $class = null,
    ) {
    }

    /**
     * Returns the object the container has for the class, or a new evaluation of the default value.
     *
     * The default applies when the class is not registered and the container cannot create it either.
     *
     * @param Container $container Container that builds the object.
     *
     * @throws NotInstantiableException when the class is registered and its entry cannot be built.
     */
    public function evaluate(Container $container): mixed
    {
        if ($this->class !== null) {
            try {
                return $container->get($this->class);
            } catch (NotInstantiableException $e) {
                if ($container->has($this->class)) {
                    throw $e;
                }
            }
        }

        return $this->parameter->getDefaultValue();
    }
}
