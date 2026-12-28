<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\runtime;

/**
 * Describes the server that runs the application, for a debugger or a metrics endpoint.
 *
 * The runner of each server registers its implementation as the `runtime` application component, so a reader finds it
 * with `Yii::$app->get('runtime', false)` and one `instanceof` check, which also holds when this package is missing.
 */
interface RuntimeInterface
{
    /**
     * Returns what only this server knows, such as its limits or its pool of workers.
     *
     * Reading it can call the server, so read it once per request at most. Implementations return no credentials and no
     * data of other requests, and limit the time they wait.
     *
     * @return array{
     *   sections?: array<string, array<string, scalar|null>>,
     *   tables?: array<string, array{columns: list<string>, rows: list<list<scalar|null>>}>,
     * } Values keyed by section title and label, and tables keyed by title, with rows as wide as the columns.
     */
    public function getDetails(): array;

    /**
     * Returns the display name of the server.
     */
    public function getName(): string;

    /**
     * Returns the version of the server.
     *
     * @return string|null Version, or `null` when the server does not tell it.
     */
    public function getVersion(): string|null;

    /**
     * Returns the statistics of the worker that serves the current request.
     *
     * @return array{
     *   requests?: int,
     *   startedAt?: float|int,
     *   memoryBaseline?: int,
     *   memoryPeak?: int,
     *   memoryLimit?: int,
     *   gcInterval?: int,
     *   persistentComponents?: list<string>,
     *   resetters?: int,
     * } Statistics as {@see \yii2\extensions\psrbridge\http\Application::getWorkerStats()} describes them; `[]` when
     * the process is not a worker.
     */
    public function getWorkerStats(): array;

    /**
     * Tells whether the process keeps the application between requests.
     */
    public function isWorker(): bool;
}
