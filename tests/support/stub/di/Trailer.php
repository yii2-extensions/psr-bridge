<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub that depends on an interface no test registers.
 */
final class Trailer
{
    public function __construct(public HitchInterface $hitch)
    {
    }
}
