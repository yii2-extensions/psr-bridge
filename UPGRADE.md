# Upgrade Guide

Each release lists first what every application has to do, then the cases that apply only to some applications. When
upgrading across several releases, apply them in order, oldest first.

## 0.7.0

### Every application (0.7.0)

1. Upgrade PHP to `8.4` or later for Composer, CLI commands, web requests and workers before updating the bridge.

## 0.6.0

### Every application (0.6.0)

1. Update the bridge, together with the runner when the application uses one, and Yii to `2.0.56` or later:

   ```bash
   # with RoadRunner
   composer require yii2-extensions/psr-bridge:^0.6 yii2-extensions/road-runner:^0.6 yiisoft/yii2:~2.0.56
   # with FrankenPHP
   composer require yii2-extensions/psr-bridge:^0.6 yii2-extensions/franken-php:^0.6 yiisoft/yii2:~2.0.56
   # without a runner, as under PHP-FPM
   composer require yii2-extensions/psr-bridge:^0.6 yiisoft/yii2:~2.0.56
   ```

   An application on Yii 22 replaces `yiisoft/yii2:~2.0.56` with `yiisoft/yii2:^22.0@dev`.

   The FrankenPHP runner `0.5` does not start with the bridge `0.6`.

2. Remove these keys from the application config. They no longer exist and raise `yii\base\UnknownPropertyException` on
   every request: the first two as a `500` response, the two on `response` as an exception thrown by
   `Application::handle()`.

   ```php
   unset(
       $config['useSession'],
       $config['syncCookieValidation'],
       $config['components']['response']['cookieValidationKey'],
       $config['components']['response']['enableCookieValidation'],
   );
   ```

   Keep `cookieValidationKey` and `enableCookieValidation` on the `request` component; the response signs cookies with
   them. The session opens when the application first uses it.

### Only if the application does one of these (0.6.0)

- **Uses the bridge `Request` or `UploadedFile` outside `Application::handle()`**, for example in a test or a console
  command. They read only the PSR-7 request attached with `Request::setPsr7Request()` and throw
  `yii\base\InvalidConfigException` without one; they no longer read `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE` or
  `$_FILES`. Attach a request first.
- **Reads `$_SESSION` or `session_id()` directly.** Call `Yii::$app->session->open()` first; the bridge no longer opens
  the session before bootstrap.
- **Keeps a reference to `Yii::$container` taken before the application is created.** Creating the application replaces
  it with `di\Container`. Read `Yii::$container` when it is needed, or set `replaceContainer` to `false` in the config
  to keep Yii's container.
- **Registers a `ServerRequestFactoryInterface` to choose the PSR-7 class of the request.** A request created from PHP
  globals is always a `creator\ServerRequest`. To use another class, create the request and pass it to
  `Application::handle()`.
- **Needs a destructor to run right after each request.** `Application::$gcInterval` defaults to `10`, so an object in a
  reference cycle can live for up to ten more requests. Set `gcInterval` to `1`.
- **Calls `Request::setRawBody()`.** It has no effect; put the body in the PSR-7 request before attaching it.
- **Calls `Request::setBodyParams()` before `Application::handle()`.** `Application::handle()` attaches the request, and
  attaching discards the value. Put the parsed body in the PSR-7 request passed to `Application::handle()`, with
  `withParsedBody()`.
- **Lists an RBAC manager in `persistentComponents`, or registers one before the first request.** Every
  `yii\rbac\ManagerInterface` component is now created again for each request. Remove it from the list, and move state
  that a custom manager must keep to another component. See
  [RBAC with several workers](docs/configuration.md#rbac-with-several-workers).
- **Routes on a request target such as `//host/path`.** A target that starts with a slash is always a path; it no longer
  sets the host.

### Only if the application runs its own worker loop or entry script (0.6.0)

- `creator\ServerRequestCreator` no longer exists. In a PHP-FPM entry script copied from the README, or in a custom
  runner, replace the request creation:

  ```php
  // before
  $creator = new ServerRequestCreator(new ServerRequestFactory(), new StreamFactory(), new UploadedFileFactory());
  $request = $creator->createFromGlobals();

  // after
  $request = \yii2\extensions\psrbridge\creator\ServerRequest::fromGlobals(new StreamFactory(), new UploadedFileFactory());
  ```

### Only if the application relies on details of Yii's container (0.6.0)

`di\Container` behaves as `yii\di\Container` except in these cases:

- A constructor default that creates an object, such as `$logger = new NullLogger()`, is evaluated for each object
  built. Yii shares one instance between all of them. Pass the object in the definition to share it.
- A parameter with such a default and a class type receives the default when the class is not registered and cannot be
  created, and the error of a registered entry that fails is thrown. Yii throws `TypeError` in both cases.
- An ID that is not a string, including `Instance::of(null)`, and `null` as the `$params` or `$config` of `get()` raise
  `TypeError`.
- A registered factory that names a missing method or function raises PHP's `Error` when the entry is requested. Yii
  raises `TypeError`.

### Only if the application extends or calls bridge classes (0.6.0)

- Removed from `Application`: `$useSession`, `$syncCookieValidation`, `syncCookieValidationState()`,
  `openSessionFromRequestCookies()` and `finalizeSessionState()`. Remove the overrides.
- Removed from `Response`: `$cookieValidationKey` and `$enableCookieValidation`. `ResponseAdapter::toPsr7()` takes both
  settings as arguments.
- `Request::setPsr7Request()` keeps the request attached when a body parser throws; the exception still propagates.
- `UploadedFileCreator::createFromGlobals()` wraps a file that has a `full_path` in `creator\FullPathUploadedFile`. Do
  not compare the class of the files it returns.
- Renamed cases of `exception\Message`, with the same text: `RANGE_STREAM_READ_LENGTH_INVALID` to
  `STREAM_READ_LENGTH_INVALID`, `RANGE_STREAM_SEEK_MODE_INVALID` to `STREAM_SEEK_MODE_INVALID`, and
  `RANGE_STREAM_UNAVAILABLE` to `STREAM_UNAVAILABLE`.

## 0.5.0

### Every application (0.5.0)

1. Update the bridge, together with the runner when the application uses one:

   ```bash
   # with RoadRunner
   composer require yii2-extensions/psr-bridge:^0.5 yii2-extensions/road-runner:^0.5
   # with FrankenPHP
   composer require yii2-extensions/psr-bridge:^0.5 yii2-extensions/franken-php:^0.5
   # without a runner, as under PHP-FPM
   composer require yii2-extensions/psr-bridge:^0.5
   ```

2. Remove `resetUploadedFiles` from the application config. The property no longer exists, and while the key is there
   every request is answered with a `500` for `yii\base\UnknownPropertyException`.

### Only if the application does one of these (0.5.0)

- **Leaves a database transaction open at the end of a request.** `Application::finalize()` rolls back a transaction
  left open on a loaded persistent `yii\db\Connection` component and logs an error. Commit inside the request that began
  the transaction.
- **Calls `Application::handle()` while another call is running on the same application**, for example from a Fiber or
  from code that runs inside the request. It throws `yii\base\InvalidCallException`. Use one application per concurrent
  request.
- **Attaches event handlers during a request to an object the worker keeps**, such as a container singleton or a model,
  and expects them gone on the next request. `finalize()` only detaches the handlers of the application and its
  persistent components. Detach the others in a `resetters` callable.

### Only if the application runs its own worker loop or entry script (0.5.0)

- Stop the worker whenever `Application::clean()` returns `true`. It now also does so below the memory threshold, after
  a cleanup step failed in `finalize()`: the stream close, the transaction rollback, a resetter, event cleanup or the
  logger flush.
- Call `Application::finalize()` after every emission. A `handle()` call made before the previous response was finalized
  logs a warning and finalizes that response as a failed emission: cleanup runs, after-send handlers do not.

## 0.4.0

### Every application (0.4.0)

1. Upgrade PHP to 8.3 or later and Yii to `~2.0.55 || ^22.0@dev`.

2. Update the bridge, together with the runner when the application uses one:

   ```bash
   # with RoadRunner
   composer require yii2-extensions/psr-bridge:^0.4 yii2-extensions/road-runner:^0.4
   # with FrankenPHP
   composer require yii2-extensions/psr-bridge:^0.4 yii2-extensions/franken-php:^0.4
   # without a runner, as under PHP-FPM
   composer require yii2-extensions/psr-bridge:^0.4
   ```

3. Keep cookie validation with a secret key and disable native session cookies, as shown in
   [configuration](docs/configuration.md#browser-cookies-and-lazy-sessions). The session ID now comes from the validated
   request cookie on every request.

### Only if the application does one of these (0.4.0)

- **Sets the session ID from the raw cookie with `session_id()`, or opens the session before checking `user`.** Remove
  that code; the bridge applies the session ID of the validated request cookie on every request.
- **Attaches worker-lifetime event listeners in code.** Declare them in the `on eventName` configuration of the
  persistent component instead.
- **Sets `resetUploadedFiles` to `false` to keep the uploads of the previous request.** It no longer keeps them; remove
  the code that relies on it.
- **Returns a scalar from a body parser.** Scalar parser results are discarded; return an array or an object.

### Only if the application runs its own worker loop or entry script (0.4.0)

- Call `$app->finalize($emitted)` once after emitting each response, passing `false` when emission fails, and let its
  exceptions propagate. `Application::handle()` no longer completes after-send.

### Only if the application extends or calls bridge classes (0.4.0)

- An override of `openSessionFromRequestCookies()` must account for the new `syncSessionIdFromRequestCookies()` hook,
  which runs first; call the parent when overriding it.
- `SapiEmitter` no longer applies `Content-Range` offsets. A direct caller must pass a body already bounded to the
  declared range.
- `new SapiEmitter(null)` raises `TypeError`. Remove the argument to use `8192`-byte chunks, or pass a positive integer,
  including in container definitions.

## 0.2.0

### Every application (0.2.0)

1. Rename `yii2\extensions\psrbridge\http\StatelessApplication` to `yii2\extensions\psrbridge\http\Application` in
   imports, type hints, PHPDoc and instantiations. No alias is provided.

2. Remove `workerMode` from the configuration of the `request` component.

### Only if the application extends or calls bridge classes (0.2.0)

- Rename an overridden `reset()` to `prepareForRequest()`, with the same signature, and update its calls.
