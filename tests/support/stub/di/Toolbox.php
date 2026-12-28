<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\di;

use ArrayObject;

/**
 * Stub whose constructor defaults are objects or enum cases instead of plain values.
 */
final class Toolbox
{
    /**
     * @param ArrayObject<int, mixed>|string $bag
     * @param array<int, object>             $spares
     */
    public function __construct(
        public ArrayObject|string $bag = new ArrayObject(),
        public array $spares = [new Wheel()],
        public Level $level = Level::Low,
        public HitchInterface $hitch = new Hitch(),
        public EngineInterface $engine = new Engine(5),
    ) {
    }
}
