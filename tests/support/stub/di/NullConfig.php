<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

use yii\base\Configurable;

/**
 * Stub that is configurable and whose only constructor parameter defaults to `null` instead of an empty array.
 */
final class NullConfig implements Configurable
{
    public function __construct(public mixed $received = null)
    {
    }
}
