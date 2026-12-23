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

// Construct $app with $config, and import the classes the README entry script uses.
$request = ServerRequest::fromGlobals(new StreamFactory(), new UploadedFileFactory());
$response = $app->handle($request);
```

The request carries `CONTENT_TYPE` in its headers and leaves unparsed JSON as `null`, enabling the configured parser
without a manual adjustment. A worker's existing non-`null` parsed body is preserved. Use the emission/finalization
block from the README afterward.

## Uploads

Use `yii2\extensions\psrbridge\http\UploadedFile` with the application's existing model validator:

```php
use yii2\extensions\psrbridge\http\UploadedFile;

$model->avatar = UploadedFile::getInstance($model, 'avatar');

if ($model->validate() && $model->avatar !== null) {
    $path = Yii::getAlias('@runtime/uploads/') . Yii::$app->security->generateRandomString() . '.png';

    if (!$model->avatar->saveAs($path)) {
        throw new RuntimeException(
            'Unable to store the validated upload.',
        );
    }
}
```

This fragment assumes the model requires and verifies PNG content and the target directory exists. Choose the extension
from the validated content policy; do not trust the client filename or MIME type. Store private uploads outside the web
root. `fullPath` holds PHP's `full_path` when the request was created with `ServerRequest::fromGlobals()`; otherwise it
is `null`. Failed PSR uploads retain their PHP error code without opening their stream. Successful conversion detaches
the PSR stream resource for Yii's upload handling; do not read that PSR upload afterward.

### Directory uploads

A browser sends the path of each file inside a selected directory, and PHP reports it in `full_path`. The bridge copies
it to `fullPath`, so the application can rebuild the tree. Let the visitor pick a directory:

```php
echo $form->field($model, 'files[]')->fileInput(['multiple' => true, 'webkitdirectory' => true]);
```

The path comes from the client, like the filename. Accept only plain relative segments before using it:

```php
function relativeUploadPath(string $fullPath): string|null
{
    $segments = explode('/', $fullPath);

    foreach ($segments as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..' || strpbrk($segment, "\\\0:") !== false) {
            return null;
        }
    }

    return implode('/', $segments);
}
```

It returns `photos/2026/beach.jpg` unchanged and `null` for `../etc/passwd`, `/etc/passwd`, `a//b` or `C:\x`. Store each
file under a directory the application chose:

```php
use yii\helpers\FileHelper;
use yii2\extensions\psrbridge\http\UploadedFile;

$model->files = UploadedFile::getInstances($model, 'files');

if ($model->validate()) {
    $base = Yii::getAlias('@runtime/uploads/') . Yii::$app->security->generateRandomString();

    foreach ($model->files as $file) {
        // without a path, as for a file picked on its own, the file goes to the base directory.
        $relative = relativeUploadPath($file->fullPath ?? $file->name);

        if ($relative === null) {
            throw new \yii\web\BadRequestHttpException(
                'Invalid upload path.',
            );
        }

        $target = "{$base}/{$relative}";

        FileHelper::createDirectory(dirname($target));

        if (!$file->saveAs($target)) {
            throw new RuntimeException(
                'Unable to store the validated upload.',
            );
        }
    }
}
```

`fullPath` is `null` when the runtime builds its own PSR-7 request, as RoadRunner does: PSR-7 has no accessor for it. A
worker or a test that knows the path can carry it by wrapping the PSR-7 file before attaching the request:

```php
use yii2\extensions\psrbridge\creator\FullPathUploadedFile;

$request = $request->withUploadedFiles(
    ['UploadForm' => ['files' => [new FullPathUploadedFile($psrFile, 'photos/2026/beach.jpg')]]],
);
```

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

The bridge `Request` and `UploadedFile` read only an attached PSR-7 request and throw `yii\base\InvalidConfigException`
without one. Outside `Application::handle()`, call `Request::setPsr7Request()` first; create the request with
`ServerRequest::fromGlobals()` when the data comes from PHP globals. `Response::getPsr7Response()` performs pre-send
conversion and needs configured response/stream factories and the bridge `Request` as the `request` component. For a
response converted outside `Application::handle()`, call `completeSend()` after successful emission. For an
application-managed response, call `Application::finalize()` so worker cleanup runs as well.

## Tips for workers

- **Leave the session alone on routes that do not need it.** The bridge opens no session by itself, so an API request
  that never touches `Yii::$app->session` or `Yii::$app->user` gets no session cookie and no session read. A layout or a
  bootstrap component that reads a flash message opens one for every request.
- **Keep `urlManager` across requests.** Add it to `persistentComponents` and its rules are compiled once per worker;
  the bridge restores its request-dependent state before each request. See
  [Worker state](configuration.md#worker-state).
- **List singletons that hold request data.** A container singleton that received the request, the user or the response
  keeps the ones of the request that first resolved it. Add its ID to `requestScopedSingletons`.
- **Use the container through PSR-11.** `Yii::$container` implements `Psr\Container\ContainerInterface`, so a PSR-11
  library can receive it as is. Register the classes such a library looks up with `has()`; see
  [Container](configuration.md#container).
- **Change a parsed body on the PSR-7 request.** `Application::handle()` attaches the request and discards a value set
  with `Request::setBodyParams()` before it. Pass `$request->withParsedBody($data)` to `handle()`.
- **Use `rbac\DbManager` when RBAC data changes at runtime.** With Yii's manager, workers that read and change roles at
  the same time can keep serving removed roles from the cache. See
  [RBAC with several workers](configuration.md#rbac-with-several-workers).
- **Recycle the worker when `clean()` returns `true`.** It reports memory near the limit or a failed cleanup step; a
  worker that keeps serving after it carries that state into the next request.
- **Set `gcInterval` to `1` only when a destructor must run right after each request.** The default of `10` collects
  reference cycles on every tenth request, which saves that work on the other nine.

[Back to documentation](../README.md#documentation)
