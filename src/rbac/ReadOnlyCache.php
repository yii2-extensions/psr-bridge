<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\rbac;

use yii\caching\CacheInterface;

use function array_keys;

/**
 * Reads from another cache and stores nothing in it.
 *
 * {@see DbManager} reads through it while its database connection is inside a transaction: the transaction may see
 * data older than what other workers already committed, and such data must not reach the cache they share.
 */
final class ReadOnlyCache implements CacheInterface
{
    /**
     * Wraps a cache for reads without allowing writes.
     *
     * @param CacheInterface $cache Cache to read from.
     */
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    /**
     * Rejects new cache entries without changing the wrapped cache.
     */
    public function add($key, $value, $duration = null, $dependency = null): bool
    {
        return false;
    }

    /**
     * Delegates cache key construction to the wrapped cache.
     */
    public function buildKey($key): string
    {
        return $this->cache->buildKey($key);
    }

    /**
     * Rejects deletion without changing the wrapped cache.
     */
    public function delete($key): bool
    {
        return false;
    }

    /**
     * Checks whether the wrapped cache contains the key.
     */
    public function exists($key): bool
    {
        return $this->cache->exists($key);
    }

    /**
     * Rejects flushing the wrapped cache.
     */
    public function flush(): bool
    {
        return false;
    }

    /**
     * Returns the value from the wrapped cache, or `false` on a miss.
     */
    public function get($key): mixed
    {
        return $this->cache->get($key);
    }

    /**
     * Returns the cached value, or the result of the callable without storing it.
     */
    public function getOrSet($key, $callable, $duration = null, $dependency = null): mixed
    {
        $value = $this->cache->get($key);

        return $value === false
            ? $callable()
            : $value;
    }

    /**
     * Rejects insertion of all supplied items.
     *
     * @param array<mixed> $items Items that are not stored.
     *
     * @return array<mixed> Keys of the items, none of which was stored.
     */
    public function multiAdd($items, $duration = null, $dependency = null): array
    {
        return array_keys($items);
    }

    /**
     * Returns the requested values from the wrapped cache.
     *
     * @return array<mixed> Cached values indexed by key.
     */
    public function multiGet($keys): array
    {
        return $this->cache->multiGet($keys);
    }

    /**
     * Rejects storing all supplied items.
     *
     * @param array<mixed> $items Items that are not stored.
     *
     * @return array<mixed> Keys of the items, none of which was stored.
     */
    public function multiSet($items, $duration = null, $dependency = null): array
    {
        return array_keys($items);
    }

    /**
     * Checks whether the wrapped cache contains the offset.
     */
    public function offsetExists(mixed $offset): bool
    {
        return $this->cache->exists($offset);
    }

    /**
     * Returns the cached value for the offset, or `false` on a miss.
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->cache->get($offset);
    }

    /**
     * Ignores array-style writes without changing the wrapped cache.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
    }

    /**
     * Ignores array-style deletion without changing the wrapped cache.
     */
    public function offsetUnset(mixed $offset): void
    {
    }

    /**
     * Rejects storing the value without changing the wrapped cache.
     */
    public function set($key, $value, $duration = null, $dependency = null): bool
    {
        return false;
    }
}
