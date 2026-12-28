<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use yii\base\Component;

/**
 * Component stub for testing event triggering in Yii applications.
 */
final class EventComponent extends Component
{
    /**
     * Event name for internal testing.
     */
    public const string EVENT_TEST_INTERNAL = 'test.internal.event';

    public function triggerTestEvent(): void
    {
        $this->trigger(self::EVENT_TEST_INTERNAL);
    }
}
