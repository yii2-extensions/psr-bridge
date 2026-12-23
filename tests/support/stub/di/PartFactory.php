<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub that builds a {@see Color} from the values a container gives to a factory.
 */
final class PartFactory
{
    /**
     * @param array<mixed> $params
     * @param array<mixed> $config
     */
    public function __invoke(object $container, array $params, array $config): Color
    {
        return self::create($container, $params, $config);
    }

    /**
     * @param array<mixed> $params
     * @param array<mixed> $config
     */
    public static function create(object $container, array $params, array $config): Color
    {
        return new Color(['name' => $params, 'shade' => $config]);
    }
}
