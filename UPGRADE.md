# Upgrade Guide

## 0.6.0

- `yii2\extensions\psrbridge\http\Request` reads only the PSR-7 request attached with `setPsr7Request()`, which
  `Application::handle()` does for every request. Without one it no longer behaves as `yii\web\Request`:
  `getBodyParams()`, `getContentType()`, `getCookies()`, `getHeaders()`, `getIsSecureConnection()`, `getMethod()`,
  `getParsedBody()`, `getQueryParams()`, `getQueryString()`, `getRawBody()`, `getRemoteHost()`, `getRemoteIP()`,
  `getScriptUrl()` (unless `scriptUrl` is configured), `getServerName()`, `getServerParams()`, `getServerPort()`,
  `getUploadedFiles()`, `getUrl()`, `resolve()` and `validateCsrfToken()`, and every getter built on them, throw
  `yii\base\InvalidConfigException` instead of reading `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE` or `php://input`. Code
  that reads the bridge request outside `handle()`, such as a test that builds the component directly, must attach a
  request first; under PHP-FPM use the [README entry script](README.md#quick-start), which builds it with
  `ServerRequestCreator::createFromGlobals()`.
- `yii2\extensions\psrbridge\http\UploadedFile` no longer reads `$_FILES`: `getInstance()`, `getInstanceByName()`,
  `getInstances()` and `getInstancesByName()` throw `yii\base\InvalidConfigException` until a PSR-7 request is attached.
  `fullPath` is kept: `UploadedFileCreator` now reads `full_path` from the file specification and carries it in a
  `creator\FullPathUploadedFile`, so it is also filled in the FrankenPHP worker and PHP-FPM paths, where it used to be
  `null`. It stays `null` for a PSR-7 uploaded file built by another library, and under RoadRunner, whose worker does
  not receive a full path. Code that compares the class of the uploaded files returned by `createFromGlobals()` must
  expect the wrapper.
- `Request::setRawBody()` and `Request::setBodyParams()` called before a request is attached no longer define what the
  body getters return; attach a PSR-7 request that carries the body, then override it with `setBodyParams()`.
- The `exception\Message` cases shared by `RangeStream` and `ContentStream` are renamed, with the same text:
  `RANGE_STREAM_READ_LENGTH_INVALID` to `STREAM_READ_LENGTH_INVALID`, `RANGE_STREAM_SEEK_MODE_INVALID` to
  `STREAM_SEEK_MODE_INVALID`, and `RANGE_STREAM_UNAVAILABLE` to `STREAM_UNAVAILABLE`.
- `Request::setPsr7Request()` keeps the request attached, with its body unparsed, when a body parser throws. The
  exception still propagates; code that relied on the request staying unattached after the failure must not.
- The response reads the cookie validation settings from the `request` component when it is converted, as
  `yii\web\Response` does, so the copies are removed: `Response::$cookieValidationKey`,
  `Response::$enableCookieValidation`, `Application::$syncCookieValidation` and the hook
  `Application::syncCookieValidationState()`. Remove them from the configuration and from subclasses, and configure
  `cookieValidationKey` and `enableCookieValidation` only on the `request` component. A response can no longer sign with
  settings that differ from the request's; to send unsigned cookies, set `enableCookieValidation` to `false` on the
  request. An application that kept request validation enabled without a key and set `syncCookieValidation` to `false`
  now fails with `yii\base\InvalidConfigException` when a response is converted: configure the key, or disable
  validation on the request. `ResponseAdapter::toPsr7()` now takes both settings as arguments, and a response returned
  by an action is signed with the request's settings in every case.
- `Application::$gcInterval` defaults to `10`, so `clean()` no longer collects reference cycles after every request. An
  unreachable object in a reference cycle can stay alive for up to ten more requests: its destructor runs later, and a
  connection, lock or file handle it holds stays open until then. `clean()` still collects sooner when allocated memory
  grew by 8 MiB since the last collection or reached the recycle threshold. Set `gcInterval` to `1` for the previous
  behavior.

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
