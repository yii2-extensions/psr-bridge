<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

use RuntimeException;

/**
 * Stub whose constructor fails.
 */
final class BrokenPart
{
    public function __construct()
    {
        throw new RuntimeException(
            'Broken part.',
        );
    }
}
