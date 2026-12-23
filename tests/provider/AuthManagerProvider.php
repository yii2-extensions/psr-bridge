<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use Closure;
use stdClass;
use Yii;
use yii\rbac\{DbManager, Permission, Role};

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\http\stateless\ApplicationAuthManagerTest} test cases.
 */
final class AuthManagerProvider
{
    /**
     * Manager classes every case applies to.
     */
    private const array MANAGERS = [
        'bridge manager' => \yii2\extensions\psrbridge\rbac\DbManager::class,
        'Yii manager' => DbManager::class,
    ];

    /**
     * @return array<string, array{class-string<DbManager>, Closure(DbManager): mixed, string, bool}>
     */
    public static function changesOfAnotherWorker(): array
    {
        $changes = [
            'every assignment removed' => [
                static fn(DbManager $manager): mixed => $manager->removeAllAssignments(),
                '100',
                false,
            ],
            'permission added to role' => [
                static function (DbManager $manager): void {
                    $manager->addChild(new Role(['name' => 'roleB']), new Permission(['name' => 'edit']));
                    $manager->assign(new Role(['name' => 'roleB']), '102');
                },
                '102',
                true,
            ],
            'permission removed from role' => [
                static fn(DbManager $manager): bool => $manager->removeChild(
                    new Role(['name' => 'roleA']),
                    new Permission(['name' => 'edit']),
                ),
                '100',
                false,
            ],
            'role assigned to user' => [
                static fn(DbManager $manager): mixed => $manager->assign(new Role(['name' => 'roleA']), '102'),
                '102',
                true,
            ],
            'role removed' => [
                static fn(DbManager $manager): bool => $manager->remove(new Role(['name' => 'roleA'])),
                '100',
                false,
            ],
            'role revoked from user' => [
                static fn(DbManager $manager): bool => $manager->revoke(new Role(['name' => 'roleA']), '100'),
                '100',
                false,
            ],
        ];

        $cases = [];

        foreach (self::MANAGERS as $label => $class) {
            foreach ($changes as $name => $change) {
                $cases["{$label}, {$name}"] = [
                    $class,
                    ...$change,
                ];
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{class-string<DbManager>}>
     */
    public static function managers(): array
    {
        $cases = [];

        foreach (self::MANAGERS as $label => $class) {
            $cases[$label] = [$class];
        }

        return $cases;
    }

    /**
     * Each case holds the manager configuration, what a signed-in visitor does, which grants something in that request,
     * and the check of the guest that comes next, which must not find it granted.
     *
     * @return array<
     *     string,
     *     array{
     *         class-string<DbManager>,
     *         array<string, mixed>,
     *         Closure(DbManager): bool,
     *         Closure(DbManager): bool,
     *     }
     * >
     */
    public static function stateOfAnotherVisitor(): array
    {
        $states = [
            'default roles set by an action' => [
                [],
                static function (DbManager $manager): bool {
                    $manager->setDefaultRoles(['roleA']);

                    return $manager->checkAccess('102', 'edit');
                },
                static fn(DbManager $manager): bool => $manager->checkAccess('102', 'edit'),
            ],
            'default roles that depend on the visitor' => [
                ['defaultRoles' => static fn(): array => Yii::$app->user->getIsGuest() ? [] : ['roleA']],
                static fn(DbManager $manager): bool => $manager->checkAccess('102', 'edit'),
                static fn(DbManager $manager): bool => $manager->checkAccess('102', 'edit'),
            ],
            'item changed and not saved' => [
                [],
                static function (DbManager $manager): bool {
                    $manager->checkAccess('101', 'edit');

                    $permission = $manager->getPermission('own');

                    if ($permission !== null) {
                        $permission->ruleName = null;
                    }

                    return $manager->checkAccess('101', 'own');
                },
                static fn(DbManager $manager): bool => $manager->checkAccess('101', 'own'),
            ],
            'object in the data of an item changed and not saved' => [
                [],
                static function (DbManager $manager): bool {
                    $manager->checkAccess('101', 'edit');

                    $data = $manager->getPermission('edit')?->data;

                    if ($data instanceof stdClass) {
                        $data->unlimited = true;
                    }

                    return self::isUnlimited($manager);
                },
                static function (DbManager $manager): bool {
                    $manager->checkAccess('101', 'edit');

                    return self::isUnlimited($manager);
                },
            ],
            'rule that remembers its visitor' => [
                [],
                static fn(DbManager $manager): bool => $manager->checkAccess('100', 'own'),
                static fn(DbManager $manager): bool => $manager->checkAccess('101', 'own'),
            ],
        ];

        $cases = [];

        foreach (self::MANAGERS as $label => $class) {
            foreach ($states as $name => $state) {
                $cases["{$label}, {$name}"] = [$class, ...$state];
            }
        }

        return $cases;
    }

    private static function isUnlimited(DbManager $manager): bool
    {
        $data = $manager->getPermission('edit')?->data;

        return $data instanceof stdClass && isset($data->unlimited);
    }
}
