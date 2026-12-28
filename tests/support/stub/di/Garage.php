<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

/**
 * Stub with required, nullable, scalar and variadic constructor parameters.
 */
final class Garage
{
    /**
     * @var array<mixed>
     */
    public array $slots;

    public function __construct(
        public Car $car,
        public Wheel|null $wheel = null,
        public string $label = 'main',
        mixed ...$slots,
    ) {
        $this->slots = $slots;
    }
}
