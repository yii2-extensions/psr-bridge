<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\http;

use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use Yii;
use yii\base\{Component, ExitException, InvalidArgumentException, InvalidCallException, InvalidConfigException};
use yii\db\Connection;
use yii\di\NotInstantiableException;
use yii\rbac\ManagerInterface;
use yii\web\IdentityInterface;
use yii2\extensions\psrbridge\di\Container;
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\worker\{
    ComponentBaselines,
    LocaleBaseline,
    MemoryGuard,
    OpenTransactions,
    RequestScopedSingletons,
    WorkerUsage,
    YiiInternals,
};

use function array_diff_key;
use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_shift;
use function array_values;
use function count;
use function fnmatch;
use function get_debug_type;
use function is_array;
use function is_string;
use function max;
use function preg_match;
use function strpbrk;

/**
 * Handles PSR-7 requests with a stateless Yii application lifecycle.
 *
 * `RequestHandlerInterface` PSR-7 request handler contract.
 *
 * This handler requires post-emission finalization when used by a PSR-15 host. The request lifecycle
 * spans two calls: {@see handle()} runs the request and returns the PSR-7 response (pre-send), then the runtime emits
 * it and MUST call {@see finalize()} to complete Yii's after-send lifecycle and release per-request worker state.
 *
 * Calling {@see handle()} without {@see finalize()} leaves event tracking attached across requests in workers.
 *
 * @property int $memoryLimit Worker memory limit in bytes. A non-positive assignment requests a fresh PHP setting.
 *
 * @template TUserIdentity of IdentityInterface
 *
 * @extends \yii\web\Application<TUserIdentity>
 */
class Application extends \yii\web\Application implements RequestHandlerInterface
{
    /**
     * Root aliases Yii derives from the base, vendor and runtime paths.
     */
    private const array PATH_ALIASES = [
        '@app' => true,
        '@bower' => true,
        '@npm' => true,
        '@runtime' => true,
        '@vendor' => true,
    ];

    /**
     * Flushes the logger during {@see finalize()} when set to `true`.
     */
    public bool $flushLogger = true;
    /**
     * Sets how many {@see clean()} calls pass between forced collections of reference cycles.
     *
     * The default `10` saves the cost of a collection on nine of every ten requests; until the next one, an
     * unreachable object that is part of a reference cycle, and any connection, lock or file handle it holds, stays
     * alive. Set it to `1` to collect after every request. Whatever the value, {@see clean()} also collects when
     * allocated memory grew by 8 MiB since the last collection or reached the recycle threshold. Values below `1` act
     * as `1`.
     */
    public int $gcInterval = 10;
    /**
     * Lists component IDs that should stay alive across requests in long-running workers.
     *
     * Keep request-sensitive components (such as `request` or `response`) out of this list. A `yii\web\UrlManager` can
     * be listed: before each request the bridge restores the host info, base URL, script URL, rules and rule cache it
     * had when it was created. An RBAC manager (`yii\rbac\ManagerInterface`) is created again for each request even when
     * listed: it holds roles, permissions and visitor state that must not reach the next request.
     *
     * @var array<int, string>
     */
    public array $persistentComponents = ['db', 'cache'];
    /**
     * Replaces Yii's container in `Yii::$container` with the faster {@see Container} when the worker starts.
     *
     * Applies to the constructor config and to the default of a subclass; a later change has no effect. The entries
     * registered before carry over. A subclass of Yii's container is never replaced. Code that kept a reference to the
     * replaced container still holds it, so read `Yii::$container` instead of keeping one.
     */
    public bool $replaceContainer = true;
    /**
     * Lists `Yii::$container` singleton IDs that must not outlive a request.
     *
     * Before each request the bridge registers each one again from the `container.singletons` constructor config,
     * which drops the instance built for the previous request. Use it for a singleton that captures a request-scoped
     * component, such as `user`. Every ID must be defined in `container.singletons`.
     *
     * @var array<int, string>
     */
    public array $requestScopedSingletons = [];
    /**
     * Lists callables that {@see finalize()} runs after every request to reset worker-lifetime state.
     *
     * Each one receives the application. Use them for state the bridge cannot know, such as a container singleton
     * that keeps data of the current visitor. All of them run even if one throws, and a failure makes {@see clean()}
     * return `true`.
     *
     * @var array<array-key, callable(self<TUserIdentity>): mixed>
     */
    public array $resetters = [];
    /**
     * Defines the application version string.
     */
    public string $version = '0.6.0';
    /**
     * Event handlers and URL state the persistent components had when they were created.
     */
    private readonly ComponentBaselines $baselines;
    /**
     * Response selected by {@see end()} for the request being handled; `null` selects the `response` component.
     */
    private ?Response $endResponse = null;
    /**
     * Indicates that a {@see handle()} call is running, so an overlapping call is rejected.
     */
    private bool $handling = false;
    /**
     * Value of {@see persistentComponents} that {@see persistentIds} and {@see persistentPatterns} were built from.
     *
     * @var array<int, string>
     */
    private array $indexedComponents = [];
    /**
     * Stores the converted Yii response awaiting after-send finalization.
     */
    private ?Response $lastResponse = null;
    /**
     * Language, source language and time zone the worker had before its first request.
     */
    private readonly LocaleBaseline $localeBaseline;
    /**
     * Collection policy and memory limit of the worker.
     */
    private readonly MemoryGuard $memoryGuard;
    /**
     * Entries of {@see persistentComponents} as keys, to match an exact component ID without walking the list.
     *
     * @var array<array-key, true>
     */
    private array $persistentIds = [];
    /**
     * Entries of {@see persistentComponents} that hold a shell wildcard.
     *
     * @var array<int, string>
     */
    private array $persistentPatterns = [];
    /**
     * Configuration Yii prepared for the first request, with the paths, time zone and container taken out and the core
     * components merged in; `null` until the first request, which runs Yii's own preparation in full.
     *
     * @var array<mixed>|null
     */
    private ?array $preparedConfig = null;
    /**
     * Base path and time zone the first request ended up with, and the `vendorPath` and `runtimePath` it applied;
     * `null` marks a path the configuration left to its default.
     *
     * @var array{basePath: string, vendorPath: string|null, runtimePath: string|null, timeZone: string}|null
     */
    private ?array $preparedPaths = null;
    /**
     * Indicates that {@see prepareForRequest()} reached the step that attaches the PSR-7 request being handled.
     */
    private bool $requestAttached = false;
    /**
     * Path aliases as {@see preInit()} last left them; `null` until a request after the first restores them.
     *
     * @var array<string, mixed>|null
     */
    private ?array $restoredAliases = null;
    /**
     * Indicates that {@see prepareForRequest()} isolated the PHP session state for the request being handled.
     */
    private bool $sessionIsolated = false;
    /**
     * Registers the {@see requestScopedSingletons} again for each request and validates them.
     */
    private readonly RequestScopedSingletons $singletons;
    /**
     * Indicates that cleanup failed during {@see finalize()}, so {@see clean()} asks for a worker recycle.
     */
    private bool $tainted = false;
    /**
     * Requests handled, start time and memory of the worker.
     */
    private readonly WorkerUsage $usage;
    /**
     * Component IDs that belong to the worker, as keys: registered before the first request or defined by the config.
     *
     * @var array<array-key, int>|null
     */
    private ?array $workerComponentIds = null;

    /**
     * Initializes a new application instance.
     *
     * @param array<mixed> $config Application configuration.
     *
     * @phpstan-ignore constructor.missingParentCall
     */
    public function __construct(private readonly array $config = [])
    {
        $this->localeBaseline = new LocaleBaseline();
        $this->memoryGuard = new MemoryGuard();
        $this->usage = new WorkerUsage();
        $this->baselines = new ComponentBaselines($this);
        $this->singletons = new RequestScopedSingletons($config);

        $this->bootstrapContainer();
    }

    /**
     * Collects reference cycles when due and reports whether the runtime should recycle the worker.
     *
     * A collection is due on every {@see gcInterval} call, or sooner when allocated memory grew by 8 MiB since the
     * last one or reached 90% of the configured limit.
     *
     * Returns `true` when allocated memory is at least 90% of the configured limit after a collection, or when
     * cleanup failed in an earlier {@see finalize()} call, which leaves worker state that later requests cannot trust.
     * An unlimited PHP memory setting maps to `PHP_INT_MAX`.
     *
     * @return bool Whether allocated memory is at least 90% of the limit or an earlier cleanup failed.
     */
    public function clean(): bool
    {
        return $this->memoryGuard->clean($this->gcInterval) || $this->tainted;
    }

    /**
     * Returns Yii core components with bridge request, response, session, and error handler definitions.
     *
     * @return array<mixed> Core component definitions.
     */
    public function coreComponents(): array
    {
        return [
            ...parent::coreComponents(),
            'errorHandler' => [
                'class' => ErrorHandler::class,
            ],
            'request' => [
                'class' => Request::class,
            ],
            'response' => [
                'class' => Response::class,
            ],
            'session' => [
                'class' => Session::class,
            ],
        ];
    }

    /**
     * Ends the request without sending the response or exiting the worker.
     *
     * Runs the steps Yii's `end()` takes before sending: triggers {@see EVENT_AFTER_REQUEST} when the request has not
     * reached it, then, unless the request already ended, selects `$response`, or the `response` component when it is
     * `null`. It then throws `ExitException`, which {@see handle()} catches to return the selected response, as
     * `yii\base\Application::run()` does to send it. The exit status has no effect: a worker has no process exit code
     * to report for one request, so the response keeps its own status code.
     *
     * In an after-send handler, {@see finalize()} catches the exception and skips the remaining after-send handlers.
     * While the response is converted, for example in a before-send handler, the exception propagates from
     * {@see handle()} because no response can be returned. Code that catches `ExitException` keeps the request running.
     *
     * @param int                     $status   Exit status, kept in the exception.
     * @param \yii\base\Response|null $response Response to return instead of the `response` component.
     *
     * @throws ExitException            always, to unwind the request code.
     * @throws InvalidArgumentException when `$response` is neither `null` nor a bridge {@see Response}.
     *
     * @return never
     */
    public function end($status = 0, $response = null)
    {
        if ($response !== null && !$response instanceof Response) {
            throw new InvalidArgumentException(
                Message::END_RESPONSE_INVALID->getMessage(Response::class, get_debug_type($response)),
            );
        }

        $this->endRequest($response);

        throw new ExitException($status);
    }

    /**
     * Completes after-send processing and worker cleanup following the runtime's emission attempt.
     *
     * On success, calls {@see Response::completeSend()} on the response returned by {@see handle()}. Pass `false`
     * when emission failed to skip after-send. Even if an after-send handler throws, a transaction left open on a
     * persistent database connection is rolled back and logged as an error, then the {@see resetters} run, then
     * event cleanup runs, so handlers those steps attach are removed too; logger flushing runs when
     * enabled and a converted response is available. Each step runs even if an earlier one throws, and the file
     * stream of the response is always closed and the stored response references released; the last exception thrown
     * propagates with the earlier one as its previous exception.
     *
     * A failure in the stream close, the rollback, a resetter, event cleanup or the logger flush makes {@see clean()}
     * return `true` from then on; a failure in an after-send handler alone does not.
     *
     * Call exactly once per emission attempt. Keep this call outside an emitter catch block so an after-send
     * exception is not treated as an emission failure and does not cause a second call.
     *
     * An after-send handler that calls {@see end()} skips the remaining after-send handlers without an error.
     *
     * @param bool $success Whether emission completed successfully.
     *
     * @throws Throwable when an after-send handler, the stream close, the rollback, a resetter, event cleanup, or
     *                   logger flush fails.
     */
    public function finalize(bool $success = true): void
    {
        try {
            if ($success) {
                $this->lastResponse?->completeSend();
            }
        } catch (ExitException) {
            // the response is already emitted; `end()` only stops the after-send handlers, as `exit` does in Yii.
            $this->lastResponse->isSent = true;
        } finally {
            try {
                try {
                    // the order of these steps is a contract: resetters run after the rollback, and event cleanup
                    // runs last so it also removes the handlers the earlier steps attach. Each step receives the
                    // application.
                    $this->runCleanupSteps(
                        [
                            fn(): null => $this->lastResponse?->closeStream(),
                            $this->rollBackOpenTransactions(...),
                            // a resetter can reset the peak memory PHP reports.
                            $this->usage->recordPeak(...),
                            ...$this->resetters,
                            $this->baselines->restoreEvents(...),
                        ],
                    );
                } finally {
                    try {
                        if ($this->flushLogger && $this->lastResponse !== null) {
                            $this->getLog()->getLogger()->flush(true);
                        }
                    } finally {
                        $this->lastResponse = null;

                        if ($this->has('errorHandler', true)) {
                            $this->get('errorHandler')->releaseResponse();
                        }
                    }
                }
            } catch (Throwable $e) {
                // an after-send failure leaves the worker reusable; a cleanup failure does not.
                $this->tainted = true;

                throw $e;
            }
        }
    }

    /**
     * Returns the component and records the event handlers a persistent component has when it is created, and the URL
     * state when it is a URL manager.
     *
     * @param string $id             Component ID.
     * @param bool   $throwException Whether to throw when `$id` is not registered.
     *
     * @throws InvalidConfigException when `$id` refers to a nonexistent component ID.
     *
     * @return object|null Component, or `null` when it is not registered and `$throwException` is `false`.
     *
     * @phpstan-return ($throwException is true ? object : object|null)
     */
    public function get($id, $throwException = true)
    {
        $component = parent::get($id, $throwException);

        if ($component instanceof Component) {
            // the exact match is repeated here: most lookups are for request components, and this saves them a call.
            if ($this->indexedComponents === $this->persistentComponents && $this->persistentPatterns === []) {
                $persistent = isset($this->persistentIds[$id]);
            } else {
                $persistent = $this->isPersistentComponent($id);
            }

            if ($persistent) {
                $this->baselines->capture($component);
            }
        }

        return $component;
    }

    /**
     * Returns the cached memory limit, parsing PHP's setting when needed.
     *
     * @return int Limit in bytes, or `PHP_INT_MAX` for an unlimited PHP setting.
     */
    public function getMemoryLimit(): int
    {
        return $this->memoryGuard->memoryLimit;
    }

    /**
     * Returns the statistics of the worker, for a debugger or a metrics endpoint.
     *
     * Every request that {@see handle()} accepted counts, a failed one included. The bridge cannot tell a worker from
     * a runtime that builds the application for a single request, which reads as a worker on its first request.
     *
     * `memoryBaseline` and `memoryPeak` are memory in use; the peak covers the whole life of the worker, also when the
     * application calls `memory_reset_peak_usage()` before each request. `memoryLimit` is the allocated memory at which
     * {@see clean()} asks for a recycle, and is missing when the limit is unlimited.
     *
     * @return array{}|array{
     *   requests: int,
     *   startedAt: float,
     *   memoryBaseline: int,
     *   memoryPeak: int,
     *   memoryLimit?: int,
     *   gcInterval: int,
     *   persistentComponents: list<string>,
     *   resetters: int,
     * } Statistics, with memory in bytes and `startedAt` as a Unix timestamp; `[]` before the first request.
     */
    public function getWorkerStats(): array
    {
        $usage = $this->usage->read();

        if ($usage === null) {
            return [];
        }

        $stats = [
            ...$usage,
            'gcInterval' => max(1, $this->gcInterval),
            'persistentComponents' => array_values($this->persistentComponents),
            'resetters' => count($this->resetters),
        ];

        $recycleThreshold = $this->memoryGuard->getRecycleThreshold();

        if ($recycleThreshold !== null) {
            $stats['memoryLimit'] = $recycleThreshold;
        }

        return $stats;
    }

    /**
     * Handles a PSR-7 request and returns the prepared response before emission.
     *
     * The runtime must emit this response and call {@see finalize()}. Application and request state are
     * reinitialized before handling; bootstrap observes the current request's session state.
     *
     * When the previous response was not finalized, logs a warning and finalizes it as a failed emission first, so
     * its cleanup runs and its after-send handlers do not.
     *
     * A request that calls {@see end()} or throws `ExitException`, including from bootstrap, an event handler or the
     * error action, returns the response selected by {@see end()} or the `response` component.
     *
     * @param ServerRequestInterface $request Request to process.
     *
     * @throws ExitException        when {@see end()} is called while the response is converted, for example from a
     *                              before-send handler.
     * @throws InvalidCallException when called while another call is still running on this application, for example
     *                              from a Fiber or from code that runs inside the request.
     * @throws Throwable            When initialization, error handling, or response conversion cannot produce a response.
     *
     * @return ResponseInterface Prepared response; after-send processing remains deferred.
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->handling) {
            throw new InvalidCallException(
                Message::HANDLE_ALREADY_RUNNING->getMessage(),
            );
        }

        if ($this->lastResponse !== null) {
            Yii::warning(
                Message::HANDLE_CYCLE_NOT_FINALIZED->getMessage(),
                __METHOD__,
            );

            $this->finalize(false);
        }

        $this->handling = true;

        $this->usage->countRequest();

        try {
            return $this->terminate($this->runRequest($request));
        } catch (ExitException $e) {
            // the conversion was interrupted after the request ended, so no response is left to return.
            throw $e;
        } catch (Throwable $e) {
            if (!$this->has('errorHandler')) {
                $this->baselines->restoreEvents($this);

                throw $e;
            }

            $this->attachRequestForErrorHandling($request);
            $this->isolateSessionForErrorHandling();

            return $this->terminate($this->handleError($e));
        } finally {
            $this->endResponse = null;
            $this->handling = false;
            $this->requestAttached = false;
            $this->sessionIsolated = false;
        }
    }

    /**
     * Sets the per-request state to `STATE_INIT`; bootstrap runs after the PSR request is attached.
     */
    public function init(): void
    {
        $this->state = self::STATE_INIT;
    }

    /**
     * Prepares the configuration Yii is about to apply, in full for the first request only.
     *
     * The first request runs Yii's preparation, which resolves the paths on disk, registers their aliases, sets the time
     * zone and merges the core components, and keeps the result. Later requests receive that result from
     * {@see reinitializeApplication()} and only restore what a request can change: the path aliases, the vendor and
     * runtime paths, the time zone, and the base path when it differs. The paths and aliases are set again only when
     * one of them differs from what the previous restoration left. A base path that is removed or points elsewhere
     * after the first request is therefore not detected; restart the worker after a deployment.
     *
     * Loaded persistent components are kept out of the configuration in both cases: Yii fills every missing core
     * component ID with its default definition, which would replace a loaded persistent core component, such as
     * `formatter`, with a new default instance on every later request.
     *
     * @param array<mixed> $config Application configuration; modified in place.
     *
     * @throws InvalidConfigException when required configuration is missing.
     */
    // @phpstan-ignore missingType.return (Keep Yii's untyped extension point compatible with existing subclasses.)
    public function preInit(&$config)
    {
        if ($this->preparedPaths !== null) {
            $paths = $this->preparedPaths;

            // nothing to restore when no request changed a path or one of its aliases since they were last set.
            $unchanged = array_intersect_key(Yii::$aliases, self::PATH_ALIASES) === $this->restoredAliases
                && $this->getBasePath() === $paths['basePath']
                && ($paths['vendorPath'] === null || $this->getVendorPath() === $paths['vendorPath'])
                && ($paths['runtimePath'] === null || $this->getRuntimePath() === $paths['runtimePath']);

            if (!$unchanged) {
                if ($this->getBasePath() === $paths['basePath']) {
                    Yii::setAlias('@app', $paths['basePath']);
                } else {
                    $this->setBasePath($paths['basePath']);
                }

                if ($paths['vendorPath'] !== null) {
                    $this->setVendorPath($paths['vendorPath']);
                }

                if ($paths['runtimePath'] !== null) {
                    $this->setRuntimePath($paths['runtimePath']);
                }

                $this->restoredAliases = array_intersect_key(Yii::$aliases, self::PATH_ALIASES);
            }

            $this->setTimeZone($paths['timeZone']);

            return;
        }

        $hasVendorPath = isset($config['vendorPath']);
        $hasRuntimePath = isset($config['runtimePath']);

        parent::preInit($config);

        $this->preparedConfig = $config;
        $this->preparedPaths = [
            'basePath' => $this->getBasePath(),
            'vendorPath' => $hasVendorPath ? $this->getVendorPath() : null,
            'runtimePath' => $hasRuntimePath ? $this->getRuntimePath() : null,
            // the configured zone, `UTC` when PHP has no default one, or the zone the worker started with.
            'timeZone' => $this->getTimeZone(),
        ];

        // Yii always defines the core components at this point, so the list is never missing.
        $components = $config['components'] ?? [];

        if (is_array($components)) {
            $config['components'] = $this->withoutLoadedPersistentComponents($components);
        }
    }

    /**
     * Overrides the cached worker memory limit or requests recalculation from PHP's setting.
     *
     * @param int $limit Limit in bytes; a non-positive value recalculates on the next {@see getMemoryLimit()} call.
     */
    public function setMemoryLimit(int $limit): void
    {
        $this->memoryGuard->setMemoryLimit($limit);
    }

    /**
     * Attaches the PSR-7 request to the Yii request adapter.
     *
     * @param ServerRequestInterface $request Request to attach.
     */
    protected function attachPsrRequest(ServerRequestInterface $request): void
    {
        $this->get('request')->setPsr7Request($request);
    }

    /**
     * Resets the error handler response target for the current request.
     */
    protected function prepareErrorHandler(): void
    {
        $this->get('errorHandler')->setResponse($this->get('response'));
    }

    /**
     * Prepares the application state for a new PSR-7 request.
     *
     * @param ServerRequestInterface $request Request to bind to the Yii adapter.
     *
     * @throws InvalidConfigException when application configuration is invalid.
     */
    protected function prepareForRequest(ServerRequestInterface $request): void
    {
        // the order of these steps is a contract: each one relies on what the earlier ones restored or rebuilt.
        $this->localeBaseline->restore($this);
        $this->baselines->restoreUrlManagers();

        YiiInternals::resetStaticCounters();

        // registered again before the application is rebuilt, so the error handler and the application behaviors
        // built there receive the instances of the current request. On the first request Yii has not applied the
        // config yet, so the list is read from it when it is there.
        $this->singletons->reset($this->config['requestScopedSingletons'] ?? $this->requestScopedSingletons);

        $this->reinitializeApplication();

        // validated after the application is rebuilt, so the error handler of the current request renders a failure.
        $this->singletons->validate($this->requestScopedSingletons);

        $this->resetUploadedFilesState();
        $this->resetRequestState();
        $this->prepareErrorHandler();

        // set first: a request whose body cannot be parsed is still attached when `setPsr7Request()` throws.
        $this->requestAttached = true;

        $this->attachPsrRequest($request);

        $this->syncSessionIdFromRequestCookies();

        $this->sessionIsolated = true;

        $this->bootstrap();
    }

    /**
     * Reinitializes the application instance for the current request.
     *
     * Components registered while handling the previous request are removed first; components registered before the
     * first request, defined by the config, or matching {@see persistentComponents} are kept. RBAC managers keep their
     * definition only, so the request creates its own instance.
     *
     * @throws InvalidConfigException when application configuration is invalid.
     */
    protected function reinitializeApplication(): void
    {
        if ($this->has('session', true)) {
            /** @var \yii\web\Session $session */
            $session = $this->get('session');

            if ($session->getIsActive()) {
                $session->close();
            }
        }

        if ($this->has('errorHandler')) {
            $this->get('errorHandler')->unregister();
        }

        // remove components registered while handling the previous request, unless a persistent pattern keeps them.
        // Every ID belongs to the worker until the first request defines the baseline.
        if ($this->workerComponentIds !== null) {
            foreach (array_diff_key($this->getComponents(), $this->workerComponentIds) as $id => $_) {
                if (!$this->isPersistentComponent((string) $id)) {
                    $this->clear((string) $id);
                }
            }
        }

        $this->releaseAuthManagers();

        // parent constructor is called because Application uses a custom initialization pattern
        // @phpstan-ignore-next-line
        parent::__construct($this->buildReinitializationConfig());

        // the first request defines the worker baseline: the components registered once the configuration is applied,
        // which are those of the configuration and those registered before the request.
        if ($this->workerComponentIds === null) {
            $this->workerComponentIds = array_flip(array_keys($this->getComponents()));
        }
    }

    /**
     * Resets route and action resolution state.
     */
    protected function resetRequestState(): void
    {
        $this->controller = null;
        $this->requestedRoute = '';
        $this->requestedAction = null;
        $this->requestedParams = [];
    }

    /**
     * Resets uploaded file static state for the current request.
     */
    protected function resetUploadedFilesState(): void
    {
        UploadedFile::reset();
    }

    /**
     * Isolates PHP session state for the current request without opening the session.
     *
     * Runs for every request and opens no session: closes a session left active by a previous request,
     * empties `$_SESSION` and applies the session `ID` from the request cookie, or an empty `ID` when the request
     * carries no session cookie, so a later `session_start()` resumes the current visitor's session or creates a new
     * one. Request cookies are read only when the session cookie is present. A malformed cookie value (not a `string`,
     * or not accepted by PHP as a session `ID`) is discarded and an empty `ID` is applied instead, so the session
     * starts with a new `ID`.
     */
    protected function syncSessionIdFromRequestCookies(): void
    {
        /** @var \yii\web\Session $session */
        $session = $this->get('session');

        $session->close();

        // the closed session leaves its data in the superglobal; a request that opens no session must not read it.
        $_SESSION = [];

        $sessionName = $session->getName();

        $sessionId = '';

        $request = $this->get('request');

        if (isset($request->getPsr7Request()->getCookieParams()[$sessionName])) {
            $cookieValue = $request->getCookies()->get($sessionName)->value ?? '';

            if ($this->isValidSessionId($cookieValue)) {
                $sessionId = $cookieValue;
            }
        }

        $session->setId($sessionId);
        $session->setHasSessionId($sessionId !== '');
    }

    /**
     * Converts the Yii response to PSR-7 and stores it for deferred after-send finalization.
     *
     * Runs the pre-send conversion only. After-send finalization, event cleanup, and logger flushing are deferred to
     * {@see finalize()}, which the runtime calls once the PSR-7 response has been emitted.
     *
     * @param Response $response Yii response to convert.
     *
     * @throws ExitException            when a before-send or after-prepare handler calls {@see end()}.
     * @throws InvalidConfigException   when configuration is invalid.
     * @throws NotInstantiableException when a service cannot be instantiated.
     *
     * @return ResponseInterface PSR-7 response produced by the conversion.
     */
    protected function terminate(Response $response): ResponseInterface
    {
        if ($response !== $this->response && $this->has('session', true)) {
            $name = $this->session->getName();
            $cookie = $this->response->cookies->get($name);

            if ($cookie !== null && $response->cookies->get($name) === null) {
                $response->cookies->add($cookie);
            }
        }

        $this->lastResponse = $response;

        return $response->getPsr7Response();
    }

    /**
     * Attaches the PSR-7 request when the request failed before {@see prepareForRequest()} did.
     *
     * Error rendering and log targets read the `request` component, which holds no PSR-7 request at that point and
     * throws on every read. The uploaded file state of the previous request is dropped first. A failure here, such as
     * a missing `request` component or a body the parsers reject, is discarded so the original error is the one
     * rendered; `setPsr7Request()` keeps the request attached when its body cannot be parsed.
     *
     * @param ServerRequestInterface $request Request being handled.
     */
    private function attachRequestForErrorHandling(ServerRequestInterface $request): void
    {
        if ($this->requestAttached) {
            return;
        }

        try {
            $this->resetUploadedFilesState();
            $this->attachPsrRequest($request);
        } catch (Throwable) {
            // the original error is the one to render.
        }
    }

    /**
     * Installs the bridge container and applies `container` configuration to it once per worker lifecycle.
     *
     * Yii has not applied the config yet, so {@see replaceContainer} is read from it when it is there.
     */
    private function bootstrapContainer(): void
    {
        $replace = $this->config['replaceContainer'] ?? $this->replaceContainer;

        if ($replace === true && Yii::$container::class === \yii\di\Container::class) {
            Yii::$container = Container::from(Yii::$container);
        }

        $container = $this->config['container'] ?? [];

        if (is_array($container) && $container !== []) {
            $this->setContainer($container);
        }
    }

    /**
     * Builds the configuration used to reinitialize the Yii application for a new request.
     *
     * Starts from the configuration Yii prepared for the first request once there is one, so {@see preInit()} has
     * nothing to merge again, and takes the loaded persistent components out of it. The first request receives the
     * whole configuration, which {@see preInit()} filters after keeping it. The global Yii container is configured
     * once, when the worker starts.
     *
     * @return array<mixed> Reinitialization configuration for {@see parent::__construct()}.
     */
    private function buildReinitializationConfig(): array
    {
        $config = $this->preparedConfig;

        if ($config === null) {
            // the first request: `preInit()` keeps the prepared configuration before any definition is taken out.
            $config = $this->config;

            unset($config['container']);

            return $config;
        }

        // the prepared configuration always holds the component list: Yii defined the core components in it.
        $components = $config['components'] ?? [];

        if (is_array($components)) {
            $config['components'] = $this->withoutLoadedPersistentComponents($components);
        }

        return $config;
    }

    /**
     * Ends the request as Yii's `end()` does before sending, and returns the response to convert.
     *
     * Triggers {@see EVENT_AFTER_REQUEST} when the request has not reached it, then, unless the request already ended,
     * selects `$response`. Returns the selected response, or the `response` component when none was selected. An
     * `ExitException` from an after-request handler skips the remaining handlers; the response its `end()` call
     * selected is kept.
     *
     * @param Response|null $response Response to select, or `null` for the `response` component.
     *
     * @return Response Response to convert.
     */
    private function endRequest(?Response $response): Response
    {
        if ($this->state === self::STATE_BEFORE_REQUEST || $this->state === self::STATE_HANDLING_REQUEST) {
            $this->state = self::STATE_AFTER_REQUEST;

            try {
                $this->trigger(self::EVENT_AFTER_REQUEST);
            } catch (ExitException) {
                // a handler ended the request; when it called `end()`, its response is already selected.
            }
        }

        // the bridge never enters `STATE_SENDING_RESPONSE`: `STATE_END` covers conversion and after-send.
        if ($this->state !== self::STATE_END) {
            $this->state = self::STATE_END;
            $this->endResponse = $response;
        }

        return $this->endResponse ?? $this->response;
    }

    /**
     * Handles an exception and returns the generated Yii response.
     *
     * Triggers {@see EVENT_AFTER_REQUEST} once in `STATE_AFTER_REQUEST`, whichever stage failed. An `ExitException`
     * from a handler keeps the rendered response unless {@see end()} selected another one.
     *
     * @param Throwable $exception Exception to process.
     *
     * @return Response Response generated by the error handler.
     */
    private function handleError(Throwable $exception): Response
    {
        try {
            $response = $this->errorHandler->handleException($exception);
        } catch (ExitException) {
            // the error action ended the request, for example through a Pjax widget in the error view.
            return $this->endRequest(null);
        }

        // `end()` in a handler must find the after-request stage already reached, or it triggers the event again.
        $this->state = self::STATE_AFTER_REQUEST;

        try {
            $this->trigger(self::EVENT_AFTER_REQUEST);
        } catch (ExitException) {
            return $this->endRequest($response);
        }

        $this->state = self::STATE_END;

        return $response;
    }

    /**
     * Isolates PHP session state when the request failed before {@see prepareForRequest()} did.
     *
     * PHP keeps the session `ID` of the previous request until {@see syncSessionIdFromRequestCookies()} replaces it,
     * so an error rendered without it would read, and send the cookie of, the previous visitor's session. The `ID` of
     * the request cookie is applied when it can be read; an empty `ID` is applied otherwise.
     */
    private function isolateSessionForErrorHandling(): void
    {
        if ($this->sessionIsolated) {
            return;
        }

        try {
            $this->syncSessionIdFromRequestCookies();
        } catch (Throwable) {
            // the request or its cookies cannot be read after the session was closed; the original error is the one
            // to render.
            $_SESSION = [];

            $this->session->setId('');
            $this->session->setHasSessionId(false);
        }
    }

    /**
     * Checks whether a component ID matches any persistent component pattern.
     *
     * Supports exact matches and shell wildcard patterns (e.g. `redis*`, `cache?`).
     *
     * @param string $id Component ID to check.
     *
     * @return bool Returns `true` when the ID matches a persistent component entry.
     */
    private function isPersistentComponent(string $id): bool
    {
        // the list is public, so it can change at any time.
        if ($this->indexedComponents !== $this->persistentComponents) {
            $this->indexedComponents = $this->persistentIds = $this->persistentPatterns = [];

            // each entry is copied by value: assigning the list would keep an entry held by reference tied to it.
            foreach ($this->persistentComponents as $key => $entry) {
                $this->indexedComponents[$key] = $entry;
                $this->persistentIds[$entry] = true;

                if (strpbrk($entry, '*?[') !== false) {
                    $this->persistentPatterns[] = $entry;
                }
            }
        }

        if ($this->persistentIds[$id] ?? false) {
            return true;
        }

        foreach ($this->persistentPatterns as $pattern) {
            if (fnmatch($pattern, $id, FNM_NOESCAPE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks the bridge's session ID syntax: 1 to 256 letters, digits, commas, or hyphens.
     *
     * This does not establish that the ID exists in session storage; strict-mode handling happens when opened.
     *
     * @param mixed $id Cookie value after optional Yii signature validation.
     *
     * @return bool Whether the value is a `string` matching the accepted syntax.
     */
    private function isValidSessionId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9,-]{1,256}$/D', $id) === 1;
    }

    /**
     * Drops the RBAC managers the previous request left loaded, before the configuration is applied, and keeps their
     * definitions.
     *
     * A manager answers from the roles and permissions it read before, which another worker can have changed since, and
     * keeps what the previous visitor left in it, such as default roles or the state of a rule object.
     */
    private function releaseAuthManagers(): void
    {
        foreach ($this->getComponents(false) as $id => $component) {
            if ($component instanceof ManagerInterface) {
                // registering its definition again drops the instance created from it.
                $this->setComponents(array_intersect_key($this->getComponents(), [$id => $component]));
            }
        }
    }

    /**
     * Rolls back transactions left open on loaded persistent database connections and logs each one as an error.
     */
    private function rollBackOpenTransactions(): void
    {
        foreach ($this->getComponents(false) as $id => $component) {
            if ($component instanceof Connection && $this->isPersistentComponent((string) $id)) {
                OpenTransactions::rollBack($component, $id);
            }
        }
    }

    /**
     * Runs every cleanup step in order, continuing after a failure.
     *
     * The last exception thrown propagates with the earlier one as its previous exception.
     *
     * @param array<array-key, callable(self<TUserIdentity>): mixed> $steps Steps left to run.
     */
    private function runCleanupSteps(array $steps): void
    {
        if ($steps === []) {
            return;
        }

        try {
            array_shift($steps)($this);
        } finally {
            $this->runCleanupSteps($steps);
        }
    }

    /**
     * Runs the request from its preparation to the after-request event and returns the response to convert.
     *
     * An `ExitException`, thrown by {@see end()} or by request code, ends the request as
     * `yii\base\Application::run()` does, with the response handled so far when the action already returned one.
     *
     * @param ServerRequestInterface $request Request to process.
     *
     * @throws InvalidConfigException when application configuration is invalid.
     *
     * @return Response Response to convert.
     */
    private function runRequest(ServerRequestInterface $request): Response
    {
        $response = null;

        try {
            $this->prepareForRequest($request);

            $this->state = self::STATE_BEFORE_REQUEST;

            $this->trigger(self::EVENT_BEFORE_REQUEST);

            $this->state = self::STATE_HANDLING_REQUEST;

            /** @var Response $response */
            $response = $this->handleRequest($this->get('request'));

            $this->state = self::STATE_AFTER_REQUEST;

            $this->trigger(self::EVENT_AFTER_REQUEST);

            $this->state = self::STATE_END;

            return $response;
        } catch (ExitException) {
            return $this->endRequest($response);
        }
    }

    /**
     * Removes the definitions of loaded persistent components, so applying the configuration keeps their instances.
     *
     * The error handler always keeps its definition: Yii exits when it is missing. An RBAC manager keeps it too, so
     * applying the configuration drops the instance of the previous request.
     *
     * @param array<mixed> $components Component definitions indexed by ID.
     *
     * @return array<mixed> Definitions Yii has to apply for the request.
     */
    private function withoutLoadedPersistentComponents(array $components): array
    {
        $loaded = $this->getComponents(false);

        foreach ($components as $id => $_) {
            // the pattern match comes last: few of the defined components are loaded at this point.
            if (
                is_string($id)
                && isset($loaded[$id])
                && $id !== 'errorHandler'
                && !$loaded[$id] instanceof ManagerInterface
                && $this->isPersistentComponent($id)
            ) {
                unset($components[$id]);
            }
        }

        return $components;
    }
}
