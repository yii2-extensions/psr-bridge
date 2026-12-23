<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use yii\rbac\Rule;

/**
 * Stub for a rule that remembers the visitor it first ran for, as a rule that caches the record it loads does.
 *
 * Grants access when that visitor is user `100`.
 */
final class FirstVisitorRule extends Rule
{
    public $name = 'firstVisitor';

    /**
     * User ID of the first visitor; `null` until the rule runs.
     */
    private int|string|null $visitor = null;

    /**
     * @param array<mixed> $params
     */
    public function execute($user, $item, $params): bool
    {
        $this->visitor ??= $user;

        return $this->visitor === '100';
    }
}
