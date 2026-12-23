<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use yii2\extensions\psrbridge\tests\support\stub\di\{
    AbstractColor,
    BareConfigurable,
    Color,
    Door,
    Engine,
    NullConfig,
    PlainList,
    Wheel,
};

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\di\ClassMetadataTest} test cases.
 */
final class ClassMetadataProvider
{
    /**
     * @return array<string, array{class-string, list<mixed>, bool, bool, bool}>
     */
    public static function classes(): array
    {
        return [
            'abstract and configurable' => [AbstractColor::class, [[]], true, false, false],
            'array that is not a configuration' => [PlainList::class, [[]], false, true, false],
            'configurable' => [Color::class, [[]], true, true, true],
            'configurable with a null default' => [NullConfig::class, [null], true, true, false],
            'configurable with other parameters' => [Door::class, [null, null], true, true, false],
            'configurable without parameters' => [BareConfigurable::class, [], true, true, false],
            'plain with a scalar default' => [Engine::class, [1], false, true, false],
            'plain without a constructor' => [Wheel::class, [], false, true, false],
        ];
    }
}
