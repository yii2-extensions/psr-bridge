<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support;

use stdClass;
use yii\base\InvalidConfigException;
use yii\caching\ArrayCache;
use yii\db\{Connection, Exception};
use yii\rbac\DbManager;
use yii2\extensions\psrbridge\tests\support\stub\FirstVisitorRule;

use function array_filter;
use function array_map;
use function explode;
use function file_get_contents;
use function preg_replace;
use function stripos;

/**
 * Creates the RBAC data several workers share, in a SQLite database and a cache, and the managers of those workers.
 *
 * Users `100` and `101` have `roleA`, which grants `edit` and, through a rule, `own`. Nobody has `roleB`.
 */
final class RbacStorage
{
    /**
     * Cache every worker shares.
     */
    public readonly ArrayCache $cache;
    /**
     * Configuration of a connection to the database.
     *
     * @var array{class: class-string<Connection>, dsn: string}
     */
    public readonly array $connection;

    /**
     * @param string $path Path of an empty file, which becomes the database.
     *
     * @throws Exception              if the database cannot be prepared.
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function __construct(string $path)
    {
        $this->cache = new ArrayCache();

        $this->connection = [
            'class' => Connection::class,
            'dsn' => "sqlite:{$path}",
        ];

        $db = $this->connect();

        $schema = (string) file_get_contents(
            __DIR__.'/../../vendor/yiisoft/yii2/rbac/migrations/schema-sqlite.sql',
        );
        $statements = array_filter(
            array_map('trim', explode(';', (string) preg_replace('~/\*.*?\*/~s', '', $schema))),
            static fn(string $statement): bool => $statement !== '',
        );

        foreach ($statements as $statement) {
            if (stripos($statement, 'drop table') === false) {
                $db->createCommand($statement)->execute();
            }
        }

        $manager = new DbManager(['db' => $db]);

        $roleA = $manager->createRole('roleA');
        $roleB = $manager->createRole('roleB');
        $edit = $manager->createPermission('edit');
        $own = $manager->createPermission('own');

        $rule = new FirstVisitorRule();
        $edit->data = new stdClass();

        $own->ruleName = $rule->name;

        $manager->add($rule);
        $manager->add($roleA);
        $manager->add($roleB);
        $manager->add($edit);
        $manager->add($own);
        $manager->addChild($roleA, $edit);
        $manager->addChild($roleA, $own);
        $manager->assign($roleA, '100');
        $manager->assign($roleA, '101');
    }

    /**
     * Opens a connection, as a separate worker has.
     *
     * @throws Exception if the connection cannot be opened.
     */
    public function connect(): Connection
    {
        $db = new Connection(['dsn' => $this->connection['dsn']]);

        $db->open();

        return $db;
    }

    /**
     * Creates a manager with its own connection, as each worker has, and the shared cache.
     *
     * @template T of DbManager
     *
     * @param class-string<T> $class Manager class.
     * @param Connection|null $db    Connection to use instead of a new one.
     *
     * @throws Exception if the connection cannot be opened.
     *
     * @return T Manager that shares the data.
     */
    public function manager(string $class, ?Connection $db = null): DbManager
    {
        return new $class(['db' => $db ?? $this->connect(), 'cache' => $this->cache]);
    }
}
