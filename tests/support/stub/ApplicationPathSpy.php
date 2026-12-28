<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub;

use Override;
use yii\web\IdentityInterface;
use yii2\extensions\psrbridge\http\Application;

/**
 * Application stub that records each call that sets the vendor or the runtime path.
 *
 * @template TUserIdentity of IdentityInterface
 *
 * @extends Application<TUserIdentity>
 */
final class ApplicationPathSpy extends Application
{
    /**
     * Names of the path setters called, in call order.
     *
     * @var list<string>
     */
    public array $pathCalls = [];

    #[Override]
    public function setRuntimePath($path): void
    {
        $this->pathCalls[] = 'runtimePath';

        parent::setRuntimePath($path);
    }

    #[Override]
    public function setVendorPath($path): void
    {
        $this->pathCalls[] = 'vendorPath';

        parent::setVendorPath($path);
    }
}
