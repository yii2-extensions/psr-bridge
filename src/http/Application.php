<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\http;

use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use ReflectionProperty;
use Throwable;
use WeakMap;
use Yii;
use yii\base\{
    Component,
    Event,
    ExitException,
    InvalidArgumentException,
    InvalidCallException,
    InvalidConfigException,
    Widget,
};
use yii\data\BaseDataProvider;
use yii\db\Connection;
use yii\di\NotInstantiableException;
use yii\helpers\ArrayHelper;
use yii\web\{IdentityInterface, UrlManager};
use yii\widgets\Pjax;
use yii2\extensions\psrbridge\exception\Message;

use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_shift;
use function fnmatch;
use function gc_collect_cycles;
use function get_debug_type;
use function ini_get;
use function is_array;
use function is_callable;
use function is_object;
use function is_string;
use function memory_get_usage;
use function preg_match;
use function sscanf;
use function strpbrk;
use function strtoupper;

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
 * @template TUserIdentity of IdentityInterface
 * @extends \yii\web\Application<TUserIdentity>
 */
class Application extends \yii\web\Application implements RequestHandlerInterface
{
    /**
     * Growth of allocated memory, in bytes, that makes {@see clean()} collect before {@see gcInterval} is reached.
     */
    private const GC_MEMORY_GROWTH = 8_388_608;

    /**
     * Properties of `yii\web\UrlManager` that a request changes: the URL parts Yii reads from the request on first use,
     * the rules, and the cache of the rules that created a URL.
     */
    private const URL_MANAGER_STATE = [
        '_baseUrl',
        '_hostInfo',
        '_ruleCache',
        '_scriptUrl',
        'rules',
    ];

    /**
     * Flushes the logger during {@see finalize()} when set to `true`.
     */
    public bool $flushLogger = true;
    /**
     * Sets how many {@see clean()} calls pass between forced collections of reference cycles.
     *
     * The default `1` collects after every request. A higher value saves the cost of a collection on most requests;
     * until the next one, an unreachable object that is part of a reference cycle, and any connection, lock or file
     * handle it holds, stays alive. Whatever the value, {@see clean()} also collects when allocated memory grew by
     * 8 MiB since the last collection or reached the recycle threshold. Values below `1` act as `1`.
     */
    public int $gcInterval = 1;
    /**
     * Lists component IDs that should stay alive across requests in long-running workers.
     *
     * Keep request-sensitive components (such as `request` or `response`) out of this list. A `yii\web\UrlManager` can
     * be listed: before each request the bridge restores the host info, base URL, script URL, rules and rule cache it
     * had when it was created.
     *
     * @var array<int, string>
     */
    public array $persistentComponents = ['db', 'cache'];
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
     * Controls whether cookie validation settings are synchronized between request and response.
     *
     * Set to `false` to skip request-to-response cookie validation key synchronization.
     */
    public bool $syncCookieValidation = true;
    /**
     * Controls whether the session is opened before bootstrap and closed after it for each request.
     *
     * The bridge always isolates PHP session state between requests through {@see syncSessionIdFromRequestCookies()}:
     * it closes a session left active and applies the session `ID` from the request cookie (or an empty `ID` when the
     * cookie is missing or malformed), so a lazily opened session belongs to the current visitor. Set to `false` to
     * skip only the eager {@see openSessionFromRequestCookies()} and {@see finalizeSessionState()} hooks.
     */
    public bool $useSession = true;
    /**
     * Defines the application version string.
     */
    public string $version = '0.5.0';

    /**
     * Counts {@see clean()} calls since the last forced collection of reference cycles.
     */
    private int $cleanCalls = 0;
    /**
     * `container.singletons` definitions of the constructor config, indexed by singleton ID.
     *
     * @var array<mixed>
     */
    private readonly array $configuredSingletons;
    /**
     * Response selected by {@see end()} for the request being handled; `null` selects the `response` component.
     */
    private Response|null $endResponse = null;
    /**
     * Event handler tables that {@see cleanupEvents()} restores: empty ones for the application, whose behaviors and
     * configured handlers are attached again for each request, and those each persistent component had when it was
     * created.
     *
     * @var WeakMap<Component, array{array<mixed>, array<mixed>}>
     */
    private WeakMap $eventBaselines;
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
    private Response|null $lastResponse = null;
    /**
     * Locale state captured before the first request and restored before each later one.
     *
     * @var array{language: string, sourceLanguage: string, timeZone: string}|null
     */
    private array|null $localeBaseline = null;
    /**
     * Allocated memory, in bytes, right after the last forced collection of reference cycles.
     */
    private int $memoryAfterCollection = 0;
    /**
     * Caches the memory limit in bytes.
     */
    private int|null $memoryLimit = null;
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
     * Indicates whether to recalculate the memory limit.
     */
    private bool $shouldRecalculateMemoryLimit = false;
    /**
     * Indicates that cleanup failed during {@see finalize()}, so {@see clean()} asks for a worker recycle.
     */
    private bool $tainted = false;
    /**
     * Values of {@see URL_MANAGER_STATE} that each persistent URL manager had when it was created, indexed by property;
     * `null` until one is created.
     *
     * @var WeakMap<UrlManager, array<string, mixed>>|null
     */
    private WeakMap|null $urlManagerBaselines = null;
    /**
     * Component IDs that belong to the worker: registered before the first request or defined by the config.
     *
     * @var array<string, true>|null
     */
    private array|null $workerComponentIds = null;

    /**
     * Initializes a new application instance.
     *
     * @param array<mixed> $config Application configuration.
     *
     * @phpstan-ignore constructor.missingParentCall
     */
    public function __construct(private readonly array $config = [])
    {
        $this->eventBaselines = new WeakMap();

        // the application starts every request without handlers; the config replay attaches the configured ones.
        $this->eventBaselines[$this] = [[], []];

        $singletons = ArrayHelper::getValue($config, 'container.singletons', []);

        $this->configuredSingletons = is_array($singletons) ? $singletons : [];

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
        if (
            ++$this->cleanCalls >= $this->gcInterval
            || memory_get_usage() - $this->memoryAfterCollection >= self::GC_MEMORY_GROWTH
            || $this->isMemoryThresholdReached()
        ) {
            gc_collect_cycles();

            $this->cleanCalls = 0;
            $this->memoryAfterCollection = memory_get_usage();
        }

        return $this->tainted || $this->isMemoryThresholdReached();
    }

    /**
     * Returns Yii core components with bridge request, response, session, and error handler definitions.
     *
     * @return array<mixed> Core component definitions.
     */
    public function coreComponents(): array
    {
        return array_merge(
            parent::coreComponents(),
            [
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
            ],
        );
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
     * @param int $status Exit status, kept in the exception.
     * @param \yii\base\Response|null $response Response to return instead of the `response` component.
     *
     * @throws ExitException always, to unwind the request code.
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
     * logger flush fails.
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
                    $this->runCleanupSteps(
                        [
                            fn(): null => $this->lastResponse?->closeStream(),
                            $this->rollBackOpenTransactions(...),
                            ...$this->resetters,
                            $this->cleanupEvents(...),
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
                            $this->errorHandler->releaseResponse();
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
     * @param string $id Component ID.
     * @param bool $throwException Whether to throw when `$id` is not registered.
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

        if (
            $component instanceof Component
            && !isset($this->eventBaselines[$component])
            && $this->isPersistentComponent($id)
        ) {
            $this->eventBaselines[$component] = $this->eventTables($component);

            if ($component instanceof UrlManager) {
                $this->urlManagerBaselines ??= new WeakMap();
                $this->urlManagerBaselines[$component] = $this->urlManagerState($component);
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
        if ($this->memoryLimit === null || $this->shouldRecalculateMemoryLimit) {
            $this->memoryLimit = self::parseMemoryLimit($this->getSystemMemoryLimit());

            $this->shouldRecalculateMemoryLimit = false;
        }

        return $this->memoryLimit;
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
     * @throws ExitException when {@see end()} is called while the response is converted, for example from a
     * before-send handler.
     * @throws InvalidCallException when called while another call is still running on this application, for example
     * from a Fiber or from code that runs inside the request.
     * @throws Throwable When initialization, error handling, or response conversion cannot produce a response.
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

        try {
            return $this->terminate($this->runRequest($request));
        } catch (ExitException $e) {
            // the conversion was interrupted after the request ended, so no response is left to return.
            throw $e;
        } catch (Throwable $e) {
            if (!$this->has('errorHandler')) {
                $this->cleanupEvents();

                throw $e;
            }

            return $this->terminate($this->handleError($e));
        } finally {
            $this->endResponse = null;
            $this->handling = false;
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
     * Keeps loaded persistent components out of the configuration Yii is about to apply.
     *
     * Yii fills every missing core component ID with its default definition here, which would replace a loaded
     * persistent core component, such as `formatter`, with a new default instance on every later request.
     *
     * @param array<mixed> $config Application configuration; modified in place.
     *
     * @throws InvalidConfigException when required configuration is missing.
     */
    // @phpstan-ignore missingType.return (Keep Yii's untyped extension point compatible with existing subclasses.)
    public function preInit(&$config)
    {
        parent::preInit($config);

        // Yii always defines the core components at this point, so the list is never missing.
        if (isset($config['components']) && is_array($config['components'])) {
            foreach ($config['components'] as $id => $_) {
                // Yii exits when the error handler definition is missing, so it always keeps its definition.
                if ($id === 'errorHandler') {
                    continue;
                }

                if (is_string($id) && $this->isPersistentComponent($id) && $this->has($id, true)) {
                    unset($config['components'][$id]);
                }
            }
        }
    }

    /**
     * Overrides the cached worker memory threshold or requests recalculation from PHP's setting.
     *
     * @param int $limit Limit in bytes; a non-positive value recalculates on the next {@see getMemoryLimit()} call.
     */
    public function setMemoryLimit(int $limit): void
    {
        if ($limit <= 0) {
            $this->shouldRecalculateMemoryLimit = true;
            $this->memoryLimit = null;
        } else {
            $this->memoryLimit = $limit;
            $this->shouldRecalculateMemoryLimit = false;
        }
    }

    /**
     * Attaches the PSR-7 request to the Yii request adapter.
     *
     * @param ServerRequestInterface $request Request to attach.
     */
    protected function attachPsrRequest(ServerRequestInterface $request): void
    {
        $this->request->setPsr7Request($request);
    }

    /**
     * Closes the session after bootstrap completes.
     */
    protected function finalizeSessionState(): void
    {
        $this->response->captureSessionCookie();

        // @codeCoverageIgnoreStart
        $this->session->close();
        // @codeCoverageIgnoreEnd
    }

    /**
     * Opens the session before bootstrap when {@see useSession} is `true`.
     *
     * Runs after {@see syncSessionIdFromRequestCookies()}, so the session resumes the `ID` from the request cookie or
     * starts with a new one.
     */
    protected function openSessionFromRequestCookies(): void
    {
        // @codeCoverageIgnoreStart
        $this->session->open();
        // @codeCoverageIgnoreEnd
    }

    /**
     * Resets the error handler response target for the current request.
     */
    protected function prepareErrorHandler(): void
    {
        $this->errorHandler->setResponse($this->response);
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
        $this->restoreLocaleBaseline();
        $this->restoreUrlManagerBaselines();
        $this->resetStaticCounters();
        $this->resetRequestScopedSingletons();
        $this->reinitializeApplication();
        $this->validateRequestScopedSingletons();
        $this->resetUploadedFilesState();
        $this->resetRequestState();
        $this->prepareErrorHandler();
        $this->attachPsrRequest($request);

        if ($this->syncCookieValidation) {
            $this->syncCookieValidationState();
        }

        try {
            $this->syncSessionIdFromRequestCookies();

            if ($this->useSession) {
                $this->openSessionFromRequestCookies();
            }

            $this->bootstrap();
        } finally {
            if ($this->useSession) {
                $this->finalizeSessionState();
            }
        }
    }

    /**
     * Reinitializes the application instance for the current request.
     *
     * Components registered while handling the previous request are removed first; components registered before the
     * first request, defined by the config, or matching {@see persistentComponents} are kept.
     *
     * @throws InvalidConfigException when application configuration is invalid.
     */
    protected function reinitializeApplication(): void
    {
        if ($this->has('session', true) && $this->session->getIsActive()) {
            $this->session->close();
        }

        if ($this->has('errorHandler')) {
            $this->errorHandler->unregister();
        }

        $registeredIds = array_keys($this->getComponents());

        // remove components registered while handling the previous request, unless a persistent pattern keeps them.
        foreach ($registeredIds as $id) {
            if (!$this->isWorkerComponent((string) $id)) {
                $this->clear((string) $id);
            }
        }

        // parent constructor is called because Application uses a custom initialization pattern
        // @phpstan-ignore-next-line
        parent::__construct($this->buildReinitializationConfig());

        // the first request defines the worker baseline: components registered before it and those of the config.
        if ($this->workerComponentIds === null) {
            $this->workerComponentIds = [];

            foreach ([...$registeredIds, ...array_keys($this->getComponents())] as $id) {
                $this->workerComponentIds[(string) $id] = true;
            }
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
     * Synchronizes cookie validation settings between request and response.
     */
    protected function syncCookieValidationState(): void
    {
        $request = $this->request;
        $response = $this->response;

        $response->cookieValidationKey = $request->cookieValidationKey;
        $response->enableCookieValidation = $request->enableCookieValidation;
    }

    /**
     * Isolates PHP session state for the current request without opening the session.
     *
     * Runs for every request, regardless of {@see useSession}: closes a session left active by a previous request,
     * empties `$_SESSION` and applies the session `ID` from the request cookie, or an empty `ID` when the request carries no session cookie, so
     * a later `session_start()` resumes the current visitor's session or creates a new one. Request cookies are read
     * only when the session cookie is present. A malformed cookie value (not a `string`, or not accepted by PHP as a
     * session `ID`) is discarded and an empty `ID` is applied instead, so the session starts with a new `ID`.
     */
    protected function syncSessionIdFromRequestCookies(): void
    {
        $session = $this->session;

        $session->close();

        // the closed session leaves its data in the superglobal; a request that opens no session must not read it.
        $_SESSION = [];

        $sessionName = $session->getName();
        $sessionId = '';

        if (isset($this->request->getPsr7Request()->getCookieParams()[$sessionName])) {
            $cookieValue = $this->request->getCookies()->get($sessionName)->value ?? '';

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
     * @throws ExitException when a before-send or after-prepare handler calls {@see end()}.
     * @throws InvalidConfigException when configuration is invalid.
     * @throws NotInstantiableException when a service cannot be instantiated.
     *
     * @return ResponseInterface PSR-7 response produced by the conversion.
     */
    protected function terminate(Response $response): ResponseInterface
    {
        if ($response !== $this->response) {
            if ($this->syncCookieValidation) {
                $response->cookieValidationKey = $this->request->cookieValidationKey;
                $response->enableCookieValidation = $this->request->enableCookieValidation;
            }

            if ($this->has('session', true)) {
                $name = $this->session->getName();
                $cookie = $this->response->cookies->get($name);

                if ($cookie !== null && $response->cookies->get($name) === null) {
                    $response->cookies->add($cookie);
                }
            }
        }

        $this->lastResponse = $response;

        return $response->getPsr7Response();
    }

    /**
     * Applies `container` configuration to `Yii::$container` once per worker lifecycle.
     */
    private function bootstrapContainer(): void
    {
        $container = $this->config['container'] ?? [];

        if (is_array($container) && $container !== []) {
            $this->setContainer($container);
        }
    }

    /**
     * Builds the configuration used to reinitialize the Yii application for a new request.
     *
     * Reconfigures only request-scoped components after the first request and avoids reconfiguring
     * the global Yii container after worker initialization.
     *
     * @return array<mixed> Reinitialization configuration for {@see parent::__construct()}.
     */
    private function buildReinitializationConfig(): array
    {
        $config = $this->config;

        unset($config['container']);

        if (!isset($config['components']) || !is_array($config['components'])) {
            return $config;
        }

        foreach ($config['components'] as $id => $_) {
            if (is_string($id) && $this->isPersistentComponent($id) && $this->has($id, true)) {
                unset($config['components'][$id]);
            }
        }

        return $config;
    }

    /**
     * Restores the event handlers of the application and of persistent components, and removes every class-level
     * handler.
     */
    private function cleanupEvents(): void
    {
        $this->restoreEventBaselines();

        Event::offAll();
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
    private function endRequest(Response|null $response): Response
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
     * Reads the event handler tables of a component.
     *
     * Attaches the behaviors the component declares first, which Yii otherwise does on first use, so their handlers
     * are part of the result. Yii keeps the tables in private properties and offers no way to list or replace them,
     * hence the reflection.
     *
     * @return array{array<mixed>, array<mixed>} Handlers by event name, then handlers by wildcard pattern.
     */
    private function eventTables(Component $component): array
    {
        $component->ensureBehaviors();

        /** @var array<mixed> $events */
        $events = (new ReflectionProperty(Component::class, '_events'))->getValue($component);
        /** @var array<mixed> $wildcards */
        $wildcards = (new ReflectionProperty(Component::class, '_eventWildcards'))->getValue($component);

        return [$events, $wildcards];
    }

    /**
     * Returns the current PHP memory limit value.
     *
     * @return string Value returned by `ini_get('memory_limit')`.
     */
    private function getSystemMemoryLimit(): string
    {
        return ini_get('memory_limit');
    }

    /**
     * Handles an exception and returns the generated Yii response.
     *
     * Triggers {@see EVENT_AFTER_REQUEST} once in `STATE_AFTER_REQUEST`, whichever stage failed. An `ExitException`
     * from a handler keeps the rendered response unless {@see end()} selected another one.
     *
     * @param Throwable $exception Exception to process.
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
     * Checks whether allocated memory reached 90% of the configured limit.
     *
     * @return bool Whether allocated memory is at least 90% of {@see getMemoryLimit()}.
     */
    private function isMemoryThresholdReached(): bool
    {
        // @codeCoverageIgnoreStart
        return memory_get_usage(true) >= $this->getMemoryLimit() * 0.9;
        // @codeCoverageIgnoreEnd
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
     * @return bool Whether the value is a `string` matching the accepted syntax.
     */
    private function isValidSessionId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9,-]{1,256}$/D', $id) === 1;
    }

    /**
     * Checks whether a component ID belongs to the worker instead of a single request.
     *
     * Every ID does until the first request defines the baseline; afterwards only baseline IDs and IDs matching a
     * persistent component pattern do.
     *
     * @param string $id Component ID to check.
     *
     * @return bool Whether the component must survive reinitialization.
     */
    private function isWorkerComponent(string $id): bool
    {
        return $this->workerComponentIds === null
            || isset($this->workerComponentIds[$id])
            || $this->isPersistentComponent($id);
    }

    /**
     * Parses a PHP memory limit string into bytes.
     *
     * @param string $limit Memory limit value such as '-1', '256M', or '1024'.
     * @return int Limit in bytes, or PHP_INT_MAX for '-1'.
     */
    private static function parseMemoryLimit(string $limit): int
    {
        if ($limit === '-1') {
            // @codeCoverageIgnoreStart
            return PHP_INT_MAX;
            // @codeCoverageIgnoreEnd
        }

        $number = 0;
        $suffix = null;

        sscanf($limit, '%u%c', $number, $suffix);

        if ($suffix !== null) {
            $multipliers = [
                'K' => 1024,
                'M' => 1048576,
                'G' => 1073741824,
            ];

            $suffix = strtoupper((string) $suffix);
            $number = (int) $number * ($multipliers[$suffix] ?? 1);
        }

        return (int) $number;
    }

    /**
     * Registers the {@see requestScopedSingletons} again so the instances of the previous request are dropped.
     *
     * Runs before the application is rebuilt, so the error handler and the application behaviors built there receive
     * the instances of the current request. {@see validateRequestScopedSingletons()} reports invalid entries afterwards.
     */
    private function resetRequestScopedSingletons(): void
    {
        // on the first request Yii has not applied the config yet, so the list is read from it when it is there.
        $ids = $this->config['requestScopedSingletons'] ?? $this->requestScopedSingletons;

        $singletons = $this->configuredSingletons;

        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_string($id) && array_key_exists($id, $singletons)) {
                Yii::$container->setSingletons([$id => $singletons[$id]]);
            }
        }
    }

    /**
     * Resets the Yii static counters that derive automatic IDs, and the stack of widgets left open.
     *
     * Yii never resets them, so in a worker the first data provider of a later request would read `dp-1-page` instead
     * of `page`, automatic widget IDs would drift from `w0`, and a widget left open by a failed render would stay on
     * the stack. Yii marks these properties internal or private and offers no reset, hence the reflection.
     */
    private function resetStaticCounters(): void
    {
        (new ReflectionClass(BaseDataProvider::class))->setStaticPropertyValue('counter', 0);
        (new ReflectionClass(Pjax::class))->setStaticPropertyValue('counter', 0);

        $widget = new ReflectionClass(Widget::class);

        $widget->setStaticPropertyValue('counter', 0);
        $widget->setStaticPropertyValue('stack', []);
    }

    /**
     * Restores the event handlers the application and its persistent components had before request code ran.
     *
     * Removes handlers attached during the request even when their event never fired, and brings back the handlers
     * of behaviors and of the `on eventName` configuration that {@see cleanupEvents()} detached. The application also
     * drops its behaviors, as it does when a classic request ends.
     */
    private function restoreEventBaselines(): void
    {
        foreach ($this->eventBaselines as $component => [$events, $wildcards]) {
            (new ReflectionProperty(Component::class, '_events'))->setValue($component, $events);
            (new ReflectionProperty(Component::class, '_eventWildcards'))->setValue($component, $wildcards);
        }

        // Yii then attaches the application's declared behaviors again on first use, with the config of that request.
        (new ReflectionProperty(Component::class, '_behaviors'))->setValue($this, null);
    }

    /**
     * Restores the language, source language, and time zone the worker had before its first request.
     *
     * Yii reapplies only the keys present in the constructor config, so a value changed during a request would
     * otherwise survive into the next one when the config does not list it. Values set before the first request are
     * the baseline; configured values are applied on top by {@see reinitializeApplication()}.
     */
    private function restoreLocaleBaseline(): void
    {
        if ($this->localeBaseline === null) {
            $this->localeBaseline = [
                'language' => $this->language,
                'sourceLanguage' => $this->sourceLanguage,
                'timeZone' => $this->getTimeZone(),
            ];

            return;
        }

        $this->language = $this->localeBaseline['language'];
        $this->sourceLanguage = $this->localeBaseline['sourceLanguage'];

        $this->setTimeZone($this->localeBaseline['timeZone']);
    }

    /**
     * Restores the URL state every persistent URL manager had when it was created.
     *
     * Runs before each request instead of in {@see finalize()}, so it also covers a skipped or failed finalization and
     * URLs created after it.
     */
    private function restoreUrlManagerBaselines(): void
    {
        foreach ($this->urlManagerBaselines ?? [] as $urlManager => $state) {
            foreach ($state as $name => $value) {
                (new ReflectionProperty(UrlManager::class, $name))->setValue($urlManager, $value);
            }
        }
    }

    /**
     * Rolls back transactions left open on loaded persistent database connections and logs each one as an error.
     *
     * A classic SAPI closes the connection when the request ends, which makes the database roll back. A persistent
     * connection stays open, so the next request would otherwise run inside the previous visitor's transaction.
     */
    private function rollBackOpenTransactions(): void
    {
        foreach ($this->getComponents(false) as $id => $component) {
            if ($component instanceof Connection && $this->isPersistentComponent((string) $id)) {
                $transaction = $component->getTransaction();

                if ($transaction !== null) {
                    Yii::error(
                        "Rolling back a transaction left open on the persistent component '{$id}'.",
                        __METHOD__,
                    );

                    // a nested transaction only releases its savepoint, so roll back until none is active.
                    do {
                        $transaction->rollBack();

                        $transaction = $component->getTransaction();
                    } while ($transaction !== null);
                }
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
            $response = $this->handleRequest($this->request);

            $this->state = self::STATE_AFTER_REQUEST;

            $this->trigger(self::EVENT_AFTER_REQUEST);

            $this->state = self::STATE_END;

            return $response;
        } catch (ExitException) {
            return $this->endRequest($response);
        }
    }

    /**
     * Reads the values of {@see URL_MANAGER_STATE}.
     *
     * Yii keeps all of them but the rules in private properties, its getters fill an unset value from the current
     * request, and it offers no way to empty the rule cache, hence the reflection.
     *
     * @return array<string, mixed> Values indexed by property name.
     */
    private function urlManagerState(UrlManager $urlManager): array
    {
        $state = [];

        foreach (self::URL_MANAGER_STATE as $name) {
            $state[$name] = (new ReflectionProperty(UrlManager::class, $name))->getValue($urlManager);
        }

        return $state;
    }

    /**
     * Checks that every entry of {@see requestScopedSingletons} can be created again for each request.
     *
     * Runs after the application is rebuilt, so a failure is rendered by the error handler of the current request.
     *
     * @throws InvalidConfigException when a listed ID is missing from the `container.singletons` config or is defined
     * there as a prebuilt instance.
     */
    private function validateRequestScopedSingletons(): void
    {
        $singletons = $this->configuredSingletons;

        $definitions = Yii::$container->getDefinitions();

        foreach ($this->requestScopedSingletons as $id) {
            // the container holds the definition as Yii registered it, whichever form the config used.
            $definition = $definitions[$id] ?? null;

            // a prebuilt instance is returned as the same object on every request, so it cannot be request-scoped.
            if (!array_key_exists($id, $singletons) || (is_object($definition) && !is_callable($definition))) {
                throw new InvalidConfigException(
                    Message::REQUEST_SCOPED_SINGLETON_NOT_CONFIGURED->getMessage($id),
                );
            }
        }
    }
}
