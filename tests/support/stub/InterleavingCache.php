<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use Closure;
use yii\caching\ArrayCache;

use function is_string;
use function str_ends_with;

/**
 * Stub for a cache shared by several workers that runs a callback once, right before a chosen write, and can refuse
 * to store chosen keys.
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
    /**
     * Suffix of the keys the cache refuses to store, as a cache server that is down does; `null` stores every key.
     */
    public string|null $rejected = null;

    public function set($key, $value, $duration = null, $dependency = null): bool
    {
        if ($this->beforeSet !== null && is_string($key) && str_ends_with($key, $this->beforeSet[0])) {
            $callback = $this->beforeSet[1];

            $this->beforeSet = null;

            $callback();
        }

        if ($this->rejected !== null && is_string($key) && str_ends_with($key, $this->rejected)) {
            return false;
        }

        return parent::set($key, $value, $duration, $dependency);
    }
}
