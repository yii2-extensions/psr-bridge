<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\rbac;

use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use yii\base\InvalidConfigException;
use yii\db\{Connection, Exception};
use yii\rbac\{Permission, Role};
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\rbac\DbManager;
use yii2\extensions\psrbridge\tests\support\stub\InterleavingCache;
use yii2\extensions\psrbridge\tests\support\TestCase;

use function array_filter;
use function array_keys;
use function array_map;
use function explode;
use function file_get_contents;
use function preg_replace;
use function stripos;

/**
 * Unit tests for {@see DbManager} cache consistency between managers that share a cache.
 */
#[Group('rbac')]
final class DbManagerTest extends TestCase
{
    /**
     * Cache shared by every manager of a test.
     */
    private InterleavingCache|null $cache = null;
    /**
     * Path of the SQLite database every connection of a test opens.
     */
    private string $database = '';

    /**
     * @throws Exception if the database cannot be changed.
     */
    public function testAccessFollowsCommittedChangeCachedMeanwhileByAnotherManager(): void
    {
        $writer = $this->createManager();
        $db = $this->connection($writer);

        $transaction = $db->beginTransaction();

        $writer->removeChild($this->role($writer, 'roleA'), $this->permission($writer));

        self::assertTrue(
            $this->createManager()->checkAccess(1, 'edit'),
            'Another connection must still see the committed permission.',
        );

        $transaction->commit();

        self::assertFalse(
            $this->createManager()->checkAccess(1, 'edit'),
            'Structure cached before the commit must not survive it.',
        );
        self::assertFalse(
            $db->hasEventHandlers(Connection::EVENT_COMMIT_TRANSACTION),
            'Commit handler must be detached.',
        );
        self::assertFalse(
            $db->hasEventHandlers(Connection::EVENT_ROLLBACK_TRANSACTION),
            'Rollback handler must be detached.',
        );
    }

    /**
     * @throws Exception if the database cannot be changed.
     */
    public function testAccessForgetsAssignmentRolledBackToSavepoint(): void
    {
        $writer = $this->createManager();
        $db = $this->connection($writer);

        $transaction = $db->beginTransaction();
        $savepoint = $db->beginTransaction();

        $writer->assign($this->role($writer, 'roleA'), 3);

        self::assertTrue(
            $writer->checkAccess(3, 'edit'),
            'Writer must see the assignment it made inside the savepoint.',
        );

        $savepoint->rollBack();

        self::assertFalse(
            $writer->checkAccess(3, 'edit'),
            'Assignment rolled back to the savepoint must not grant access.',
        );

        $transaction->rollBack();
    }

    /**
     * @throws Exception if the database cannot be changed.
     */
    public function testAccessIgnoresChangeThatIsRolledBack(): void
    {
        $writer = $this->createManager();
        $db = $this->connection($writer);

        self::assertTrue(
            $writer->checkAccess(1, 'edit'),
            'Permission must be granted before the change.',
        );

        $transaction = $db->beginTransaction();

        $writer->removeChild($this->role($writer, 'roleA'), $this->permission($writer));
        $writer->revokeAll(2);

        self::assertFalse(
            $writer->checkAccess(2, 'edit'),
            'Writer must see its own uncommitted revocation.',
        );

        self::assertFalse(
            $writer->checkAccess(1, 'edit'),
            'Writer must see its own uncommitted change.',
        );
        self::assertSame(
            [],
            array_keys($writer->getRolesByUser(2)),
            'Writer must see its own uncommitted assignments.',
        );
        self::assertTrue(
            $this->createManager()->checkAccess(1, 'edit'),
            'Uncommitted change must not reach another manager through the cache.',
        );

        $transaction->rollBack();

        self::assertTrue(
            $writer->checkAccess(1, 'edit'),
            'Writer must forget the change it rolled back.',
        );
        self::assertTrue(
            $writer->checkAccess(2, 'edit'),
            'Writer must forget the revocation it rolled back.',
        );
        self::assertSame(
            ['roleA'],
            array_keys($writer->getRolesByUser(2)),
            'Writer must forget the assignments it rolled back.',
        );
        self::assertTrue(
            $this->createManager()->checkAccess(1, 'edit'),
            'Rolled back change must not reach another manager.',
        );
        self::assertFalse(
            $db->hasEventHandlers(Connection::EVENT_COMMIT_TRANSACTION),
            'Commit handler must be detached.',
        );
        self::assertFalse(
            $db->hasEventHandlers(Connection::EVENT_ROLLBACK_TRANSACTION),
            'Rollback handler must be detached.',
        );

        self::assertSame(
            ['roleA'],
            array_keys($writer->getRolesByUser(1)),
            'Writer must read the committed roles after the rollback.',
        );

        // removed behind the managers, so only a copy the writer cached after the rollback still holds the role.
        $db->createCommand()->delete('auth_assignment', ['user_id' => '1'])->execute();

        self::assertSame(
            ['roleA'],
            array_keys($this->createManager()->getRolesByUser(1)),
            'Writer must store in the shared cache again.',
        );
    }

    /**
     * @throws Exception if the database cannot be changed.
     */
    public function testCachedDataIsReusedByAnotherManager(): void
    {
        $first = $this->createManager();

        $first->getRolesByUser(1);
        $first->checkAccess(1, 'edit');

        // changed behind the managers, so only a cached copy still holds the earlier data.
        $db = $this->connection($first);

        $db->createCommand()->delete('auth_item_child')->execute();
        $db->createCommand()->delete('auth_assignment', ['user_id' => '2'])->execute();
        $db->createCommand()->insert(
            'auth_assignment',
            [
                'item_name' => 'roleB',
                'user_id' => '1',
                'created_at' => 1,
            ],
        )->execute();

        $second = $this->createManager();

        self::assertSame(
            ['roleA'],
            array_keys($second->getRolesByUser(1)),
            'Roles must come from the shared cache.',
        );
        self::assertTrue(
            $second->checkAccess(1, 'edit'),
            'Structure must come from the shared cache.',
        );
    }

    public function testCacheKeyCarriesVersionThatChangesOnInvalidation(): void
    {
        $manager = $this->createManager(['cacheKey' => 'custom']);

        $manager->getRolesByUser(1);

        $first = $manager->cacheKey;

        self::assertMatchesRegularExpression(
            '/^custom[0-9a-f]{16}$/',
            $first,
            "Cache key must gain a version of '16' hexadecimal digits after its configured value.",
        );
        self::assertSame(
            $first,
            'custom' . $this->version('custom'),
            'Version must be stored next to the configured cache key.',
        );

        $other = $this->createManager(['cacheKey' => 'custom']);

        $other->getRolesByUser(1);

        self::assertSame(
            $first,
            $other->cacheKey,
            'Another manager must read the stored version.',
        );

        $manager->invalidateCache();

        self::assertNotSame(
            $first,
            $manager->cacheKey,
            'Invalidation must start a new version.',
        );
        self::assertSame(
            $manager->cacheKey,
            'custom' . $this->version('custom'),
            'Other managers must read the new version.',
        );
    }

    public function testManagerKeepsItsVersionUntilItInvalidatesTheCache(): void
    {
        $manager = $this->createManager();

        $manager->getRolesByUser(1);

        $version = $manager->cacheKey;

        $this->createManager()->invalidateCache();

        $manager->getRolesByUser(2);

        self::assertSame(
            $version,
            $manager->cacheKey,
            'Version must be read once for the lifetime of the manager.',
        );
    }

    public function testManagerResolvesConnectionGivenAsConfiguration(): void
    {
        $manager = new DbManager(
            [
                'db' => [
                    'class' => Connection::class,
                    'dsn' => "sqlite:{$this->database}",
                ],
                'cache' => $this->cache(),
            ],
        );

        self::assertSame(
            ['roleA'],
            array_keys($manager->getRolesByUser(1)),
            'Connection must be created from its configuration.',
        );
    }

    public function testManagerWithoutCacheReadsTheDatabase(): void
    {
        $manager = $this->createManager(['cache' => null]);

        $manager->revokeAll(1);
        $manager->assign($this->role($manager, 'roleB'), 1);

        self::assertSame(
            ['roleB'],
            array_keys($manager->getRolesByUser(1)),
            'Roles must come from the database.',
        );
        self::assertFalse(
            $manager->checkAccess(1, 'edit'),
            'Access must come from the database.',
        );
        self::assertSame(
            'rbac',
            $manager->cacheKey,
            'Cache key must stay as configured without a cache.',
        );
    }

    public function testReadsUseTheDatabaseWhenTheCacheCannotStoreTheVersion(): void
    {
        $this->cache()->rejected = 'version';

        self::assertSame(
            ['roleA'],
            array_keys($this->createManager()->getRolesByUser(1)),
            'Roles must still be read when the cache refuses the version.',
        );
    }

    public function testRolesFollowAssignmentChangedWhileAnotherManagerWasCachingThem(): void
    {
        $reader = $this->createManager();
        $writer = $this->createManager();

        // the writer changes the assignment after the reader read the roles and before it stores them.
        $this->cache()->beforeSet = [
            'roles1',
            function () use ($writer): void {
                $writer->revokeAll(1);
                $writer->assign($this->role($writer, 'roleB'), 1);
            },
        ];

        self::assertSame(
            ['roleA'],
            array_keys($reader->getRolesByUser(1)),
            'Reader must return the roles it read.',
        );
        self::assertSame(
            ['roleB'],
            array_keys($this->createManager()->getRolesByUser(1)),
            'Roles stored after the change from an earlier read must not be served.',
        );
    }

    public function testRolesFollowAssignmentWhenTwoManagersCachedUsersAtTheSameTime(): void
    {
        $first = $this->createManager();
        $second = $this->createManager();

        // the second manager caches another user while the first one is between reading and storing its own.
        $this->cache()->beforeSet = [
            'roles1',
            static function () use ($second): void {
                $second->getRolesByUser(2);
            },
        ];

        $first->getRolesByUser(1);

        $writer = $this->createManager();

        $writer->revokeAll(2);
        $writer->assign($this->role($writer, 'roleB'), 2);

        self::assertSame(
            ['roleB'],
            array_keys($this->createManager()->getRolesByUser(2)),
            'Roles of every cached user must follow the change.',
        );
    }

    public function testStructureFollowsChangeMadeWhileAnotherManagerWasCachingIt(): void
    {
        $reader = $this->createManager();
        $writer = $this->createManager();

        // any read gives the reader its version; the structure is stored under the key that ends with it.
        $reader->getRolesByUser(3);

        // the writer removes the permission after the reader read the structure and before it stores it.
        $this->cache()->beforeSet = [
            $reader->cacheKey,
            function () use ($writer): void {
                $writer->removeChild($this->role($writer, 'roleA'), $this->permission($writer));
            },
        ];

        self::assertTrue(
            $reader->checkAccess(1, 'edit'),
            'Reader must answer from the structure it read.',
        );
        self::assertFalse(
            $this->createManager()->checkAccess(1, 'edit'),
            'Structure stored after the change from an earlier read must not be served.',
        );
    }

    public function testThrowRuntimeExceptionWhenInvalidationCannotStoreTheVersion(): void
    {
        $manager = $this->createManager();

        $manager->getRolesByUser(1);

        $this->cache()->rejected = 'version';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            Message::RBAC_CACHE_VERSION_NOT_STORED->getMessage(),
        );

        $manager->revokeAll(1);
    }

    public function testVersionIsStartedAgainWhenTheCacheLosesIt(): void
    {
        $manager = $this->createManager();

        $manager->getRolesByUser(1);

        $this->cache()->flush();

        $other = $this->createManager();

        self::assertSame(
            ['roleA'],
            array_keys($other->getRolesByUser(1)),
            'Roles must be read again.',
        );
        self::assertSame(
            $other->cacheKey,
            'rbac' . $this->version('rbac'),
            'A new version must be stored.',
        );
    }

    /**
     * @throws Exception if the database cannot be prepared.
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = null;

        $this->database = $this->createTmpFile();

        $manager = $this->createManager(['cache' => null]);
        $db = $this->connection($manager);

        $schema = (string) file_get_contents(__DIR__ . '/../../vendor/yiisoft/yii2/rbac/migrations/schema-sqlite.sql');
        $statements = array_filter(
            array_map('trim', explode(';', (string) preg_replace('~/\*.*?\*/~s', '', $schema))),
            static fn(string $statement): bool => $statement !== '',
        );

        foreach ($statements as $statement) {
            if (stripos($statement, 'drop table') === false) {
                $db->createCommand($statement)->execute();
            }
        }

        $roleA = $manager->createRole('roleA');
        $roleB = $manager->createRole('roleB');
        $edit = $manager->createPermission('edit');

        $manager->add($roleA);
        $manager->add($roleB);
        $manager->add($edit);
        $manager->addChild($roleA, $edit);
        $manager->assign($roleA, 1);
        $manager->assign($roleA, 2);
    }

    private function cache(): InterleavingCache
    {
        return $this->cache ??= new InterleavingCache();
    }

    private function connection(DbManager $manager): Connection
    {
        self::assertInstanceOf(
            Connection::class,
            $manager->db,
            'Manager must hold an open connection.',
        );

        return $manager->db;
    }

    /**
     * Creates a manager with its own database connection, as a separate worker has, and the cache of the test.
     *
     * @param array<string, mixed> $config Property values that replace the default ones.
     */
    private function createManager(array $config = []): DbManager
    {
        $db = new Connection(['dsn' => "sqlite:{$this->database}"]);

        $db->open();

        return new DbManager(['db' => $db, 'cache' => $this->cache(), ...$config]);
    }

    private function permission(DbManager $manager): Permission
    {
        $permission = $manager->getPermission('edit');

        self::assertInstanceOf(
            Permission::class,
            $permission,
            "Fixture permission 'edit' must exist.",
        );

        return $permission;
    }

    private function role(DbManager $manager, string $name): Role
    {
        $role = $manager->getRole($name);

        self::assertInstanceOf(
            Role::class,
            $role,
            "Fixture role '{$name}' must exist.",
        );

        return $role;
    }

    /**
     * Returns the version the cache holds for the managers configured with the cache key.
     */
    private function version(string $cacheKey): string
    {
        $version = $this->cache()->get("{$cacheKey}version");

        self::assertIsString(
            $version,
            'Cache must hold a version.',
        );

        return $version;
    }
}
