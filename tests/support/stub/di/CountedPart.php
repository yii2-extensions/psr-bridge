<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub that counts how many times it is created.
 */
final class CountedPart
{
    public static int $created = 0;

    public function __construct()
    {
        self::$created++;
    }
}
