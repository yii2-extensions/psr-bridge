<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use Closure;
use yii\caching\ArrayCache;

use function is_string;
use function str_ends_with;

/**
 * Stub for a cache shared by several workers that runs a callback once, right before a chosen write.
 *
 * The callback stands for what another worker does between the moment a worker read its data and the moment it
 * stores it.
 */
final class InterleavingCache extends ArrayCache
{
    /**
     * Suffix of the key whose next write is preceded by the callback, and the callback.
     *
     * @var array{string, Closure(): void}|null
     */
    public array|null $beforeSet = null;

    public function set($key, $value, $duration = null, $dependency = null): bool
    {
        if ($this->beforeSet !== null && is_string($key) && str_ends_with($key, $this->beforeSet[0])) {
            $callback = $this->beforeSet[1];

            $this->beforeSet = null;

            $callback();
        }

        return parent::set($key, $value, $duration, $dependency);
    }
}
