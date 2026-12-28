<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use Closure;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use yii\base\InvalidConfigException;
use yii\db\Exception;
use yii\rbac\{DbManager, Permission, PhpManager, Role};
use yii\web\IdentityInterface;
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\provider\AuthManagerProvider;
use yii2\extensions\psrbridge\tests\support\stub\Identity;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, RbacStorage, TestCase};

/**
 * Unit tests for the RBAC managers {@see Application} is asked to keep across requests in stateless mode.
 *
 * {@see AuthManagerProvider} for test case data providers.
 */
#[Group('http')]
#[Group('rbac')]
final class ApplicationAuthManagerTest extends TestCase
{
    /**
     * Component list that names the manager next to the default persistent components.
     */
    private const array PERSISTENT_COMPONENTS = [
        'db',
        'cache',
        'authManager',
    ];

    /**
     * Database and cache shared by every worker of a test.
     */
    private ?RbacStorage $storage = null;

    /**
     * @param class-string<DbManager>   $class
     * @param Closure(DbManager): mixed $change
     *
     * @throws Exception              if the database cannot be changed.
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(AuthManagerProvider::class, 'changesOfAnotherWorker')]
    public function testAccessFollowsChangeOfAnotherWorker(
        string $class,
        Closure $change,
        string $userId,
        bool $expected,
    ): void {
        $app = $this->createApplication($class);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            !$expected,
            $this->canEdit($app, $userId),
            'Precondition: access must differ before the change.',
        );

        $app->finalize();

        $change($this->storage()->manager($class));

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            $expected,
            $this->canEdit($app, $userId),
            'Next request must see the change.',
        );
    }

    /**
     * @param class-string<DbManager> $class
     *
     * @throws Exception              if the database cannot be changed.
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(AuthManagerProvider::class, 'managers')]
    public function testAccessFollowsDatabaseWhenTheCacheLosesItsEntries(string $class): void
    {
        $app = $this->createApplication($class);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertTrue(
            $this->canEdit($app, '100'),
            'Precondition: access must be granted before the change.',
        );

        $app->finalize();

        // changed behind the managers and followed by a flush, as a deployment script does.
        $this->storage()->connect()->createCommand()->delete('auth_item_child')->execute();
        $this->storage()->cache->flush();

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertFalse(
            $this->canEdit($app, '100'),
            'Data read before the flush must not be served.',
        );
    }

    /**
     * @throws Exception              if the database cannot be changed.
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testAccessFollowsTransactionOfAnotherWorkerOnceItCommits(): void
    {
        $app = $this->createApplication(\yii2\extensions\psrbridge\rbac\DbManager::class);
        $db = $this->storage()->connect();
        $writer = $this->storage()->manager(\yii2\extensions\psrbridge\rbac\DbManager::class, $db);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertTrue(
            $this->canEdit($app, '100'),
            'Precondition: access must be granted before the change.',
        );

        $app->finalize();

        $transaction = $db->beginTransaction();

        $writer->removeChild(new Role(['name' => 'roleA']), new Permission(['name' => 'edit']));

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertTrue(
            $this->canEdit($app, '100'),
            'Uncommitted change must not be visible.',
        );

        $app->finalize();

        $transaction->commit();

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertFalse(
            $this->canEdit($app, '100'),
            'Data read before the commit must not be served after it.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testAccessFollowsWhatAnotherWorkerSavesWithPhpManager(): void
    {
        $files = $this->createPhpManagerFiles();

        $app = ApplicationFactory::stateless(
            [
                'components' => ['authManager' => ['class' => PhpManager::class, ...$files]],
                'persistentComponents' => self::PERSISTENT_COMPONENTS,
            ],
        );

        $other = new PhpManager($files);

        $edit = $other->createPermission('edit');

        $other->add($edit);
        $other->assign($edit, '100');

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertTrue(
            $this->canEdit($app, '100'),
            'Precondition: access must be granted before the change.',
        );

        $app->finalize();

        $other->revoke($edit, '100');

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertFalse(
            $this->canEdit($app, '100'),
            'Next request must see the change.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testManagerLoadedByBootstrapServesItsRequest(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'bootstrap' => [
                    static function (Application $app): void {
                        $manager = $app->authManager;

                        if ($manager instanceof PhpManager) {
                            $manager->defaultRoles = ['bootstrapped'];
                        }
                    },
                ],
                'components' => [
                    'authManager' => [
                        'class' => PhpManager::class,
                        ...$this->createPhpManagerFiles(),
                    ],
                ],
            ],
        );

        for ($i = 0; $i < 2; $i++) {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            $manager = $app->authManager;

            self::assertInstanceOf(
                PhpManager::class,
                $manager,
                "Request #{$i} must have the configured manager.",
            );
            self::assertSame(
                ['bootstrapped'],
                $manager->defaultRoles,
                "Request #{$i} must use the manager its bootstrap prepared.",
            );

            $app->finalize();
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testManagerRegisteredBeforeFirstRequestIsCreatedAgainForEveryRequest(): void
    {
        $app = ApplicationFactory::stateless();

        // worker script that registers the component itself, so the config does not define it.
        $app->set(
            'authManager',
            [
                'class' => PhpManager::class,
                ...$this->createPhpManagerFiles(),
            ],
        );

        $managers = [];

        for ($i = 0; $i < 3; $i++) {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            $manager = $app->authManager;

            self::assertInstanceOf(
                PhpManager::class,
                $manager,
                "Definition must be kept for request #{$i}.",
            );
            self::assertNotContains(
                $manager,
                $managers,
                "Request #{$i} must create its own instance.",
            );
            self::assertSame(
                $manager,
                $app->authManager,
                "Request #{$i} must keep using its instance.",
            );

            $managers[] = $manager;

            $app->finalize();
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testManagerReplacedDuringRequestDoesNotReachNextRequest(): void
    {
        $app = $this->createApplication(DbManager::class);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        // manager an action installs for the current visitor only.
        $replacement = new PhpManager($this->createPhpManagerFiles());

        $edit = $replacement->createPermission('edit');

        $replacement->add($edit);
        $replacement->assign($edit, '102');

        $app->set(
            'authManager',
            $replacement,
        );

        self::assertTrue(
            $this->canEdit($app, '102'),
            'Precondition: replacement must grant access in its own request.',
        );

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertFalse(
            $this->canEdit($app, '102'),
            'Configured manager must be back.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testOtherPersistentComponentsAreKeptWhenManagerIsCreatedAgain(): void
    {
        $app = $this->createApplication(DbManager::class);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $manager = $this->manager($app);

        $cache = $app->cache;

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertNotSame(
            $manager,
            $this->manager($app),
            'Precondition: request must create its own manager.',
        );
        self::assertSame(
            $cache,
            $app->cache,
            'Listed component of another kind must be kept.',
        );
    }

    /**
     * @param class-string<DbManager>  $class
     * @param array<string, mixed>     $config
     * @param Closure(DbManager): bool $visit
     * @param Closure(DbManager): bool $isGranted
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(AuthManagerProvider::class, 'stateOfAnotherVisitor')]
    public function testStateOfAnotherVisitorDoesNotReachNextRequest(
        string $class,
        array $config,
        Closure $visit,
        Closure $isGranted,
    ): void {
        $app = $this->createApplication($class, $config);

        // the second round starts from data the worker already holds instead of data it has just loaded.
        for ($round = 0; $round < 2; $round++) {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            $app->user->setIdentity(new Identity(['id' => '100']));

            self::assertTrue(
                $visit($this->manager($app)),
                "Precondition: visitor of round #{$round} must be granted.",
            );

            $app->finalize();
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            self::assertFalse(
                $isGranted($this->manager($app)),
                "Visitor after round #{$round} must not be granted.",
            );

            $app->finalize();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = null;
    }

    /**
     * Checks the `edit` permission of a user the way application code does, through the `user` component.
     *
     * @param Application<IdentityInterface> $app Application that handles the request.
     */
    private function canEdit(Application $app, string $userId): bool
    {
        $app->user->setIdentity(new Identity(['id' => $userId]));

        return $app->user->can('edit');
    }

    /**
     * Creates an application that is asked to keep its RBAC manager.
     *
     * @param class-string<DbManager> $class  Manager class.
     * @param array<string, mixed>    $config Property values of the manager.
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     *
     * @return Application<IdentityInterface> Application of the worker under test.
     */
    private function createApplication(string $class, array $config = []): Application
    {
        return ApplicationFactory::stateless(
            [
                'components' => [
                    'authManager' => [
                        'class' => $class,
                        'db' => $this->storage()->connection,
                        'cache' => $this->storage()->cache,
                        ...$config,
                    ],
                ],
                'persistentComponents' => self::PERSISTENT_COMPONENTS,
            ],
        );
    }

    /**
     * Creates the empty files a {@see PhpManager} stores its data in.
     *
     * @return array<string, string> File paths indexed by property name.
     */
    private function createPhpManagerFiles(): array
    {
        return [
            'assignmentFile' => $this->createTempFileWithContent('<?php return [];'),
            'itemFile' => $this->createTempFileWithContent('<?php return [];'),
            'ruleFile' => $this->createTempFileWithContent('<?php return [];'),
        ];
    }

    /**
     * Returns the manager of the request being handled.
     *
     * @param Application<IdentityInterface> $app Application that handles the request.
     */
    private function manager(Application $app): DbManager
    {
        $manager = $app->authManager;

        self::assertInstanceOf(
            DbManager::class,
            $manager,
            'Configured manager must be created.',
        );

        return $manager;
    }

    private function storage(): RbacStorage
    {
        return $this->storage ??= new RbacStorage($this->createTmpFile());
    }
}
