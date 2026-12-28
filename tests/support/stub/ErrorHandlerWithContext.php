<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use stdClass;
use yii2\extensions\psrbridge\http\ErrorHandler;

/**
 * Error handler stub that receives a container singleton through its constructor for testing purposes.
 */
final class ErrorHandlerWithContext extends ErrorHandler
{
    /**
     * @param stdClass             $context Singleton resolved from the container when the handler is built.
     * @param array<string, mixed> $config  Name-value pairs used to initialize the object properties.
     */
    public function __construct(public readonly stdClass $context, array $config = [])
    {
        parent::__construct($config);
    }
}
