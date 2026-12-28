<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub that cannot be instantiated because its constructor is private.
 */
final class HiddenPart
{
    private function __construct()
    {
    }

    public static function create(): self
    {
        return new self();
    }
}
