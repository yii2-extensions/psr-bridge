<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub that is not configurable although its only constructor parameter is an array.
 */
final class PlainList
{
    public mixed $title = null;

    /**
     * @param array<mixed> $items
     */
    public function __construct(public array $items = [])
    {
    }
}
