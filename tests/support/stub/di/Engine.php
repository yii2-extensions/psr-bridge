<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub with one typed constructor argument that has a constant default.
 */
final class Engine implements EngineInterface
{
    public function __construct(public int $power = 1)
    {
    }
}
