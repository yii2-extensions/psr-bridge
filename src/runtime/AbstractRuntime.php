<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\runtime;

use yii\web\IdentityInterface;
use yii2\extensions\psrbridge\http\Application;

/**
 * Provides the worker statistics of the bridge application to the implementation of each server.
 */
abstract class AbstractRuntime implements RuntimeInterface
{
    /**
     * Component ID under which a debugger looks for the runtime.
     */
    private const string COMPONENT_ID = 'runtime';

    /**
     * @param Application $app Application that the server runs.
     *
     * @phpstan-param Application<IdentityInterface> $app
     */
    public function __construct(private readonly Application $app)
    {
    }

    /**
     * Returns no details; override it for a server that has some.
     */
    public function getDetails(): array
    {
        return [];
    }

    /**
     * Returns the statistics of the application, or `[]` when the server is not a worker.
     */
    public function getWorkerStats(): array
    {
        return $this->isWorker() ? $this->app->getWorkerStats() : [];
    }

    /**
     * Returns `true`; override it for a server that can also create one application per request.
     */
    public function isWorker(): bool
    {
        return true;
    }

    /**
     * Registers this runtime as the `runtime` component of the application, where it stays for every request.
     *
     * Call it before the first request. A `runtime` component of the application configuration replaces it.
     */
    final public function register(): void
    {
        $this->app->set(self::COMPONENT_ID, $this);
    }
}
