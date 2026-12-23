<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

use yii\base\BaseObject;

/**
 * Stub whose constructor takes only the configuration, as most Yii classes do.
 */
class Color extends BaseObject
{
    public mixed $name = 'none';

    /**
     * Name the object had when `init()` ran, to check that the configuration is applied before.
     */
    public mixed $nameSeenByInit = null;

    public mixed $shade = 0;

    public function init(): void
    {
        $this->nameSeenByInit = $this->name;
    }
}
