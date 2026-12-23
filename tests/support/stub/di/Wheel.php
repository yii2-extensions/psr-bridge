<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub without a constructor that is configured through its public properties.
 */
final class Wheel
{
    public mixed $extra = null;

    public int $size = 1;
}
