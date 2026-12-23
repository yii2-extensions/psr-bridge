# Upgrade Guide

## 0.6.0

- `http\Request` reads only the PSR-7 request attached with `setPsr7Request()`, which `Application::handle()` does for
  every request. Without one, its getters, `resolve()` and `validateCsrfToken()` throw `yii\base\InvalidConfigException`
  instead of reading PHP globals. Attach a request before using the component outside `handle()`, for example in tests.
- `http\UploadedFile` no longer reads `$_FILES`: the `getInstance*()` lookups throw `yii\base\InvalidConfigException`
  until a PSR-7 request is attached. `createFromGlobals()` wraps a file that has a `full_path` in
  `creator\FullPathUploadedFile`; do not compare the class of the files it returns.
- `Request::setRawBody()` has no effect: put the body in the PSR-7 request before attaching it. Call
  `Request::setBodyParams()` after the request is attached; a value set before is discarded.
- `Request::setPsr7Request()` keeps the request attached when a body parser throws. The exception still propagates.
- `Response::$cookieValidationKey`, `Response::$enableCookieValidation`, `Application::$syncCookieValidation` and
  `Application::syncCookieValidationState()` are removed: the response signs cookies with the settings of the `request`
  component. Remove them from the configuration and from subclasses, and configure both settings on `request` only.
  `ResponseAdapter::toPsr7()` takes both settings as arguments.
- `Application::$useSession` and the hooks `openSessionFromRequestCookies()` and `finalizeSessionState()` are removed:
  the bridge no longer opens the session before bootstrap, it starts when the application first uses it. Remove the key
  from the configuration and the overrides from subclasses. Code that reads `$_SESSION` or `session_id()` directly must
  call `Yii::$app->session->open()` first.
- `Application::$gcInterval` defaults to `10`: `clean()` collects reference cycles on every tenth request, so the
  destructor of an object in a cycle can run up to ten requests later. Set it to `1` for the previous behavior.
- `creator\ServerRequestCreator` is removed. Call
  `creator\ServerRequest::fromGlobals($streamFactory, $uploadedFileFactory)`, and upgrade `yii2-extensions/franken-php`
  together with the bridge.
- The request created from PHP globals is always a `creator\ServerRequest`; a `ServerRequestFactoryInterface` definition
  in the container is no longer used. To use another PSR-7 implementation, create the request with it and pass it to
  `Application::handle()`.
- A request target that starts with a slash is always a path: `//host/path` no longer gives the URI and the `Host`
  header a host. Do not rely on it to route a request.
- Three `exception\Message` cases are renamed, with the same text: `RANGE_STREAM_READ_LENGTH_INVALID` to
  `STREAM_READ_LENGTH_INVALID`, `RANGE_STREAM_SEEK_MODE_INVALID` to `STREAM_SEEK_MODE_INVALID`, and
  `RANGE_STREAM_UNAVAILABLE` to `STREAM_UNAVAILABLE`.
- Creating the application replaces Yii's container in `Yii::$container` with `di\Container`, a final subclass that
  holds the same entries. Read `Yii::$container` instead of keeping a reference taken before, or set `replaceContainer`
  to `false` to keep Yii's container.
- The new container evaluates a constructor default such as `new NullLogger()` for each object, where Yii shares one
  between all of them. Pass the object in the definition to share it.
- When such a parameter is typed with a class, the new container uses the default if the class is not registered and
  cannot be created, and throws the error of a registered entry that fails. Yii throws a `TypeError` in both cases.
- The new container raises `TypeError` for an ID that is not a string, including `Instance::of(null)`, and for `null` as
  the `$params` or `$config` of `get()`. Pass a string and arrays.
- A registered factory that names a missing method or function raises PHP's `Error` when the entry is requested, where
  Yii raises a `TypeError`.

## 0.5.0

- `clean()` can return `true` below the memory threshold: it does so after a cleanup step fails in `finalize()` (the
  stream close, the transaction rollback, a resetter, event cleanup or the logger flush). A custom runner must stop the
  worker whenever `clean()` returns `true`, not only to free memory.
- `finalize()` rolls back a transaction left open on a loaded persistent `yii\db\Connection` component and logs an
  error. Commit inside the request that began the transaction; a transaction can no longer span two requests.
- `handle()` throws `yii\base\InvalidCallException` when called while another `handle()` call is running on the same
  application, for example from a Fiber or from code that runs inside the request. Use one application per concurrent
  request.
- `handle()` called before the previous response was finalized logs a warning and finalizes that response as a failed
  emission first: cleanup runs, after-send handlers do not. Call `finalize()` after every emission.
- `finalize()` no longer detaches the handlers of events fired on objects other than the application and its persistent
  components, such as a container singleton or a model kept by the worker. Detach them in a `resetters` callable when
  they must not outlive the request.
- The `resetUploadedFiles` property is removed; it had no effect since 0.4.0. Remove the key from the application
  config: while it is there, every request is answered with a `500` for `yii\base\UnknownPropertyException`.

## 0.4.0

- Upgrade PHP to 8.3 or later and Yii to `~2.0.55 || ^22.0@dev`.
- `handle()` no longer completes after-send. Call `$app->finalize($emitted)` once after emitting each response, passing
  `false` when emission fails, and let finalization exceptions propagate.
- The session ID from the validated request cookie is applied on every request, whatever `useSession` is. Remove
  raw-cookie `session_id()` workarounds and code that opens the session before checking `user`; keep cookie validation
  with a secret key and disable native session cookies, as shown in
  [configuration](docs/configuration.md#browser-cookies-and-lazy-sessions).
- Subclasses that override `openSessionFromRequestCookies()` must account for the new
  `syncSessionIdFromRequestCookies()` hook, which runs first; preserve its parent lifecycle when overriding it.
- Declare worker-lifetime event listeners in the persistent component `on eventName` configuration.
- `resetUploadedFiles=false` no longer keeps uploads from the previous request, and scalar body parser results are
  discarded; remove code that relies on either.
- `SapiEmitter` no longer applies `Content-Range` offsets; direct callers must pass a body already bounded to the
  declared range.
- `new SapiEmitter(null)` raises `TypeError`. Remove the argument to use `8192`-byte chunks, or pass a positive integer,
  including in DI definitions.

## 0.2.0

- Rename `yii2\extensions\psrbridge\http\StatelessApplication` to `yii2\extensions\psrbridge\http\Application` in
  imports, type hints, PHPDoc and instantiations; no alias is provided.
- Rename an overridden `reset()` to `prepareForRequest()` with the same signature, and update its calls.
- Remove `workerMode` from the `request` component configuration.
