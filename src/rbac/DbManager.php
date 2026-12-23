<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\rbac;

use Closure;
use Override;
use RuntimeException;
use yii\caching\CacheInterface;
use yii\db\Connection;
use yii2\extensions\psrbridge\exception\Message;

use function bin2hex;
use function is_string;
use function random_bytes;

/**
 * Stores RBAC data in the database as {@see \yii\rbac\DbManager} does, with a cache that stays consistent when several
 * workers read and change it at the same time.
 *
 * Every cache key carries a version that changes on each invalidation, so an entry written from data read before a
 * change is never read again, and invalidation no longer depends on a shared list of cached users. Inside a database
 * transaction the manager reads the shared cache and stores nothing in it, because the transaction may see older data
 * than the other workers. While a change made through this manager waits in an open transaction, the manager leaves
 * the shared cache aside, and it invalidates the cache again when the transaction commits.
 *
 * Every worker must use this class and share the cache: a worker that changes RBAC data through
 * `yii\rbac\DbManager` does not start a new version. Keep the component out of `persistentComponents`: the roles and
 * permissions a manager holds in memory are not refreshed. {@see cacheKey} gains the version as a suffix after the
 * first cache access. Entries of an earlier version that this manager cannot delete expire with the `defaultDuration`
 * of the cache component.
 */
class DbManager extends \yii\rbac\DbManager
{
    /**
     * Value of {@see cacheKey} before a version was added to it.
     */
    private string $baseCacheKey = '';
    /**
     * Handlers attached to the connection while a change of this manager waits in an open database transaction, as
     * `[on commit, on rollback]`; `null` when no change is waiting.
     *
     * @var array{Closure(): void, Closure(): void}|null
     */
    private array|null $uncommitted = null;
    /**
     * Version of the cache this manager reads and writes; `null` until the cache is first used.
     */
    private string|null $version = null;

    /**
     * Checks the permission without the assignments remembered from an earlier check while a change of this manager
     * waits in an open transaction, where a rollback to a savepoint can take them back unnoticed.
     *
     * @param int|string $userId
     * @param string $permissionName Name of the permission to check.
     * @param array<mixed> $params Parameters passed to the rules of the roles and permissions.
     *
     * @return bool Whether the user has the permission.
     */
    #[Override]
    public function checkAccess($userId, $permissionName, $params = [])
    {
        if ($this->uncommitted !== null) {
            $this->checkAccessAssignments = [];
        }

        return parent::checkAccess($userId, $permissionName, $params);
    }

    #[Override]
    public function getRolesByUser($userId)
    {
        return $this->withCache(fn(): array => parent::getRolesByUser($userId));
    }

    /**
     * Makes the data cached so far unreachable, for this manager and for every other one that shares the cache.
     *
     * Inside an open database transaction the shared cache is left aside until the transaction ends, and the cache is
     * invalidated again when it commits, so nothing cached in between from the data visible before the commit
     * survives it.
     *
     * @throws RuntimeException when the cache does not store the new version, which leaves the earlier data reachable
     * for the other managers.
     */
    #[Override]
    public function invalidateCache(): void
    {
        // deletes what this version cached and forgets the data held in memory.
        parent::invalidateCache();

        $cache = $this->cache;

        if (!$cache instanceof CacheInterface) {
            return;
        }

        // attached before the version is stored, so the transaction is followed even when the cache refuses it, and
        // ahead of the other listeners, so none of them can keep these from running.
        if ($this->uncommitted === null && $this->db instanceof Connection && $this->db->getTransaction() !== null) {
            $this->uncommitted = [
                $this->afterCommit(...),
                $this->afterRollback(...),
            ];

            $this->db->on(
                Connection::EVENT_COMMIT_TRANSACTION,
                $this->uncommitted[0],
                null,
                false,
            );
            $this->db->on(
                Connection::EVENT_ROLLBACK_TRANSACTION,
                $this->uncommitted[1],
                null,
                false,
            );
        }

        $this->selectBaseCacheKey();

        if (!$this->startVersion($cache)) {
            // without a version the other managers start a new one, which also leaves the earlier data behind.
            $cache->delete("{$this->baseCacheKey}version");

            throw new RuntimeException(
                Message::RBAC_CACHE_VERSION_NOT_STORED->getMessage(),
            );
        }
    }

    #[Override]
    public function loadFromCache(): void
    {
        // the structure stays in memory once loaded, so the cache is only asked for it the first time.
        if ($this->items === null) {
            $this->withCache(parent::loadFromCache(...));
        }
    }

    /**
     * Removes every assignment and invalidates the cache, which {@see \yii\rbac\DbManager} leaves holding the roles of
     * the users it cached.
     */
    #[Override]
    public function removeAllAssignments(): void
    {
        parent::removeAllAssignments();

        $this->invalidateCache();
    }

    /**
     * Invalidates the cache again once the changes are visible to the other connections.
     */
    private function afterCommit(): void
    {
        $this->endTransaction();
        $this->invalidateCache();
    }

    /**
     * Forgets the assignments read inside the transaction, which the database no longer holds.
     *
     * The structure was not kept in memory: without the cache it is read from the database on every check.
     */
    private function afterRollback(): void
    {
        $this->endTransaction();

        $this->checkAccessAssignments = [];
    }

    /**
     * Stops waiting for the transaction and detaches its handlers from the connection.
     */
    private function endTransaction(): void
    {
        if ($this->uncommitted !== null && $this->db instanceof Connection) {
            $this->db->off(
                Connection::EVENT_COMMIT_TRANSACTION,
                $this->uncommitted[0],
            );
            $this->db->off(
                Connection::EVENT_ROLLBACK_TRANSACTION,
                $this->uncommitted[1],
            );
        }

        $this->uncommitted = null;
    }

    /**
     * Takes {@see cacheKey} as the key the version is added to when the application set it, on construction or later.
     */
    private function selectBaseCacheKey(): void
    {
        if ($this->cacheKey !== "{$this->baseCacheKey}{$this->version}") {
            $this->baseCacheKey = $this->cacheKey;
            $this->version = null;
        }
    }

    /**
     * Starts a new version, which every manager that uses the cache from now on reads.
     *
     * @return bool Whether the cache stored the version; when it did not, the other managers keep the earlier one.
     */
    private function startVersion(CacheInterface $cache): bool
    {
        $this->version = bin2hex(random_bytes(8));

        $this->cacheKey = "{$this->baseCacheKey}{$this->version}";

        return $cache->set(
            "{$this->baseCacheKey}version",
            $this->version,
        );
    }

    /**
     * Runs a read of the parent class against the current version of the cache, or without the cache while a change
     * of this manager waits in an open transaction.
     *
     * @template T
     *
     * @param Closure(): T $read Read to run.
     *
     * @return T Result of the read.
     */
    private function withCache(Closure $read): mixed
    {
        $cache = $this->cache;

        if (!$cache instanceof CacheInterface) {
            return $read();
        }

        if ($this->uncommitted !== null) {
            $this->cache = null;

            try {
                return $read();
            } finally {
                $this->cache = $cache;
            }
        }

        $this->selectBaseCacheKey();

        // read on every use: another manager may have replaced the version since the last one.
        $version = $cache->get("{$this->baseCacheKey}version");

        if (is_string($version)) {
            $this->version = $version;
            $this->cacheKey = "{$this->baseCacheKey}{$version}";
        } else {
            $this->startVersion($cache);
        }

        if ($this->db instanceof Connection && $this->db->pdo?->inTransaction() === true) {
            // the transaction may see data older than what other workers committed, so nothing it reads is stored.
            $this->cache = new ReadOnlyCache($cache);

            try {
                return $read();
            } finally {
                $this->cache = $cache;
            }
        }

        return $read();
    }
}
