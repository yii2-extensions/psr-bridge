# Configuration

`http\Application` installs the bridge request, response, and error handler as core components. Keep the application's
other Yii settings, routes, access filters, and CSRF policy. The following fragment extends an existing web config; it
is not a complete application.

## Factories

Response conversion resolves two factories from `Yii::$container`:

```php
use HttpSoft\Message\{ResponseFactory, StreamFactory};
use Psr\Http\Message\{ResponseFactoryInterface, StreamFactoryInterface};

$config['container']['definitions'][ResponseFactoryInterface::class] = ResponseFactory::class;
$config['container']['definitions'][StreamFactoryInterface::class] = StreamFactory::class;
```

`ServerRequest::fromGlobals()` receives the stream and uploaded-file factories directly and creates the bridge's own
PSR-7 request; it uses no server-request factory. To use the request class of another implementation, create the request
with that implementation and pass it to `Application::handle()`. Container configuration is applied once at bridge
construction; application bootstrap runs for each request.

## Container

When the application is created, the bridge replaces Yii's container in `Yii::$container` with `di\Container`. It
accepts the same definitions and reuses constructor metadata across requests. Existing entries carry over. A subclass of
`yii\di\Container` that the application installed itself is never replaced.

It also implements `Psr\Container\ContainerInterface`. Yii uses `has()` to decide which action parameters to inject, so
it reports registered entries only. For an unregistered concrete class, `has()` can return `false` even though `get()`
can construct it. Register each class a PSR-11 consumer looks up to avoid this difference from the PSR-11 contract.

Pass the ID positionally, as in `$container->get(OrderService::class)`. Yii names this parameter `$class` in `get()` and
`has()`, while the PSR-11 interface names it `$id`.

Code that kept a reference to `Yii::$container` before the application was created still holds the replaced container.
To keep Yii's container:

```php
$config['replaceContainer'] = false;
```

### Lazy services

Both the bridge and Yii's original container accept `di\LazyService` definitions. Choose how to create each service
based on who builds it and when the caller needs its state.

| When to use it                                                                             | Definition                           | What happens                                                                |
| ------------------------------------------------------------------------------------------ | ------------------------------------ | --------------------------------------------------------------------------- |
| Every action needs the service, it has no stored state, or setup must fail during `get()`. | Ordinary class or factory            | Yii builds the service during lookup.                                       |
| You control the public constructor and want to keep the same object identity.              | Ghost with `LazyService::ghost(...)` | The callback supplies arguments for the constructor on the injected object. |
| A factory or named constructor creates the object, even with a private constructor.        | Proxy with `LazyService::proxy(...)` | The callback returns a separate instance that holds the state.              |

#### Ghost for a request's language

An action may receive the locale without needing to translate anything. The first read of `$locale->language` selects
the language and initializes the injected instance. A ghost also works when a constructor registers `$this` as a
`WeakMap` key and the caller must look up that same key.

```php
use yii2\extensions\psrbridge\di\LazyService;

final readonly class RequestLocale
{
    public function __construct(public string $language) {}
}

$config['container']['singletons'][RequestLocale::class] = LazyService::ghost(
    RequestLocale::class,
    static fn(): array => [Yii::$app->request->getPreferredLanguage(['en', 'es'])],
);
$config['requestScopedSingletons'][] = RequestLocale::class;
```

Return all required constructor arguments, including any Yii configuration array. Existing definitions using
`new LazyService($class, $arguments)` with a closure create the same kind of ghost.

#### Proxy for a file opened by a PSR-17 factory

A shop can display a return window without opening the policy file. With the [HttpSoft factories](#factories) and
`RequestLocale` above, this definition opens the translation only when the stream needs its state. Use a fresh stream
per lookup so each reader has its own position.

```php
use HttpSoft\Message\Stream;
use Psr\Http\Message\StreamInterface;
use yii\di\Container as YiiContainer;

$config['container']['definitions']['shop.returns.text'] = LazyService::proxy(
    Stream::class,
    static function (YiiContainer $di): StreamInterface {
        $language = $di->get(RequestLocale::class)->language;
        $file = $language === 'es' ? 'returns-es.txt' : 'returns-en.txt';

        return $di->get(StreamFactoryInterface::class)->createStreamFromFile(__DIR__ . '/' . $file);
    },
);
```

Pass the concrete class produced by the factory. The factory must return a compatible, non-lazy object.
`$proxy === $instance` is always `false` for the proxy and the factory result. Avoid resolving the proxy's own ID inside
its factory. See the
[shop controller example](https://github.com/yii2-extensions/psr-bridge#dependency-injection-di-container) for the
summary, language and full policy responses.

#### Initialization and worker lifetime

Both strategies use [PHP lazy objects](https://www.php.net/manual/en/language.oop5.lazy-objects.php). Choose a concrete
user-defined class with at least one stored instance property and no internal ancestor. Reading or writing stored state
triggers initialization. Calling a method that never touches state can leave the service uninitialized. If
initialization throws, the error reaches the caller at that point and PHP retries on the next access.

Both callbacks receive the usual Yii factory arguments `($container, $params, $config)`. Yii resolves references in
`$params` during lookup. Resolve dependencies inside the callback to defer their creation.

Use `container.definitions` for a fresh object per lookup. A pending object holds the container, parameters and
configuration until it initializes or is discarded. A singleton keeps its state until replaced. For visitor data, list
its ID in [`requestScopedSingletons`](#worker-state) as above and first access the state after the PSR-7 request is
attached. Keep request objects out of the callback's captured variables and never store a request-scoped object in a
worker-wide service.

## Browser cookies and lazy sessions

Load `COOKIE_VALIDATION_KEY` through the application's secret configuration. Fail on a missing value rather than falling
back to a fixed key:

```php
$key = getenv('COOKIE_VALIDATION_KEY');

if (!is_string($key) || $key === '') {
    throw new RuntimeException('COOKIE_VALIDATION_KEY must be configured.');
}

$config['components']['request']['cookieValidationKey'] = $key;
$config['components']['request']['enableCookieValidation'] = true;
$config['components']['session']['useCookies'] = false;
$config['components']['session']['useStrictMode'] = true;
```

Disable PHP's automatic session cookie handling before sessions start (`session.use_cookies=0`, or the Yii session
setting above). The bridge queues an active session cookie before closing it during response conversion. Preserve
request cookie validation so those cookies are signed: the response uses the `enableCookieValidation` and
`cookieValidationKey` of the `request` component. An empty key fails when validated cookies are accessed or a response
is converted with validation enabled.

The bridge does not open the session: it starts when the application first uses it, and a request that never does gets
no session cookie. Request preparation closes a previously active session and applies the current session cookie ID, or
clears the ID if the cookie is absent, fails signature validation, or has an invalid value. It also empties `$_SESSION`,
so a request that opens no session does not read the previous visitor's data there.

The bridge accepts IDs of 1 to 256 characters from `A-Z`, `a-z`, `0-9`, `,`, and `-`. Syntax validation is distinct from
storage validation: a well-formed unknown ID is applied. `useStrictMode=true` asks the session handler to replace
unknown IDs; keep Yii's normal login-time ID regeneration. Do not bypass cookie validation to pass a raw session ID from
the client.

The default `http\Session` ages flash messages once per request even when the session is closed and reopened. It and the
bridge error handler use process-level shutdown dispatchers without retaining completed request instances. Custom
session classes keep their configured storage behavior; verify their shutdown and close/reopen behavior separately. A
positive session-cookie `lifetime` is carried into its PSR expiration.

## Worker state

Configure lifecycle settings in the constructor config or before handling requests:

```php
$config['persistentComponents'] = ['db', 'cache'];
```

A component registered with `Yii::$app->set()` while a request is handled is removed before the next request. Components
registered before the first request, defined in the config, or matching a `persistentComponents` entry are kept, so
register worker-lifetime components in one of those three ways.

Only components whose loaded instances are safe to reuse belong in `persistentComponents`; its entries support shell
wildcard patterns as well as exact IDs. Exclude `request`, `response`, `errorHandler`, `session`, and `user`. Defaults
retain `db` and `cache`. Reinitialization uses the original constructor config for other components.

An RBAC manager is created again for every request even when its ID is listed; see
[RBAC with several workers](#rbac-with-several-workers).

A `yii\web\UrlManager` can be listed too, which saves building its rules again for every request:

```php
$config['persistentComponents'] = ['db', 'cache', 'urlManager'];
```

Before each request the bridge restores the host info, base URL, script URL, rules and rule cache the instance had when
it was created. A URL part the config does not set is therefore read from the current request again, and rules added
with `addRules()`, by an action or by a bootstrap component, do not accumulate or create URLs in a later request. This
applies to every listed `yii\web\UrlManager`, subclasses included, whatever its component ID.

Nothing else is restored. A change to another public property, such as `suffix`, or to a rule object persists, and so
does any state that a subclass or a custom rule class adds. A value computed when the instance is created stays the same
until the worker stops: `'baseUrl' => '@web'` keeps the path of the request that created it. Keep `cache` in the list as
well, because the URL manager holds the cache component it resolved first. List the ID in the constructor config: an
instance that was already in use when its ID was added is restored to the state it had at that point.

The application `language`, `sourceLanguage` and time zone return to their worker values before each request: the values
present before the first request, then the constructor config. A value an action sets for one visitor does not reach the
next request. Other application properties changed during a request persist unless the config lists them.

Yii's static counters for data providers, widgets and Pjax, and the stack of open widgets, restart before each request.
The first data provider without an `id` reads `page` and `sort`, and automatic widget IDs start at `w0`, as they do
under a classic SAPI.

A transaction left open on a persistent database connection when a request ends, for example after a handled error, is
rolled back during finalization and logged as an error, as the database does when a classic SAPI closes the connection.

For worker-lifetime state the bridge cannot know, such as a container singleton that keeps data of the current visitor,
list callables in `resetters`. Each one receives the application and runs during finalization, for successful and failed
emissions alike:

```php
$config['resetters'] = [
    static function (\yii2\extensions\psrbridge\http\Application $app): void {
        Yii::$container->get(TenantContext::class)->reset();
    },
];
```

Every resetter runs even if another one throws. A failed resetter or rollback makes `clean()` return `true`, so the
runtime recycles the worker. State that no resetter describes survives; when that is not acceptable, serve one request
per worker.

A container singleton that captures a request-scoped component, such as `user`, keeps the component of the request that
first resolved it. List its ID in `requestScopedSingletons` and the bridge registers it again from
`container.singletons` before each request, so every request builds its own instance:

```php
$config['container']['singletons'][Greeter::class] = Greeter::class;
$config['requestScopedSingletons'] = [Greeter::class];
```

Every listed ID must be defined in `container.singletons` as a class, a configuration array or a callable factory such
as [`LazyService`](#lazy-services). A missing ID or a prebuilt instance raises `InvalidConfigException`. An object that
kept a reference to the previous instance still holds it. Lazy initialization changes when the constructor runs. It does
not shorten a singleton's lifetime. The container replaces a scoped singleton when the next request starts. Unreachable
reference cycles may survive until the next collection by `clean()`.

Two limits apply. Listing an ID that is an alias of another singleton does not create that other singleton again,
because the container caches it under its own ID; list both IDs. A listed singleton can be resolved before the PSR-7
request is attached, for example when Yii builds an error handler that depends on it, so its factory must not capture
data of the current request at that point.

Declare worker-lifetime event listeners in the persistent component's `on eventName` configuration or in a behavior.
Finalization restores the handlers a persistent component had when it was created (those of its configuration, its
behaviors and its own `init()`), and removes every handler attached to it or to the application afterwards, whether its
event fired or not. The application's behaviors and `on eventName` configuration are attached again for each request, so
its behaviors start each request without state. Handlers attached to any other object, such as a container singleton,
are not touched: detach them in a resetter when they must not outlive the request.

Finalization also removes every class-level handler registered with `Event::on()`, including handlers attached before
the worker loop started, so a handler registered once in the worker script runs only for the first request. Register
class-level handlers in a bootstrap component, which runs for every request, or declare `on eventName` entries in the
application config.

Upload state is reset unconditionally during request preparation; files cannot be retained across requests.
`flushLogger` controls the logger flush during finalization.

The runtime must call `clean()` after `finalize()` for each request and stop the worker when it returns `true`; a worker
loop that skips the call never forces a collection of reference cycles and never learns that the worker must be
recycled. By default `clean()` collects unreachable reference cycles on every tenth call (`gcInterval=10`), or sooner
when memory grows. An object in such a cycle, and any connection, lock or file handle it holds, can stay alive for up to
ten more requests. To collect after every request:

```php
$config['gcInterval'] = 1;
```

`$app->memoryLimit` gives the worker's effective limit in bytes. A positive assignment overrides the cached value
without changing PHP's `memory_limit`. Assign `0` to read the PHP setting again on the next lookup. Code that uses
`worker\MemoryGuard` directly can read `$guard->memoryLimit` and change it through `setMemoryLimit()`. The `memoryLimit`
entry in the worker statistics below reports the recycle threshold at 90% of that limit.

### Worker statistics

`Application::getWorkerStats()` describes the worker that serves the request. It returns `[]` until the application
handles its first request, then:

| Key                    | Value                                                                                             |
| ---------------------- | ------------------------------------------------------------------------------------------------- |
| `requests`             | Requests handled, the current one and failed ones included                                        |
| `startedAt`            | Unix timestamp, as a `float`, of the moment the application was created                           |
| `memoryBaseline`       | Bytes in use when the application was created                                                     |
| `memoryPeak`           | Highest number of bytes seen in use since then, at the sampling points described below            |
| `memoryLimit`          | Allocated bytes at which `clean()` asks for a recycle; missing when the memory limit is unlimited |
| `gcInterval`           | Requests between two forced collections of reference cycles                                       |
| `persistentComponents` | The configured component IDs and patterns                                                         |
| `resetters`            | Number of configured resetters                                                                    |

The bridge samples the peak PHP reports when a request starts, before the resetters run and when the statistics are
read, so a resetter that calls `memory_reset_peak_usage()` does not lower `memoryPeak`. A peak that application code
erases with that function during a request, before the next sampling point, is not seen. Recycling is not affected: it
compares the memory in use, not the peak.

A metrics action can return them:

```php
return $this->asJson(Yii::$app->getWorkerStats());
```

The bridge application does not know whether its server reuses it. When a server creates one application per request,
these statistics describe a worker that handled one request; the runtime described below tells both cases apart.

### Runtime description

`runtime\RuntimeInterface` describes the server that runs the application: `getName()`, `getVersion()`, `isWorker()`,
`getWorkerStats()` and `getDetails()`, with sections and tables that only that server knows. The runners of
`yii2-extensions/franken-php`, `yii2-extensions/road-runner` and `yii2-extensions/rapira` register their implementation
as the `runtime` application component. The Runtime panel of
[`yii2-extensions/debug`](https://github.com/yii2-extensions/debug) reads it there, without further configuration.

For a worker loop of your own, extend `runtime\AbstractRuntime`, which supplies the statistics, and register an instance
before the first request:

```php
use yii2\extensions\psrbridge\runtime\AbstractRuntime;

final class SocketRuntime extends AbstractRuntime
{
    public function getName(): string
    {
        return 'Socket server';
    }

    public function getVersion(): string|null
    {
        return null;
    }
}

new SocketRuntime($app)->register();
```

Override `isWorker()` when the server can also create one application per request, and `getDetails()` to add data. The
debugger calls `getDetails()` once per captured request and stores what it returns: leave out credentials and data of
other requests, and give calls to the server a short timeout. A component that the application configures under the ID
`runtime` replaces the description.

To show the logo of the server in the header of the debugger, also implement `runtime\RuntimeLogoInterface`. Its
`getLogo()` returns an SVG document in UTF-8 of at most 16 KiB, legible at about 20 pixels on light and dark
backgrounds:

```php
use yii2\extensions\psrbridge\runtime\{AbstractRuntime, RuntimeLogoInterface};

final class SocketRuntime extends AbstractRuntime implements RuntimeLogoInterface
{
    public function getLogo(): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/></svg>';
    }

    // getName() and getVersion() as above
}
```

A runtime without that interface gets a generic server icon.

## RBAC with several workers

`yii\rbac\DbManager` can serve stale roles and permissions from its cache when several workers read and change RBAC data
at the same time. Use the bridge manager, which keeps the same tables and API:

```php
$config['components']['authManager'] = [
    'class' => \yii2\extensions\psrbridge\rbac\DbManager::class,
    'cache' => 'cache',
];
```

Every cache key carries a version that changes on each invalidation, so data read before a change is never served after
it. Inside a database transaction the manager reads the shared cache and stores nothing in it, because the transaction
may see older data than other workers; a change made inside a transaction reaches the cache when it commits. A change
throws `RuntimeException` when the cache does not store the new version.

- Use this class in every worker, with one cache they all share. A worker that changes RBAC data through
  `yii\rbac\DbManager`, or a cache local to each process, leaves the others with earlier data.
- Commit through Yii's `Transaction`. A commit made on the PDO object directly raises no event, so the manager cannot
  invalidate the cache after it.
- Give the cache component a `defaultDuration`: entries of earlier versions that could not be deleted expire with it.

The bridge creates every `yii\rbac\ManagerInterface` component again for each request, whatever its class and whether or
not `persistentComponents` lists it: one that outlived the request would answer from roles and permissions that another
worker has changed since, and from what the previous visitor left in it. Creating it takes a few microseconds. The cost
is in reading the roles, permissions, rules and their hierarchy, which the bridge manager keeps in the worker, reads
again only when the version changes, and copies for each request.

The bridge cannot create again an instance the application built itself, such as an object in the config: define the
component with a class, a configuration array or a closure. A container singleton that returns the manager keeps the one
of the request that first resolved it, so list its ID in `requestScopedSingletons`.

## Request bodies

Configure a parser for the payloads the application accepts:

```php
$config['components']['request']['parsers']['application/json'] = \yii\web\JsonParser::class;
```

When the PSR request's parsed body is `null`, binding it selects an exact Content-Type parser (ignoring parameters after
`;`) or the `*` fallback. Parsers receive the full raw body as a string. Existing non-`null` parsed bodies, including
`[]`, are preserved. Scalar parser results are discarded; body parameters remain an array or object. When a parser
rejects the body, for example `JsonParser` on malformed JSON, the request stays bound so the error response and the log
entry are built from it; do not rely on its parsed body in an error handler.

`ServerRequest::fromGlobals()` imports CGI `CONTENT_TYPE` and `CONTENT_LENGTH` as headers. It preserves nonempty
`$_POST` and native POST form bodies, while leaving unparsed bodies such as JSON as `null` for the configured parser.
Without a configured parser, urlencoded bodies are parsed for PUT, PATCH and DELETE as well. See the
[JSON example](examples.md#json-from-sapi). Avoid automatic multipart parsing in workers without enforced body/upload
size limits; PSR uploaded files already carry upload data.

For exact signatures and exceptions, consult the
[generated API](https://yii2-framework.github.io/docs/extensions/psr-bridge/reference/). Continue with
[worker and file examples](examples.md) and [migration checks](migration.md).

[Back to documentation](../README.md#documentation)
