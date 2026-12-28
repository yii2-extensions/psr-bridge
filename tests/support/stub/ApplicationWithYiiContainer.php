<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use yii\web\IdentityInterface;
use yii2\extensions\psrbridge\http\Application;

/**
 * Application stub that keeps Yii's container by default.
 *
 * @template TUserIdentity of IdentityInterface
 *
 * @extends Application<TUserIdentity>
 */
final class ApplicationWithYiiContainer extends Application
{
    public bool $replaceContainer = false;
}
