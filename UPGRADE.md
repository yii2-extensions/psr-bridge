# Upgrade Guide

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
