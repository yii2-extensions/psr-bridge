---
name: yii2-psr-bridge-worker
description: Integrate yii2-extensions/psr-bridge in a Yii application or worker, including PSR-7 request binding, lazy session isolation, uploads, streaming responses, and post-emission finalization. Not for configuring the FrankenPHP or RoadRunner server itself, Yii applications served without the bridge, or changes to the bridge's own source.
license: BSD-3-Clause
metadata:
    guide: https://yii2-framework.github.io/docs/extensions/psr-bridge/
---

# Integrate the Yii PSR bridge

Use `yii2\extensions\psrbridge` and match the installed revision. The bridge requires PHP 8.4+ and Yii
`~2.0.56 || ^22.0@dev`; the selected framework may require a newer PHP version. Preserve Composer advisory blocking and
audit the resolved dependencies. Verify the installed bridge's finalization and session-isolation contracts before
applying the lifecycle guidance below.

## Consult the relevant contracts

In a root package checkout, use `composer show --self --format=json` for metadata. For installed dependencies, resolve
the real path and read the configured vendor directory's `composer/installed.php` (`versions[<package>]`):
`install_path`, `pretty_version` and Composer's selected `reference`. Do not blindly prefer `source.reference` over
`dist.reference`. For any live package checkout, including a symlinked path install, inspect its current `HEAD` and
files even when clean; report metadata mismatches and let the actual files govern. Uncommitted changes have no matching
SHA. Otherwise use the selected reference or a verified matching tag only after establishing its source provenance.
Compare `composer.lock`; it may differ from the inspected installation. Identify a lock-only state when no package files
are installed, and resolve dependencies separately. Use hosted pages, catalogs or snapshots only when their source
revision matches.

Prefer matching task-supplied Markdown or checkout `docs/` and `UPGRADE.md`. Otherwise read these published pages after
checking their revision, or the corresponding files at the resolved reference in
<https://github.com/yii2-extensions/psr-bridge>. If guides are unavailable or offline, inspect local source/PHPDoc and
the changelog, and report the documentation gap.

- Factories, session/cookie configuration, parsing, and worker state:
  <https://yii2-framework.github.io/docs/extensions/psr-bridge/configuration/index.md>.
- Emission/finalization, JSON from SAPI, uploads, and downloads:
  <https://yii2-framework.github.io/docs/extensions/psr-bridge/examples/index.md>.
- Consumer migration routing: <https://yii2-framework.github.io/docs/extensions/psr-bridge/migration/index.md>.

For an exact signature, exception, or return type, inspect the relevant type and its PHPDoc in the resolved package
files. Read only the needed pages; use the index at <https://yii2-framework.github.io/docs/llms.txt> when the relevant
page is unknown. Do not substitute another PSR bridge's API or copy a full API catalog into context.

## Bind requests and preserve isolation

`http\Application` supplies bridge core components. Register PSR response and stream factories in its container
configuration and supply a PSR-7/PSR-17 implementation. The bridge `Request` and `UploadedFile` read only the PSR-7
request that `handle()` attaches: before one is attached their request data getters and lookups throw
`InvalidConfigException`, and they never read `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES` or `php://input`. A
runtime can create requests or use `creator\ServerRequest::fromGlobals()`, including under PHP-FPM.

Reuse the application across requests, not request-sensitive component instances. `persistentComponents` defaults to
`db` and `cache` and supports wildcard patterns. Keep request, response, error handler, session, and user out. Request
preparation always clears upload state.

`finalize()` rolls back a transaction left open on a persistent database connection and then runs the `resetters`
callables, each receiving the application; use them for worker-lifetime state the bridge cannot know. List in
`requestScopedSingletons` the `container.singletons` IDs that capture a request-scoped component such as `user`, so each
request builds its own instance. After `finalize()`, call `clean()` and stop the worker when it returns `true`: memory
reached 90% of the limit or a cleanup step failed.

Use `di\LazyService::ghost(...)` when the application controls a public constructor. The callback supplies arguments to
initialize the same object. Use `di\LazyService::proxy(...)` when a factory builds a separate, compatible non-lazy
instance. Both need a concrete user-defined class with stored instance state and no internal ancestor. Keep ordinary
definitions when every caller needs the service or expects setup errors during lookup. List lazy singletons that use
visitor data in `requestScopedSingletons`, avoid capturing request objects in the definition and read their state only
after request attachment.

The bridge never opens the session itself; the application does when it first uses it. On every request the bridge
closes an active session, empties `$_SESSION` and applies the current validated cookie ID, or clears it for missing or
invalid input. Keep this path when overriding lifecycle hooks. A lazily opened session still belongs to the current
request.

Preserve request cookie validation and configure its secret key; the response signs its cookies with the request's
settings, read when it is converted. Disable native PHP session cookie emission before opening sessions. Syntax checks
reject malformed IDs; `useStrictMode` handles well-formed unknown IDs through the chosen session handler. Lazy sessions
can serve browser applications; do not disable CSRF or cookie validation for them.

For JSON, configure a Yii parser. Parsing happens only when the PSR parsed body is `null`; a non-`null` parsed body,
including `[]`, is kept as supplied. `ServerRequest::fromGlobals()` leaves it `null` for a non-form request with an
empty `$_POST` and supplies `[]` for a form `POST`. Keep a body the runtime already parsed. Call `withParsedBody(null)`
before binding only when the runtime supplied a non-`null` placeholder instead of parsed JSON and the body stream can
still be read from the start. Scalar parser results are discarded. Parsers read the full body; enforce deployment limits
before accepting large payloads.

## Complete response delivery

The cycle is `handle(request)` -> runtime emission -> `finalize(success)`. `handle()` returns a prepared PSR response
before after-send. Run finalization exactly once after the emission attempt, passing `false` if emission throws. Set a
success flag only after emission returns and call finalize in `finally`; let finalization errors propagate without a
second call. A plain PSR-15 host must arrange this extra lifecycle step. Do not mix `run()` or Yii `Response::send()`
into the cycle. `Yii::$app->end()`, which core Pjax calls, and a thrown `ExitException` end the request without output
or exit: `handle()` returns the response `end()` selected, or the `response` component, and ignores the exit status.
Only `end()` in a before-send or after-prepare handler makes `handle()` throw `ExitException`. A `handle()` call nested
in another one throws `InvalidCallException`; a `handle()` call before the previous `finalize()` logs a warning and
finalizes that cycle as a failed emission.

Keep file streams alive through emission; `finalize()` closes them. `RangeStream` exposes relative, bounded reads, hides
its source URI, and returns `null` from `detach()`. `SapiEmitter` takes a positive `int` buffer length, defaulting to
8192; `null` raises `TypeError` and a value below 1 throws `InvalidArgumentException`. Pass `false` as its body argument
for HEAD. Avoid whole-body casts for large downloads.

Use bridge `http\UploadedFile` for model uploads, validate content before saving, and choose server-controlled storage
names/paths. Successful conversion can detach the PSR upload stream; do not consume it twice.

## Intended behavior

These look like bugs and are package contracts; do not "fix" them in package or application code:

- With cookie validation enabled, the session ID comes only from a session cookie signed with the request's
  `cookieValidationKey`. An unsigned cookie (such as one PHP emitted natively), a tampered one or an ID outside
  `[A-Za-z0-9,-]{1,256}` is not adopted: once the session is opened, it gets a new ID and the bridge sends the session
  cookie signed through the Yii response. A request that never opens the session starts none and sends no session
  cookie. An empty `cookieValidationKey` with validation enabled throws `InvalidConfigException`.
- `handle()` renders an action exception through the error handler and returns its response (for example `500`) instead
  of throwing. `finalize()` also removes every class-level `Event::on()` handler and every handler attached to the
  application or to a persistent component after it was created, fired or not; persistent components keep the handlers
  of their configuration, behaviors and `init()`. Register handlers in configuration or bootstrap, not once before the
  worker loop.
- A component registered with `Yii::$app->set()` while a request is handled is removed before the next request, and
  `language`, `sourceLanguage` and the time zone return to their worker values. Components registered before the first
  request, defined in the config, or matching a `persistentComponents` entry are kept; register worker-lifetime
  components in one of those three ways. An RBAC manager is the exception: only its definition is kept, and each request
  creates its own instance. That needs a definition the bridge can build again (a class, a configuration array or a
  closure): an instance the application built itself is reused, and so is one returned by a container singleton unless
  `requestScopedSingletons` lists its ID.
- A `_method` body value or `X-Http-Method-Override` header naming `GET`, `HEAD` or `OPTIONS` is ignored, and
  `getBodyParams()` omits a non-`null` `_method` entry from array bodies; object bodies are returned unchanged. With
  `validateCsrfHeaderOnly`, the CSRF header requirement follows the transport method, so a `POST` overridden to `PUT`
  still needs the header.
- A file input submitted without a file yields an `UploadedFile` with `UPLOAD_ERR_NO_FILE` and an empty `tempName`, not
  `null`; check `error` or `hasError`.
- `SapiEmitter` throws `OutputAlreadySentException` when an output buffer already holds content and never emits a body
  for `100` to `103`, `204`, `205` or `304` responses.

`http\ServerExitCode` holds the worker loop exit codes the FrankenPHP and RoadRunner runners return,
`emitter\ContentRange` and `emitter\ContentRangeUnit` parse `Content-Range` header values, and `exception\Message` only
holds error message text; read them only when a task uses them directly.

## Verify the integration

Test the application's required paths: successive visitors, missing/tampered/malformed cookies, lazy session access, an
upload followed by no upload, and emission success/failure. Confirm after-send follows successful emission and does not
run on failure. Check partial-download bytes and HEAD suppression when relevant. Run applicable package and application
checks and report unavailable runtime tests. Skill discovery, activation, documentation reading, and functional success
are separate evidence.
