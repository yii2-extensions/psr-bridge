# Practical examples

These recipes extend the [README entry script](../README.md#quick-start) and the application's existing Yii
configuration. Keep application authorization, verb filters, and input validation in place.

## Custom worker lifecycle

Construct the bridge application once outside the worker loop. This function handles one request using the runtime's
emission callback:

```php
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use yii2\extensions\psrbridge\http\Application;

/**
 * @param callable(ResponseInterface): void $emit
 */
function serve(Application $app, ServerRequestInterface $request, callable $emit): void
{
    $response = $app->handle($request);
    $emitted = false;

    try {
        $emit($response);
        $emitted = true;
    } finally {
        $app->finalize($emitted);
    }
}
```

Successful finalization triggers `EVENT_AFTER_SEND` and marks the Yii response sent, then restores event handlers and
optionally flushes the logger. On emission failure, `finalize(false)` skips after-send and still performs cleanup. Keep
finalization outside the emitter's catch path: an after-send exception must not cause a second finalize call or be
misreported as an emission failure.

`handle()` prepares the response and triggers before-send/after-prepare; it does not emit bytes or trigger after-send.
Do not call `run()` or `Response::send()` in this worker cycle. A `clean()` result of `true` tells the runtime to
recycle the worker: memory usage reached 90% of the configured limit, or a cleanup step (the stream close, the
transaction rollback, a resetter, event cleanup or the logger flush) failed in an earlier `finalize()` call. An
exception from an after-send handler alone does not change the result.

One application handles one request at a time. `handle()` throws `InvalidCallException` when called while another
`handle()` call is still running on it, for example from a Fiber. When `handle()` starts before the previous response
was finalized, it logs a warning and finalizes that response as a failed emission first.

`Yii::$app->end()` works in this cycle, including the call core Pjax makes for a Pjax request. It triggers
`EVENT_AFTER_REQUEST` when the request has not reached it, writes nothing and does not exit; `handle()` returns the
response passed to `end()`, or the `response` component. The exit status has no effect. A thrown `ExitException` ends
the request the same way. In an after-send handler, `end()` skips the remaining handlers; in a before-send or
after-prepare handler, it makes `handle()` throw `ExitException`, because the response is already being converted.

## JSON from SAPI

Configure the JSON parser before creating and handling the request:

```php
$config['components']['request']['parsers']['application/json'] = \yii\web\JsonParser::class;

// Construct $app with $config and $creator with the factories shown in configuration.
$request = $creator->createFromGlobals();
$response = $app->handle($request);
```

The creator carries `CONTENT_TYPE` into the PSR headers and leaves unparsed JSON as `null`, enabling the configured
parser without a manual adjustment. A worker's existing non-`null` parsed body is preserved. Use the
emission/finalization block from the README afterward.

## Uploads

Use `yii2\extensions\psrbridge\http\UploadedFile` with the application's existing model validator:

```php
use yii2\extensions\psrbridge\http\UploadedFile;

$model->avatar = UploadedFile::getInstance($model, 'avatar');

if ($model->validate() && $model->avatar !== null) {
    $path = Yii::getAlias('@runtime/uploads/') . Yii::$app->security->generateRandomString() . '.png';

    if (!$model->avatar->saveAs($path)) {
        throw new RuntimeException('Unable to store the validated upload.');
    }
}
```

This fragment assumes the model requires and verifies PNG content and the target directory exists. Choose the extension
from the validated content policy; do not trust the client filename or MIME type. Store private uploads outside the web
root. `fullPath` holds the path PHP reports in `full_path`, for example for each file of a directory upload, when the
request was built with `ServerRequestCreator::createFromGlobals()`; it is `null` for PSR-7 uploaded files from another
source, such as RoadRunner. Failed PSR uploads retain their PHP error code without opening their stream. Successful
conversion detaches the PSR stream resource for Yii's upload handling; do not read that PSR upload afterward.

## Downloads and ranges

In an existing controller action, return the bridge response from `sendFile()` or `sendStreamAsFile()`:

```php
return Yii::$app->response->sendFile($authorizedAbsolutePath, 'report.pdf');
```

Emit the returned PSR response before finalization or temporary-file cleanup: `Application::finalize()` closes the file
stream whether emission succeeded or not. Ranged bodies use a bounded, read-only `RangeStream`; its offsets are relative
to the selected range, `detach()` returns `null`, and metadata omits the underlying URI. Read through that stream
instead of reopening its source. Avoid casting large bodies to strings: `getContents()` and a cast still allocate the
returned content even though transport uses chunked reads.

`SapiEmitter` reads at most its positive buffer length per chunk (8192 bytes by default). For HEAD, pass `false` as its
second argument; it sees a response rather than the originating request. It also suppresses bodies for its listed
no-body status codes. Any output before emission can cause `HeadersAlreadySentException` or
`OutputAlreadySentException`.

## Low-level conversion

The bridge `Request` and `UploadedFile` read only an attached PSR-7 request. Outside `Application::handle()`, which
attaches it for you, call `Request::setPsr7Request()` first: until then `getPsr7Request()`, the request data getters
(method, URL, headers, cookies, query and body parameters, server parameters, uploaded files), `resolve()`,
`validateCsrfToken()` and the `UploadedFile::getInstance*()` lookups throw `yii\base\InvalidConfigException`. None of
them falls back to `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES` or `php://input`; build the request with
`ServerRequestCreator::createFromGlobals()` when the data comes from PHP globals. `Response::getPsr7Response()` performs
pre-send conversion and needs configured response/stream factories. For a standalone response outside `Application`,
call `completeSend()` after successful emission. For an application-managed response, call `Application::finalize()` so
worker cleanup runs as well.

[Back to documentation](../README.md#documentation)
