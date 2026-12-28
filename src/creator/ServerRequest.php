<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\creator;

use InvalidArgumentException;
use Psr\Http\Message\{
    ServerRequestInterface,
    StreamFactoryInterface,
    StreamInterface,
    UploadedFileFactoryInterface,
    UploadedFileInterface,
    UriInterface,
};
use yii2\extensions\psrbridge\adapter\ContentStream;
use yii2\extensions\psrbridge\exception\Message;

use function array_key_exists;
use function count;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function ltrim;
use function preg_match;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strtolower;
use function strtoupper;
use function strtr;
use function substr;
use function trim;
use function ucwords;

/**
 * PSR-7 server request created in one step, without the copy per header and property that `with*()` calls make.
 *
 * Use {@see fromGlobals()} to create the request PHP is serving. The URI is parsed, and the `php://input` body opened,
 * only when they are read. Every `with*()` method returns a new instance and leaves the original unchanged, except
 * that {@see withBody()}, {@see withParsedBody()} and {@see withUri()} return the same instance when they receive the
 * value it already has.
 */
final class ServerRequest implements ServerRequestInterface
{
    /**
     * Lowercase and canonical header name of the variables that hold a header without the `HTTP_` prefix.
     */
    private const array HEADER_VARIABLES = [
        'CONTENT_TYPE' => [
            'content-type',
            'Content-Type',
        ],
        'CONTENT_LENGTH' => [
            'content-length',
            'Content-Length',
        ],
        'CONTENT_MD5' => [
            'content-md5',
            'Content-Md5',
        ],
        'REDIRECT_HTTP_AUTHORIZATION' => [
            'authorization',
            'Authorization',
        ],
    ];
    /**
     * Length of the longest variable name kept in {@see $httpVariables}.
     */
    private const int MAX_CACHED_VARIABLE_LENGTH = 64;
    /**
     * Number of variables {@see $httpVariables} holds before it starts again, so that clients cannot make it grow.
     */
    private const int MAX_CACHED_VARIABLES = 256;
    /**
     * Supported protocol versions.
     */
    private const array PROTOCOL_VERSIONS = [
        '1.0',
        '1.1',
        '2',
        '2.0',
        '3',
        '3.0',
    ];
    /**
     * Matches an HTTP token, which header names and methods must be.
     */
    private const string TOKEN_PATTERN = '/^[a-zA-Z0-9\'`#$%&*+.^_|~!-]+$/D';
    /**
     * Bytes a header value can hold, as a `trim()` character list: every one except the control characters, of which
     * only the horizontal tab is allowed.
     *
     * Trimming them all leaves an empty `string` only when the value is valid, at half the cost per byte of a regular
     * expression.
     */
    private const string VALUE_BYTES = "\t\x20..\x7E\x80..\xFF";

    /**
     * Name each header was given, indexed by lowercase name.
     *
     * @var array<array-key, string>
     */
    private array $headerNames = [];
    /**
     * Values of each header, indexed by the name it was given, which is never empty.
     *
     * @var array<array-key, non-empty-list<string>>
     */
    private array $headers = [];

    /**
     * Lowercase and canonical header name of each `HTTP_*` variable the worker received.
     *
     * @var array<string, array{string, string}>
     */
    private static array $httpVariables = [];
    /**
     * Target set by {@see withRequestTarget()}, or `null` to derive it from the URI.
     */
    private ?string $requestTarget = null;

    /**
     * Creates a new instance of the {@see ServerRequest} class.
     *
     * Adds a `Host` header from the URI when the URI has a host and `$headers` has no `Host`.
     *
     * @param string                    $method          HTTP method, kept as received without checking it.
     * @param string|UriInterface       $uri             URI, or the request target as received; see {@see Uri::fromRequestTarget()}.
     * @param array<array-key, mixed>   $headers         Header values, a `string`, a number or an `array` of them, by name.
     * @param InputBody|StreamInterface $body            Body, or the opener of the `php://input` stream.
     * @param string                    $protocolVersion HTTP protocol version.
     * @param array<mixed>              $serverParams    Server parameters, such as `$_SERVER`.
     * @param array<mixed>              $cookieParams    Cookies, such as `$_COOKIE`.
     * @param array<mixed>              $queryParams     Query parameters, such as `$_GET`.
     * @param array<mixed>|object|null  $parsedBody      Parsed body, or `null` when the body was not parsed.
     * @param array<mixed>              $uploadedFiles   Tree of {@see UploadedFileInterface} instances.
     * @param array<mixed>              $attributes      Attributes derived from the request, by name.
     *
     * @throws InvalidArgumentException when a header, the protocol version, the uploaded files or a target that does
     *                                  not start with a slash is invalid.
     */
    public function __construct(
        private string $method = 'GET',
        private string|UriInterface $uri = '/',
        array $headers = [],
        private InputBody|StreamInterface $body = new ContentStream(),
        private string $protocolVersion = '1.1',
        private readonly array $serverParams = [],
        private array $cookieParams = [],
        private array $queryParams = [],
        private array|object|null $parsedBody = null,
        private array $uploadedFiles = [],
        private array $attributes = [],
    ) {
        self::validateProtocolVersion($protocolVersion);
        self::validateUploadedFiles($uploadedFiles);

        foreach ($headers as $name => $value) {
            $this->addHeader((string) $name, $value);
        }

        // a target that starts with a slash has no host, so parsing it can wait until the URI is read.
        if (is_string($uri) && str_starts_with($uri, '/')) {
            return;
        }

        if ($this->hasHeader('Host') === false) {
            $this->setHost($this->getUri());
        }
    }

    /**
     * Creates the request PHP is serving from `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE` and `$_FILES`.
     *
     * Reads the headers from the `HTTP_*` variables, `CONTENT_TYPE`, `CONTENT_LENGTH`, `CONTENT_MD5` and, when there
     * is no `HTTP_AUTHORIZATION`, `REDIRECT_HTTP_AUTHORIZATION`, which is where Apache leaves it after an internal
     * redirect or a rewrite rule that forwards it to PHP.
     *
     * A nonempty `$_POST`, and an empty one for a POST form or multipart request, becomes the parsed body. Any other
     * body stays `null` for the configured parsers or the URL-encoded fallback. The protocol version is always `1.1`.
     *
     * @param StreamFactoryInterface       $streamFactory       Factory to create the body stream and those of uploaded files.
     * @param UploadedFileFactoryInterface $uploadedFileFactory Factory to create uploaded files.
     *
     * @throws InvalidArgumentException           when a header or a target that does not start with a slash is invalid.
     * @throws \yii\base\InvalidArgumentException when `$_FILES` is invalid or a successful upload cannot be opened.
     *
     * @return self Request created from the current globals.
     */
    public static function fromGlobals(
        StreamFactoryInterface $streamFactory,
        UploadedFileFactoryInterface $uploadedFileFactory,
    ): self {
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $target = $_SERVER['REQUEST_URI'] ?? null;

        $files = [];

        if ($_FILES !== []) {
            /** @var non-empty-array<array<mixed>|UploadedFileInterface> $files */
            $files = $_FILES;

            $files = new UploadedFileCreator($uploadedFileFactory, $streamFactory)->createFromGlobals($files);
        }

        $request = new self(
            method: is_string($method) ? $method : 'GET',
            uri: is_string($target) ? $target : '/',
            body: new InputBody($streamFactory),
            serverParams: $_SERVER,
            cookieParams: $_COOKIE,
            queryParams: $_GET,
            uploadedFiles: $files,
        );

        $request->readHeaders($_SERVER);

        if ($_POST !== [] || $request->isForm()) {
            $request->parsedBody = $_POST;
        }

        return $request;
    }

    /**
     * Returns the named attribute, or the default if the attribute does not exist.
     */
    public function getAttribute(string $name, $default = null): mixed
    {
        return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    }

    /**
     * Returns the request attributes.
     *
     * @return array<mixed> Attributes by name.
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /**
     * Returns the body, opening the `php://input` stream of a request created from globals on the first call.
     *
     * @return StreamInterface Body stream, shared with the copies of this request.
     */
    public function getBody(): StreamInterface
    {
        return $this->body instanceof InputBody
            ? $this->body->open()
            : $this->body;
    }

    /**
     * Returns the request cookies.
     *
     * @return array<mixed> Cookies by name.
     */
    public function getCookieParams(): array
    {
        return $this->cookieParams;
    }

    /**
     * Returns the values of a header by case-insensitive name, or an empty array if it is missing.
     */
    public function getHeader(string $name): array
    {
        return $this->headers[$this->headerNames[strtolower($name)] ?? ''] ?? [];
    }

    /**
     * Returns the comma-separated values of a header by case-insensitive name.
     */
    public function getHeaderLine(string $name): string
    {
        return implode(',', $this->getHeader($name));
    }

    /**
     * Returns the header values by name, in the letter case the name was given in.
     *
     * @return array<array-key, non-empty-list<string>> Header values; PHP converts a numeric name to an `int` key.
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * Returns the HTTP request method in its original letter case.
     */
    public function getMethod(): string
    {
        return $this->method;
    }

    /**
     * Returns the parsed request body.
     *
     * @return array<mixed>|object|null Parsed body, or `null` when the body was not parsed.
     */
    public function getParsedBody(): array|object|null
    {
        return $this->parsedBody;
    }

    /**
     * Returns the HTTP protocol version without an `HTTP/` prefix.
     */
    public function getProtocolVersion(): string
    {
        return $this->protocolVersion;
    }

    /**
     * Returns the request query parameters.
     *
     * @return array<mixed> Query parameters by name.
     */
    public function getQueryParams(): array
    {
        return $this->queryParams;
    }

    /**
     * Returns the target set by {@see withRequestTarget()}, or else the path and query string of the URI.
     *
     * @return string Request target, `/` when the URI has no path.
     */
    public function getRequestTarget(): string
    {
        if ($this->requestTarget !== null) {
            return $this->requestTarget;
        }

        $uri = $this->getUri();

        $path = $uri->getPath();
        $query = $uri->getQuery();

        return ($path === '' ? '/' : $path).($query === '' ? '' : "?{$query}");
    }

    /**
     * Returns the server parameters supplied when creating the request.
     *
     * @return array<mixed> Server parameters by name.
     */
    public function getServerParams(): array
    {
        return $this->serverParams;
    }

    /**
     * Returns the tree of uploaded files.
     *
     * @return array<mixed> Tree of {@see UploadedFileInterface} instances.
     */
    public function getUploadedFiles(): array
    {
        return $this->uploadedFiles;
    }

    /**
     * Returns the URI, parsing the request target on the first call.
     *
     * @return UriInterface URI of the request.
     */
    public function getUri(): UriInterface
    {
        if (is_string($this->uri)) {
            $this->uri = Uri::fromRequestTarget($this->uri);
        }

        return $this->uri;
    }

    /**
     * Checks whether the request contains a header by case-insensitive name.
     */
    public function hasHeader(string $name): bool
    {
        return isset($this->headerNames[strtolower($name)]);
    }

    /**
     * Returns a copy with the values added to the header, which keeps the name it already has.
     *
     * @param string $name  Header name.
     * @param mixed  $value Value, or nonempty `array` of values; each one a `string` or a number.
     *
     * @throws InvalidArgumentException when the name or a value is invalid.
     *
     * @return self Copy with the added values.
     */
    public function withAddedHeader(string $name, $value): self
    {
        $new = clone $this;
        $new->addHeader($name, $value);

        return $new;
    }

    /**
     * Returns a copy with the named attribute set to the given value.
     */
    public function withAttribute(string $name, $value): self
    {
        $new = clone $this;
        $new->attributes[$name] = $value;

        return $new;
    }

    /**
     * Returns a copy with the body stream, or this instance when the stream is unchanged.
     */
    public function withBody(StreamInterface $body): self
    {
        if ($body === $this->body) {
            return $this;
        }

        $new = clone $this;
        $new->body = $body;

        return $new;
    }

    /**
     * Returns a copy with the cookie parameters replaced.
     *
     * @param array<mixed> $cookies Cookies by name.
     */
    public function withCookieParams(array $cookies): self
    {
        $new = clone $this;
        $new->cookieParams = $cookies;

        return $new;
    }

    /**
     * Returns a copy with the header replaced, or added at the end when it is missing.
     *
     * @param string $name  Header name, kept in the given letter case.
     * @param mixed  $value Value, or nonempty `array` of values; each one a `string` or a number.
     *
     * @throws InvalidArgumentException when the name or a value is invalid.
     *
     * @return self Copy with the header.
     */
    public function withHeader(string $name, $value): self
    {
        $new = $this->withoutHeader($name);
        $new->addHeader($name, $value);

        return $new;
    }

    /**
     * Returns a copy with the method, in the given letter case.
     *
     * @param string $method HTTP method.
     *
     * @throws InvalidArgumentException when the method is not an HTTP token.
     *
     * @return self Copy with the method.
     */
    public function withMethod(string $method): self
    {
        if (preg_match(self::TOKEN_PATTERN, $method) !== 1) {
            throw new InvalidArgumentException(
                Message::METHOD_INVALID->getMessage(),
            );
        }

        $new = clone $this;
        $new->method = $method;

        return $new;
    }

    /**
     * Returns a copy without the named request attribute.
     */
    public function withoutAttribute(string $name): self
    {
        $new = clone $this;

        unset($new->attributes[$name]);

        return $new;
    }

    /**
     * Returns a copy without the header identified by its case-insensitive name.
     */
    public function withoutHeader(string $name): self
    {
        $key = strtolower($name);

        $new = clone $this;
        unset($new->headers[$this->headerNames[$key] ?? ''], $new->headerNames[$key]);

        return $new;
    }

    /**
     * Returns a copy with the parsed body, or this instance when it already has it.
     *
     * @param mixed $data Parsed body, or `null` when there is none.
     *
     * @throws InvalidArgumentException when the parsed body is a scalar or a resource.
     *
     * @return self Copy with the parsed body.
     */
    public function withParsedBody($data): self
    {
        if ($data === $this->parsedBody) {
            return $this;
        }

        if ($data !== null && is_array($data) === false && is_object($data) === false) {
            throw new InvalidArgumentException(
                Message::PARSED_BODY_INVALID->getMessage(get_debug_type($data)),
            );
        }

        $new = clone $this;
        $new->parsedBody = $data;

        return $new;
    }

    /**
     * Returns a copy with the protocol version.
     *
     * @param string $version One of `1.0`, `1.1`, `2`, `2.0`, `3` and `3.0`.
     *
     * @throws InvalidArgumentException when the version is not supported.
     *
     * @return self Copy with the protocol version.
     */
    public function withProtocolVersion(string $version): self
    {
        self::validateProtocolVersion($version);

        $new = clone $this;
        $new->protocolVersion = $version;

        return $new;
    }

    /**
     * Returns a copy with the query parameters replaced; the URI does not change.
     *
     * @param array<mixed> $query Query parameters by name; the URI does not change.
     */
    public function withQueryParams(array $query): self
    {
        $new = clone $this;
        $new->queryParams = $query;

        return $new;
    }

    /**
     * Returns a copy with the request target; the URI does not change.
     *
     * @param string $requestTarget Request target in any form.
     *
     * @throws InvalidArgumentException when the target contains whitespace.
     *
     * @return self Copy with the request target.
     */
    public function withRequestTarget(string $requestTarget): self
    {
        if (preg_match('/\s/', $requestTarget) === 1) {
            throw new InvalidArgumentException(
                Message::REQUEST_TARGET_INVALID->getMessage(),
            );
        }

        $new = clone $this;
        $new->requestTarget = $requestTarget;

        return $new;
    }

    /**
     * Returns a copy with the uploaded files.
     *
     * @param array<mixed> $uploadedFiles Tree of {@see UploadedFileInterface} instances.
     *
     * @throws InvalidArgumentException when the tree holds anything else.
     *
     * @return self Copy with the uploaded files.
     */
    public function withUploadedFiles(array $uploadedFiles): self
    {
        self::validateUploadedFiles($uploadedFiles);

        $new = clone $this;
        $new->uploadedFiles = $uploadedFiles;

        return $new;
    }

    /**
     * Returns a copy with the URI, and with the `Host` header set from it when the URI has a host.
     *
     * @param UriInterface $uri          URI of the request.
     * @param bool         $preserveHost Whether to keep a `Host` header that is not empty.
     *
     * @throws InvalidArgumentException when the host cannot be a header value.
     *
     * @return self Copy with the URI, or this instance when it already has it.
     */
    public function withUri(UriInterface $uri, bool $preserveHost = false): self
    {
        if ($uri === $this->uri) {
            return $this;
        }

        $new = clone $this;
        $new->uri = $uri;

        if ($preserveHost === false || $this->getHeaderLine('Host') === '') {
            $new->setHost($uri);
        }

        return $new;
    }

    /**
     * Adds values to a header, creating it when it is missing.
     *
     * @throws InvalidArgumentException when the name or a value is invalid.
     */
    private function addHeader(string $name, mixed $value): void
    {
        self::validateName($name);

        $values = self::normalizeValues($value);

        $name = $this->headerNames[strtolower($name)] ??= $name;

        $this->headers[$name] = [
            ...$this->headers[$name] ?? [],
            ...$values,
        ];
    }

    /**
     * Returns the header names of an `HTTP_*` variable and keeps them for the next requests of the worker.
     *
     * @throws InvalidArgumentException when the variable does not name a valid header.
     *
     * @return array{string, string} Lowercase and canonical header name.
     */
    private static function headerNames(string $variable): array
    {
        $lowercase = strtr(strtolower(substr($variable, 5)), '_', '-');

        self::validateName($lowercase);

        $names = [$lowercase, ucwords($lowercase, '-')];

        if (strlen($variable) <= self::MAX_CACHED_VARIABLE_LENGTH) {
            if (count(self::$httpVariables) === self::MAX_CACHED_VARIABLES) {
                self::$httpVariables = [];
            }

            self::$httpVariables[$variable] = $names;
        }

        return $names;
    }

    /**
     * Checks whether PHP parses the body of the request into `$_POST`, which may then be empty.
     */
    private function isForm(): bool
    {
        if (strtoupper($this->method) !== 'POST') {
            return false;
        }

        $contentType = $this->getHeaderLine('Content-Type');

        return in_array(
            strtolower(substr($contentType, 0, strcspn($contentType, ';'))),
            [
                'application/x-www-form-urlencoded',
                'multipart/form-data',
            ],
            true,
        );
    }

    /**
     * Returns header values without the spaces and tabs around them.
     *
     * @throws InvalidArgumentException when there is no value, or one is not a `string` or number or holds a control
     *                                  character.
     *
     * @return non-empty-list<string> Header values.
     */
    private static function normalizeValues(mixed $value): array
    {
        $items = is_array($value) ? $value : [$value];

        $values = [];

        foreach ($items as $item) {
            if (is_int($item) || is_float($item)) {
                $item = (string) $item;
            }

            if (is_string($item) && ltrim($item, self::VALUE_BYTES) === '') {
                $values[] = trim($item, " \t");
            }
        }

        if ($values === [] || count($values) !== count($items)) {
            throw new InvalidArgumentException(
                Message::HEADER_VALUE_INVALID->getMessage(),
            );
        }

        return $values;
    }

    /**
     * Sets the request headers from server parameters.
     *
     * Checks the values together, because the cost of a check is mostly that of starting it.
     *
     * @param array<mixed> $server Server parameters, such as `$_SERVER`.
     *
     * @throws InvalidArgumentException when a header name or value is invalid.
     */
    private function readHeaders(array $server): void
    {
        $headers = [];
        $names = [];
        $joined = '';

        foreach ($server as $variable => $value) {
            if (is_string($value) && is_string($variable) && str_starts_with($variable, 'HTTP_')) {
                [$key, $name] = self::$httpVariables[$variable] ?? self::headerNames($variable);

                $names[$key] = $name;
                $headers[$name] = [trim($value, " \t")];
                $joined .= $value;
            }
        }

        foreach (self::HEADER_VARIABLES as $variable => [$key, $name]) {
            $value = $server[$variable] ?? null;

            // an `Authorization` header received directly takes precedence over the redirected one.
            if (is_string($value) && ($key !== 'authorization' || isset($names[$key]) === false)) {
                $names[$key] = $name;
                $headers[$name] = [trim($value, " \t")];
                $joined .= $value;
            }
        }

        if (ltrim($joined, self::VALUE_BYTES) !== '') {
            throw new InvalidArgumentException(
                Message::HEADER_VALUE_INVALID->getMessage(),
            );
        }

        // without a `Host` header, the one the constructor took from a target in absolute form stays.
        if (isset($names['host']) === false) {
            $headers = $this->headers + $headers;
            $names = $this->headerNames + $names;
        }

        $this->headers = $headers;
        $this->headerNames = $names;
    }

    /**
     * Sets the `Host` header, as the first one, when the URI has a host.
     *
     * @throws InvalidArgumentException when the host cannot be a header value.
     */
    private function setHost(UriInterface $uri): void
    {
        $host = $uri->getHost();

        if ($host === '') {
            return;
        }

        $port = $uri->getPort();

        $values = self::normalizeValues($port === null ? $host : "{$host}:{$port}");

        $this->headerNames['host'] ??= 'Host';
        $this->headers = [$this->headerNames['host'] => $values] + $this->headers;
    }

    /**
     * @throws InvalidArgumentException when the header name is not an HTTP token.
     */
    private static function validateName(string $name): void
    {
        if (preg_match(self::TOKEN_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(
                Message::HEADER_NAME_INVALID->getMessage(),
            );
        }
    }

    /**
     * @throws InvalidArgumentException when the protocol version is not supported.
     */
    private static function validateProtocolVersion(string $version): void
    {
        if (in_array($version, self::PROTOCOL_VERSIONS, true) === false) {
            throw new InvalidArgumentException(
                Message::PROTOCOL_VERSION_UNSUPPORTED->getMessage(),
            );
        }
    }

    /**
     * @param array<mixed> $files Tree of uploaded files.
     *
     * @throws InvalidArgumentException when the tree holds something other than uploaded files.
     */
    private static function validateUploadedFiles(array $files): void
    {
        foreach ($files as $file) {
            if (is_array($file)) {
                self::validateUploadedFiles($file);
            } elseif ($file instanceof UploadedFileInterface === false) {
                throw new InvalidArgumentException(
                    Message::UPLOADED_FILES_INVALID->getMessage(UploadedFileInterface::class, get_debug_type($file)),
                );
            }
        }
    }
}
