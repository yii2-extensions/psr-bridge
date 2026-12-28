<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\exception;

use Psr\Container\ContainerExceptionInterface;
use yii\base\InvalidConfigException;

/**
 * Thrown when a container entry cannot be built because its constructor arguments are invalid.
 */
final class InvalidEntryException extends InvalidConfigException implements ContainerExceptionInterface
{
}
