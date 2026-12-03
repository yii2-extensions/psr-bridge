<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use yii\base\Component;

/**
 * Component that declares {@see CounterBehavior} through `behaviors()`, which Yii attaches lazily.
 */
final class BehaviorComponent extends Component
{
    /**
     * @return array<string, class-string>
     */
    public function behaviors(): array
    {
        return ['counter' => CounterBehavior::class];
    }
}
