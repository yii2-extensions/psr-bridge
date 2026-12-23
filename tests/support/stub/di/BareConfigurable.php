<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

use yii\base\Configurable;

/**
 * Stub that is configurable but whose constructor takes no parameter, so its properties are written afterwards.
 */
final class BareConfigurable implements Configurable
{
    public mixed $size = null;

    public string $trace = '';

    public function __construct()
    {
        $this->trace = 'built';
    }
}
