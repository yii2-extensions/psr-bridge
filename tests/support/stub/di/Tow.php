<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub whose dependencies are optional because their types accept `null`.
 */
final class Tow
{
    public function __construct(public ?HitchInterface $hitch, public ?Engine $engine = null)
    {
    }
}
