<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub enum, which a container cannot instantiate.
 */
enum Level: string
{
    case High = 'high';
    case Low = 'low';
}
