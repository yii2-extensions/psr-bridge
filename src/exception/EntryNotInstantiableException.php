<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\exception;

use Psr\Container\ContainerExceptionInterface;
use yii\di\NotInstantiableException;

/**
 * Thrown when a container entry exists but something it needs cannot be found.
 */
final class EntryNotInstantiableException extends NotInstantiableException implements ContainerExceptionInterface
{
}
