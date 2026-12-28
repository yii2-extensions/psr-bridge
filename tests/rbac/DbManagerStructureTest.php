<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\rbac;

use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use yii\db\Exception;
use yii\rbac\{Permission, Role};
use yii2\extensions\psrbridge\rbac\DbManager;
use yii2\extensions\psrbridge\tests\support\{RbacStorage, TestCase};

/**
 * Unit tests for the RBAC structure {@see DbManager} keeps between the managers of a worker.
 */
#[Group('rbac')]
final class DbManagerStructureTest extends TestCase
{
    /**
     * Database and cache shared by every manager of a test.
     */
    private RbacStorage|null $storage = null;

    /**
     * @throws Exception if the database cannot be changed.
     */
    public function testAccessFollowsUncommittedChangeWhenTheWorkerKeepsStructureReadBeforeIt(): void
    {
        $db = $this->storage()->connect();
        $writer = $this->storage()->manager(DbManager::class, $db);

        $transaction = $db->beginTransaction();

        $writer->removeChild(
            new Role(['name' => 'roleA']),
            new Permission(['name' => 'edit']),
        );

        // reads the committed structure and keeps it under the version the writer started.
        self::assertTrue(
            $this->createManager()->checkAccess('100', 'edit'),
            'Precondition: another connection must see the committed permission.',
        );
        self::assertFalse(
            $writer->checkAccess('100', 'edit'),
            'Writer must see its own uncommitted change.',
        );

        $transaction->rollBack();
    }

    /**
     * @throws Exception if the database cannot be changed.
     */
    public function testStructureComesFromSharedCacheInAnotherWorker(): void
    {
        self::assertTrue(
            $this->createManager()->checkAccess('100', 'edit'),
            'Precondition: access must be granted and the structure cached.',
        );

        // another worker is another process, which holds no structure yet.
        new ReflectionProperty(DbManager::class, 'structure')->setValue(null, null);

        // changed behind the managers, so only a cached copy still holds the permission.
        $this->storage()->connect()->createCommand()->delete('auth_item_child')->execute();

        self::assertTrue(
            $this->createManager()->checkAccess('100', 'edit'),
            'Structure must come from the shared cache.',
        );
    }

    /**
     * @throws Exception if the database cannot be changed.
     */
    public function testStructureIsReadOnceByTheManagersOfOneWorker(): void
    {
        $manager = $this->createManager();

        self::assertTrue(
            $manager->checkAccess('100', 'edit'),
            'Precondition: access must be granted.',
        );

        // removed from the shared cache and the database, so only the structure the worker keeps holds the permission.
        $this->storage()->cache->delete($manager->cacheKey);
        $this->storage()->connect()->createCommand()->delete('auth_item_child')->execute();

        self::assertTrue(
            $this->createManager()->checkAccess('100', 'edit'),
            'Structure of the current version must be reused.',
        );

        $this->createManager()->invalidateCache();

        self::assertFalse(
            $this->createManager()->checkAccess('100', 'edit'),
            'Structure of an earlier version must not be reused.',
        );
    }

    /**
     * @throws Exception if the database cannot be changed.
     */
    public function testStructureReadInsideTransactionIsNotKeptForLaterManagers(): void
    {
        $db = $this->storage()->connect();
        $reader = $this->storage()->manager(DbManager::class, $db);

        // a transaction keeps the data visible when it started, as under `REPEATABLE READ`.
        $db->createCommand('PRAGMA journal_mode=WAL')->queryScalar();

        // started on the PDO object, so Yii's connection does not report it.
        $pdo = $db->getMasterPdo();

        $pdo->beginTransaction();

        $db->createCommand(
            <<<SQL
            SELECT COUNT(*) FROM auth_item
            SQL,
        )->queryScalar();

        $this->createManager()->removeChild(
            new Role(['name' => 'roleA']),
            new Permission(['name' => 'edit']),
        );

        self::assertTrue(
            $reader->checkAccess('100', 'edit'),
            'Precondition: reader must see the data of its own transaction.',
        );

        $pdo->commit();

        // leaves the structure the worker keeps as the only one that can hold the permission.
        $this->storage()->cache->delete($reader->cacheKey);

        self::assertFalse(
            $this->createManager()->checkAccess('100', 'edit'),
            'Structure that predates the change must not be reused.',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = null;
    }

    /**
     * Creates a manager of the worker under test, as each of its requests does.
     *
     * @throws Exception if the connection cannot be opened.
     */
    private function createManager(): DbManager
    {
        return $this->storage()->manager(DbManager::class);
    }

    private function storage(): RbacStorage
    {
        return $this->storage ??= new RbacStorage($this->createTmpFile());
    }
}
