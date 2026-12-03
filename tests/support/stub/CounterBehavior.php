<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use yii\base\Behavior;

/**
 * Counts how many times its owner triggers the `custom` event.
 */
final class CounterBehavior extends Behavior
{
    public int $calls = 0;

    /**
     * @return array<string, string>
     */
    public function events(): array
    {
        return ['custom' => 'onCustom'];
    }

    public function onCustom(): void
    {
        $this->calls++;
    }
}
