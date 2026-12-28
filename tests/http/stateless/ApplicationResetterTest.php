<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use PHPUnit\Framework\Attributes\{Group, TestWith};
use RuntimeException;
use stdClass;
use yii\base\InvalidConfigException;
use yii\db\{Connection, Exception};
use yii\log\Logger;
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

use function array_filter;
use function is_string;
use function str_contains;

/**
 * Unit tests for the resetters and the transaction rollback that {@see Application::finalize()} runs in stateless mode.
 */
#[Group('http')]
final class ApplicationResetterTest extends TestCase
{
    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testFinalizeDetachesRollbackHandlerAttachedDuringRequest(): void
    {
        $calls = 0;

        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'db' => [
                        'class' => Connection::class,
                        'dsn' => 'sqlite::memory:',
                    ],
                ],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        // an action that attaches a handler for the current visitor and leaves its transaction open.
        $app->db->on(
            Connection::EVENT_ROLLBACK_TRANSACTION,
            static function () use (&$calls): void {
                $calls++;
            },
        );
        $app->db->beginTransaction();

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $app->db->beginTransaction()->rollBack();

        self::assertSame(
            1,
            $calls,
            'Handler must run for its own request only.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testFinalizeKeepsTransactionOnConnectionThatIsNotPersistent(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'persistentComponents' => [],
                'components' => [
                    'db' => [
                        'class' => Connection::class,
                        'dsn' => 'sqlite::memory:',
                    ],
                ],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $transaction = $app->db->beginTransaction();

        $app->finalize();

        self::assertTrue(
            $transaction->getIsActive(),
            'Request-scoped connection is discarded, not rolled back.',
        );

        $transaction->rollBack();
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testFinalizeLogsRollbackWithComponentIdUnderApplicationCategory(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'flushLogger' => false,
                'components' => [
                    'db' => [
                        'class' => Connection::class,
                        'dsn' => 'sqlite::memory:',
                    ],
                ],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $app->db->beginTransaction();

        $app->finalize();

        $logged = [];

        foreach ($app->getLog()->getLogger()->messages as $message) {
            if ($message[1] === Logger::LEVEL_ERROR) {
                $logged[] = [
                    $message[0],
                    $message[2],
                ];
            }
        }

        self::assertSame(
            [
                [
                    "Rolling back a transaction left open on the persistent component 'db'.",
                    'yii2\extensions\psrbridge\http\Application::rollBackOpenTransactions',
                ],
            ],
            $logged,
            'Error must name the component and keep its log category.',
        );
    }

    /**
     * @throws Exception              if a database statement fails.
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testFinalizeRollsBackTransactionLeftOpenOnPersistentConnection(bool $success): void
    {
        $app = ApplicationFactory::stateless(
            [
                'flushLogger' => false,
                'persistentComponents' => ['db', 'pool*'],
                'components' => [
                    'db' => [
                        'class' => Connection::class,
                        'dsn' => 'sqlite::memory:',
                    ],
                ],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        // a persistent component that is not a database connection must be skipped.
        $app->set('poolPrimary', new stdClass());
        $app->get('poolPrimary');

        $db = $app->db;

        $db->createCommand(
            <<<'SQL'
            CREATE TABLE visit (name TEXT)
            SQL,
        )->execute();

        // an action that begins nested transactions and ends without committing, as after a handled error.
        $db->beginTransaction();
        $db->beginTransaction();

        $db->createCommand()
            ->insert(
                'visit',
                ['name' => 'uncommitted'],
            )
            ->execute();

        $app->finalize($success);

        self::assertNull(
            $db->getTransaction(),
            'No transaction may stay active.',
        );
        self::assertSame(
            '0',
            (string) $db->createCommand('SELECT COUNT(*) FROM visit')->queryScalar(),
            'Uncommitted row must be rolled back.',
        );
        self::assertCount(
            1,
            array_filter(
                $app->getLog()->getLogger()->messages,
                static fn(array $message): bool => $message[1] === Logger::LEVEL_ERROR
                    && is_string($message[0])
                    && str_contains($message[0], "left open on the persistent component 'db'"),
            ),
            'Rollback must be logged once as an error.',
        );
        self::assertFalse(
            $app->clean(),
            'Successful rollback must keep the worker reusable.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testFinalizeRunsConfiguredResettersWithTheApplication(bool $success): void
    {
        $received = [];

        $app = ApplicationFactory::stateless(
            [
                'resetters' => [
                    static function (Application $app) use (&$received): void {
                        $received[] = $app;
                    },
                ],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));
        $app->finalize($success);

        self::assertSame(
            [$app],
            $received,
            'Resetter must run once and receive the application.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testFinalizeRunsEveryResetterAndRequestsRecycleWhenOneThrows(): void
    {
        $ran = [];

        $app = ApplicationFactory::stateless(
            [
                'resetters' => [
                    static function () use (&$ran): never {
                        $ran[] = 'first';

                        throw new RuntimeException(
                            'first resetter failure',
                        );
                    },
                    static function () use (&$ran): never {
                        $ran[] = 'second';

                        throw new RuntimeException(
                            'second resetter failure',
                        );
                    },
                    static function () use (&$ran): void {
                        $ran[] = 'third';
                    },
                ],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        try {
            $app->finalize();

            self::fail(
                'Resetter exception must propagate.',
            );
        } catch (RuntimeException $e) {
            self::assertSame(
                'second resetter failure',
                $e->getMessage(),
                'Last resetter exception must propagate.',
            );
            self::assertSame(
                'first resetter failure',
                $e->getPrevious()?->getMessage(),
                'Earlier resetter exception must be chained.',
            );
        }

        self::assertSame(
            [
                'first',
                'second',
                'third',
            ],
            $ran,
            'Every resetter must run, in order.',
        );
        self::assertTrue(
            $app->clean(),
            'Failed resetter must request a worker recycle.',
        );
    }
}
