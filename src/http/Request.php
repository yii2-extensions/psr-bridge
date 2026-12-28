<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\http;

use Psr\Http\Message\{ServerRequestInterface, UploadedFileInterface};
use Throwable;
use Yii;
use yii\base\InvalidConfigException;
use yii\web\{CookieCollection, HeaderCollection, NotFoundHttpException};
use yii2\extensions\psrbridge\adapter\ServerRequestAdapter;
use yii2\extensions\psrbridge\creator\FullPathUploadedFile;
use yii2\extensions\psrbridge\exception\Message;

use function array_key_exists;
use function base64_decode;
use function explode;
use function filter_var;
use function in_array;
use function is_array;
use function is_numeric;
use function is_object;
use function is_string;
use function mb_check_encoding;
use function mb_substr;
use function str_starts_with;
use function strncasecmp;
use function strtoupper;
use function trim;

use const UPLOAD_ERR_OK;

/**
 * Reads Yii request data from an attached PSR-7 request.
 *
 * Attach a request with {@see setPsr7Request()} before reading request data. Until then, the getters this class
 * overrides throw `InvalidConfigException`; none of them reads `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES` or
 * `php://input`.
 *
 * {@see ServerRequestAdapter} PSR-7 to Yii request adapter.
 *
 * @property array<
 *   string,
 *   class-string<object>|array{class?: class-string<object>, __class?: class-string<object>, ...}|callable(): object
 * > $parsers Parser definitions keyed by Content-Type.
 */
class Request extends \yii\web\Request
{
    /**
     * @var string A secret key used for cookie validation.
     *
     * This property must be set if {@see enableCookieValidation} is `true`.
     */
    public $cookieValidationKey = '';

    /**
     * Adapter of the attached PSR-7 request; `null` until {@see setPsr7Request()} is called.
     */
    private ServerRequestAdapter|null $adapter = null;
    /**
     * @var array<mixed>|object|null Explicit body override for the attached request.
     */
    private array|object|null $bodyParams = null;
    /**
     * @var string|null Explicitly configured script URL.
     */
    private string|null $configuredScriptUrl = null;
    /**
     * @var HeaderCollection|null PSR-7 headers collection.
     */
    private HeaderCollection|null $psrHeaders = null;

    /**
     * Returns Basic credentials from the Authorization header, or from the `PHP_AUTH_USER` and `PHP_AUTH_PW` server
     * parameters of the attached request.
     *
     * Malformed Basic encoding or invalid UTF-8 yields `[null, null]`.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return array{0: string|null, 1: string|null} Username and password.
     */
    public function getAuthCredentials(): array
    {
        /**
         * Apache with php-cgi does not pass HTTP Basic authentication to PHP by default.
         * To make it work, add one of the following lines to your .htaccess file:
         *
         * SetEnvIf Authorization .+ HTTP_AUTHORIZATION=$0
         * --OR--
         * RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
         */
        $authToken = $this->getHeaders()->get('Authorization');

        if (is_string($authToken) && strncasecmp($authToken, 'basic', 5) === 0) {
            $encoded = mb_substr($authToken, 6);
            $decoded = base64_decode($encoded, true); // strict mode

            // validate decoded data
            if ($decoded === false || mb_check_encoding($decoded, 'UTF-8') === false) {
                return [null, null]; // return null for malformed credentials
            }

            $parts = explode(':', $decoded, 2);

            return [
                $parts[0] === '' ? null : $parts[0],
                $parts[1] ?? null,
            ];
        }

        $username = $this->getServerParam('PHP_AUTH_USER');
        $password = $this->getServerParam('PHP_AUTH_PW');

        if (is_string($username) || is_string($password)) {
            return [
                is_string($username) ? $username : null,
                is_string($password) ? $password : null,
            ];
        }

        return [null, null];
    }

    /**
     * Returns parsed body parameters with a non-`null` configured method override removed from array bodies.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return array<mixed>|object Body parameters; absent or discarded scalar bodies become `[]`.
     */
    public function getBodyParams(): array|object
    {
        $adapter = $this->adapter ?? $this->throwRequestNotAttached();

        if (is_array($this->bodyParams) && isset($this->bodyParams[$this->methodParam])) {
            $bodyParams = $this->bodyParams;

            unset($bodyParams[$this->methodParam]);

            return $bodyParams;
        }

        return $this->bodyParams ?? $adapter->getBodyParams($this->methodParam);
    }

    /**
     * Returns the Content-Type header of the attached request.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return string Header value, or an empty `string` when absent.
     */
    public function getContentType(): string
    {
        $contentType = $this->getHeaders()->get('Content-Type');

        return is_string($contentType) ? $contentType : '';
    }

    /**
     * Returns a read-only collection of the cookies of the attached request.
     *
     * Validated PSR cookies must contain a valid Yii signature and matching encoded cookie name.
     *
     * @throws InvalidConfigException when no PSR request has been attached, or when cookie validation is enabled
     * without a key.
     *
     * @return CookieCollection Current request cookies.
     */
    public function getCookies(): CookieCollection
    {
        $adapter = $this->adapter ?? $this->throwRequestNotAttached();
        $cookies = $adapter->getCookies($this->enableCookieValidation, $this->cookieValidationKey);

        return new CookieCollection($cookies, ['readOnly' => true]);
    }

    /**
     * Retrieves the CSRF token from the request headers.
     *
     * This method uses {@see getHeaders()} to access the header collection and retrieves the value for
     * `csrfHeader`.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return string|null CSRF token value from the request header, or `null` if not present.
     */
    public function getCsrfTokenFromHeader(): string|null
    {
        $csrfToken = $this->getHeaders()->get($this->csrfHeader);

        return is_string($csrfToken) ? $csrfToken : null;
    }

    /**
     * Returns the headers of the attached request, without the proxy headers Yii does not trust.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return HeaderCollection Collection of HTTP headers for the current request.
     */
    public function getHeaders(): HeaderCollection
    {
        if ($this->psrHeaders === null) {
            $this->psrHeaders = ($this->adapter ?? $this->throwRequestNotAttached())->getHeaders();
            $this->filterHeaders($this->psrHeaders);
        }

        return $this->psrHeaders;
    }

    /**
     * Resolves direct transport and trusted proxy headers from the attached request.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return bool
     */
    public function getIsSecureConnection()
    {
        $https = $this->getServerParam('HTTPS');

        if (
            $this->getPsr7Request()->getUri()->getScheme() === 'https'
            || $https === 1
            || $https === '1'
            || (is_string($https) && strcasecmp($https, 'on') === 0)
        ) {
            return true;
        }

        if (($proto = $this->getSecureForwardedHeaderTrustedPart('proto')) !== null) {
            return strcasecmp($proto, 'https') === 0;
        }

        /**
         * @var array<string, list<string>> $protocolHeaders
         */
        $protocolHeaders = $this->secureProtocolHeaders;

        foreach ($protocolHeaders as $header => $values) {
            if (is_string($value = $this->getHeaders()->get($header))) {
                foreach ($values as $secureValue) {
                    if (strcasecmp($value, $secureValue) === 0) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Returns the HTTP method of the attached request, honoring a body or header method override.
     *
     * The body parameter named by `methodParam` is read first, then the `X-Http-Method-Override` header. An override
     * of `GET`, `HEAD` or `OPTIONS` is ignored.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return string Resolved HTTP method for the current request.
     */
    public function getMethod(): string
    {
        $adapter = $this->adapter ?? $this->throwRequestNotAttached();

        $header = $this->getHeaders()->get('X-Http-Method-Override');

        return $adapter->resolveMethod(
            $this->bodyParams ?? $adapter->getParsedBody(),
            // trimmed as a PSR-7 message trims a header value.
            is_string($header) ? trim($header, " \t") : '',
            $this->methodParam,
        );
    }

    /**
     * Returns the parsed body of the attached request.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return array<mixed>|object|null Parsed body; absent or discarded scalar bodies yield `null`.
     */
    public function getParsedBody(): array|object|null
    {
        return ($this->adapter ?? $this->throwRequestNotAttached())->getParsedBody();
    }

    /**
     * Returns the attached PSR request, including any body parsing performed during binding.
     *
     * Call {@see setPsr7Request()} first; this method does not create a request from Yii globals.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return ServerRequestInterface Attached request.
     */
    public function getPsr7Request(): ServerRequestInterface
    {
        return ($this->adapter ?? $this->throwRequestNotAttached())->psrRequest;
    }

    /**
     * Returns resolved Yii query parameters when non-empty, otherwise the attached PSR query parameters.
     *
     * Binding a replacement request clears resolved parameters.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return array<mixed> Current query parameters.
     */
    public function getQueryParams(): array
    {
        $adapter = $this->adapter ?? $this->throwRequestNotAttached();

        $resolvedParams = parent::getQueryParams();

        return $resolvedParams !== [] ? $resolvedParams : $adapter->getQueryParams();
    }

    /**
     * Returns the query string of the attached request URI.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return string Query string for the current request.
     */
    public function getQueryString(): string
    {
        return ($this->adapter ?? $this->throwRequestNotAttached())->getQueryString();
    }

    /**
     * Returns the raw body of the attached request.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return string Raw body content for the current request.
     */
    public function getRawBody(): string
    {
        return ($this->adapter ?? $this->throwRequestNotAttached())->getRawBody();
    }

    /**
     * Returns the `REMOTE_HOST` server parameter of the attached request.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return string|null Remote host name for the current request, or `null` if not available.
     */
    public function getRemoteHost(): string|null
    {
        $remoteHost = $this->getServerParam('REMOTE_HOST');

        return is_string($remoteHost) ? $remoteHost : null;
    }

    /**
     * Returns the `REMOTE_ADDR` server parameter of the attached request when it is a valid IP address.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return string|null Remote IP address for the current request, or `null` if not available or invalid.
     */
    public function getRemoteIP(): string|null
    {
        $remoteIP = $this->getServerParam('REMOTE_ADDR');

        if (is_string($remoteIP) === false) {
            return null;
        }

        if (filter_var($remoteIP, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $remoteIP;
    }

    /**
     * Returns the configured script URL, otherwise the `SCRIPT_NAME` server parameter of the attached request.
     *
     * @throws InvalidConfigException when no script URL is configured and no PSR request has been attached.
     *
     * @return string Script URL for the current request, or an empty `string` when the request has no script name.
     */
    public function getScriptUrl(): string
    {
        return $this->configuredScriptUrl ?? $this->getScriptName();
    }

    /**
     * Returns the `SERVER_NAME` server parameter of the attached request.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return string|null Server name for the current request, or `null` if not available.
     */
    public function getServerName(): string|null
    {
        $serverName = $this->getServerParam('SERVER_NAME');

        return is_string($serverName) ? $serverName : null;
    }

    /**
     * Returns a server parameter of the attached request by name.
     *
     * @param string $name Name of the server parameter to retrieve.
     * @param mixed $default Default value to return if the parameter is not set.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return mixed Value of the server parameter, or the default value if not set.
     */
    public function getServerParam(string $name, mixed $default = null): mixed
    {
        $params = $this->getServerParams();

        return array_key_exists($name, $params) ? $params[$name] : $default;
    }

    /**
     * Returns the server parameters of the attached request; `$_SERVER` is never read.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return array<mixed> Server parameters for the current request.
     */
    public function getServerParams(): array
    {
        return ($this->adapter ?? $this->throwRequestNotAttached())->getServerParams();
    }

    /**
     * Returns the port from the first trusted port header that holds a valid one, otherwise the `SERVER_PORT` server
     * parameter of the attached request.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return int|null Server port number, or `null` if unavailable.
     */
    public function getServerPort(): int|null
    {
        $headers = $this->getHeaders();

        foreach ($this->portHeaders as $portHeader) {
            if ($headers->has($portHeader)) {
                $headerPort = $headers->get($portHeader);

                if (is_string($headerPort)) {
                    $ports = explode(',', $headerPort);

                    $firstPort = $ports[0];

                    if (is_numeric($firstPort)) {
                        $port = (int) $firstPort;

                        if ($port >= 1 && $port <= 65535) {
                            return $port;
                        }
                    }
                }
            }
        }

        $port = $this->getServerParam('SERVER_PORT');

        return is_numeric($port) ? (int) $port : null;
    }

    /**
     * Converts attached PSR upload trees to bridge uploaded-file objects, preserving keys and nesting.
     *
     * Successful conversion detaches each PSR upload stream for Yii resource access. Failed uploads retain their
     * error without accessing a stream. `$_FILES` is never read.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return array<mixed> Nested bridge uploaded files.
     */
    public function getUploadedFiles(): array
    {
        $adapter = $this->adapter ?? $this->throwRequestNotAttached();

        return $this->convertPsr7ToUploadedFiles($adapter->getUploadedFiles());
    }

    /**
     * Returns the path and query string of the attached request URI.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return string URL of the current request.
     */
    public function getUrl(): string
    {
        return ($this->adapter ?? $this->throwRequestNotAttached())->getUrl();
    }

    /**
     * Resolves the route with Yii's URL manager and merges route parameters over PSR query parameters.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     * @throws NotFoundHttpException when the URL manager cannot resolve the request.
     *
     * @return array<mixed> Route and merged parameters as a two-element array.
     */
    public function resolve(): array
    {
        $adapter = $this->adapter ?? $this->throwRequestNotAttached();

        /**
         * @var array{0: string, 1: array<string, mixed>}|false $result
         */
        $result = Yii::$app->getUrlManager()->parseRequest($this);

        if ($result !== false) {
            [$route, $params] = $result;

            $mergedParams = $params + $adapter->getQueryParams();

            $this->setQueryParams($mergedParams);

            return [$route, $mergedParams];
        }

        throw new NotFoundHttpException(
            Yii::t('yii', Message::PAGE_NOT_FOUND->getMessage()),
        );
    }

    /**
     * Honors Yii body overrides without mutating the immutable PSR request.
     *
     * @param mixed $values Body override, or `null` to resume the attached request body.
     */
    public function setBodyParams($values)
    {
        $this->bodyParams = $values === null || is_array($values) || is_object($values) ? $values : [];
    }

    /**
     * Binds a PSR request, resets resolved query parameters, and registers its upload adapter.
     *
     * Use a fresh Request for each HTTP request: inherited Yii proxy-resolution caches are not reset by rebinding.
     * Parses unparsed bodies with configured parsers or the urlencoded fallback. Scalar parser
     * results are discarded. Existing non-`null` parsed bodies, including `[]`, are preserved.
     *
     * When a parser fails, the request is still bound, with only the urlencoded fallback applied to its body, and the
     * failure propagates; the error handler can then read the request that caused it.
     *
     * @param ServerRequestInterface $request Request to bind.
     *
     * @throws InvalidConfigException when a configured parser does not implement Yii's request parser contract.
     * @throws Throwable when a configured parser rejects the body.
     */
    public function setPsr7Request(ServerRequestInterface $request): void
    {
        $this->setQueryParams([]);

        $this->psrHeaders = null;
        $this->bodyParams = null;

        try {
            $this->adapter = new ServerRequestAdapter(
                $request,
                $this->parsers,
            );
        } catch (Throwable $e) {
            // the failure is rendered and logged from this request, so it stays readable without the parsers.
            UploadedFile::setPsr7Adapter($this->adapter = new ServerRequestAdapter($request));

            throw $e;
        }

        UploadedFile::setPsr7Adapter($this->adapter);
    }

    /**
     * Preserves an explicitly configured entry script URL when a PSR request is attached.
     *
     * @param string|null $value Script URL, or `null` to restore automatic resolution.
     */
    // @phpstan-ignore missingType.return (Keep Yii's untyped extension point compatible with existing subclasses.)
    public function setScriptUrl($value)
    {
        // @phpstan-ignore argument.type (Yii accepts null to reset automatic script URL resolution.)
        parent::setScriptUrl($value);
        $this->configuredScriptUrl = $value === null ? null : parent::getScriptUrl();
    }

    /**
     * Validates CSRF protection against both the effective and original PSR transport methods.
     *
     * Header-only validation keeps browser-simple transport methods protected when a body parameter overrides the
     * effective method.
     *
     * @param string|null $clientSuppliedToken Client-supplied CSRF token.
     *
     * @throws InvalidConfigException when no PSR request has been attached.
     *
     * @return bool Whether the CSRF token or header is valid.
     */
    public function validateCsrfToken($clientSuppliedToken = null)
    {
        if (
            $this->enableCsrfValidation
            && $this->validateCsrfHeaderOnly
            && in_array(strtoupper($this->getPsr7Request()->getMethod()), $this->csrfHeaderUnsafeMethods, true)
        ) {
            return $this->getHeaders()->has($this->csrfHeader);
        }

        return parent::validateCsrfToken($clientSuppliedToken);
    }

    /**
     * Converts an array of PSR-7 UploadedFileInterface to Yii UploadedFile instances recursively.
     *
     * Iterates through the provided array of uploaded files, converting each {@see UploadedFileInterface} instance
     * to a Yii {@see UploadedFile} object.
     *
     * @param array<mixed> $uploadedFiles Array of uploaded files or nested arrays to convert.
     *
     * @return array<mixed> Converted array of Yii UploadedFile instances, preserving keys and nesting.
     */
    private function convertPsr7ToUploadedFiles(array $uploadedFiles): array
    {
        $converted = [];

        foreach ($uploadedFiles as $key => $file) {
            if ($file instanceof UploadedFileInterface) {
                $converted[$key] = $this->createUploadedFile($file);
            } elseif (is_array($file)) {
                $converted[$key] = $this->convertPsr7ToUploadedFiles($file);
            }
        }

        return $converted;
    }

    /**
     * Creates a new {@see UploadedFile} instance from a PSR-7 UploadedFileInterface.
     *
     * Converts a {@see UploadedFileInterface} object to a Yii {@see UploadedFile} instance by extracting the error
     * code, client filename, file size, temporary file path, and media type from the PSR-7 UploadedFileInterface.
     *
     * For failed uploads (`error` other than `UPLOAD_ERR_OK`), the temporary path and resource stay empty and the
     * PSR-7 stream is never accessed, since PSR-7 implementations reject `getStream()` on error-state uploads.
     *
     * @param UploadedFileInterface $psrFile PSR-7 UploadedFileInterface instance to convert.
     *
     * @return UploadedFile Yii UploadedFile instance created from the PSR-7 UploadedFileInterface.
     */
    private function createUploadedFile(UploadedFileInterface $psrFile): UploadedFile
    {
        $error = $psrFile->getError();
        $fullPath = $psrFile instanceof FullPathUploadedFile ? $psrFile->getFullPath() : null;

        if ($error !== UPLOAD_ERR_OK) {
            return new UploadedFile(
                [
                    'error' => $error,
                    'name' => $psrFile->getClientFilename() ?? '',
                    'size' => $psrFile->getSize(),
                    'tempName' => '',
                    'type' => $psrFile->getClientMediaType() ?? '',
                    'tempResource' => null,
                    'fullPath' => $fullPath,
                ],
            );
        }

        $stream = $psrFile->getStream();

        return new UploadedFile(
            [
                'error' => $error,
                'name' => $psrFile->getClientFilename() ?? '',
                'size' => $psrFile->getSize(),
                'tempName' => $stream->getMetadata('uri') ?? '',
                'type' => $psrFile->getClientMediaType() ?? '',
                'tempResource' => $stream->detach(),
                'fullPath' => $fullPath,
            ],
        );
    }

    /**
     * Returns the script name from server parameters.
     *
     * @return string Script name, or an empty string when unavailable.
     */
    private function getScriptName(): string
    {
        $scriptName = $this->getServerParam('SCRIPT_NAME');

        if (is_string($scriptName) && $scriptName !== '' && str_starts_with($scriptName, '/')) {
            return $scriptName;
        }

        return ''; // script-less worker mode fallback
    }

    /**
     * Fails a read of request data made before a PSR-7 request is attached.
     *
     * A method instead of an inline `throw`, so each reader pays only for a `null` check while a request is attached.
     *
     * @throws InvalidConfigException always.
     */
    private function throwRequestNotAttached(): never
    {
        throw new InvalidConfigException(
            Message::PSR7_REQUEST_ADAPTER_NOT_SET->getMessage(),
        );
    }
}
