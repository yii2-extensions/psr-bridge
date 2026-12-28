<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub that cannot be instantiated and declares a dependency.
 */
abstract class AbstractPart
{
    public function __construct(public EngineInterface $engine)
    {
    }
}
