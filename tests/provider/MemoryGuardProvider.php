<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\worker\MemoryGuardTest} test cases.
 */
final class MemoryGuardProvider
{
    /**
     * @return array<string, array{int, bool}>
     */
    public static function memoryGrowth(): array
    {
        return [
            'above the limit' => [8_388_609, true],
            'at the limit' => [8_388_608, true],
            'below the limit' => [8_388_607, false],
            'no growth' => [0, false],
        ];
    }
}
