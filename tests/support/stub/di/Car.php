<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

use yii\base\BaseObject;

/**
 * Stub that receives a dependency before its configuration.
 */
final class Car extends BaseObject
{
    public mixed $plate = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(public EngineInterface $engine, $config = [])
    {
        parent::__construct($config);
    }
}
