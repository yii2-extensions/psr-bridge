<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support\stub\runtime;

use yii\web\IdentityInterface;
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\runtime\AbstractRuntime;

/**
 * Describes a server whose mode the test chooses.
 */
final class ServerRuntime extends AbstractRuntime
{
    /**
     * @param Application<IdentityInterface> $app    Application under test.
     * @param bool                           $worker Whether the server keeps the application between requests.
     */
    public function __construct(Application $app, private readonly bool $worker = true)
    {
        parent::__construct($app);
    }

    public function getName(): string
    {
        return 'Server';
    }

    public function getVersion(): ?string
    {
        return null;
    }

    public function isWorker(): bool
    {
        return $this->worker && parent::isWorker();
    }
}
