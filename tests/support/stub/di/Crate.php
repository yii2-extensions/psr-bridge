<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub whose default constructor argument is a {@see CountedPart}.
 */
final class Crate
{
    public function __construct(public CountedPart|string $part = new CountedPart())
    {
    }
}
