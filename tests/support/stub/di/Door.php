<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

use yii\base\BaseObject;

/**
 * Stub that is configurable but whose last constructor parameter is not the configuration.
 */
final class Door extends BaseObject
{
    public mixed $handle = null;

    public function __construct(public mixed $color, public mixed $name)
    {
        parent::__construct();
    }
}
