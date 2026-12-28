<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\adapter;

use Psr\Http\Message\ServerRequestInterface;
use Yii;
use yii\base\InvalidConfigException;
use yii\web\{Cookie, HeaderCollection, RequestParserInterface};
use yii2\extensions\psrbridge\exception\Message;

use function implode;
use function in_array;
use function is_array;
use function is_object;
use function is_string;
use function strpos;
use function strtoupper;
use function substr;
use function unserialize;

/**
 * Adapts PSR-7 server requests to Yii request expectations.
 *
 * `ServerRequestInterface` PSR-7 server request contract.
 */
final class ServerRequestAdapter
{
    /**
     * Adapted PSR-7 ServerRequestInterface instance.
     */
    public readonly ServerRequestInterface $psrRequest;

    /**
     * Adapts a PSR-7 request and parses its body when a matching parser is configured.
     *
     * Requests that already contain a parsed body are left unchanged.
     *
     * @param ServerRequestInterface $psrRequest Request to adapt.
     * @param array<
     *   string,
     *   class-string<object>|array{class?: class-string<object>, __class?: class-string<object>, ...}|callable(): object
     * > $parsers Content-Type parser definitions.
     *
     * @throws InvalidConfigException if a configured parser does not implement RequestParserInterface.
     */
    public function __construct(ServerRequestInterface $psrRequest, array $parsers = [])
    {
        $this->psrRequest = $this->parseBody($psrRequest, $parsers);
    }

    /**
     * Returns the parsed body, removing the method override key from array bodies when it is non-`null`.
     *
     * @param string $methodParam Method override key to exclude.
     *
     * @return array<mixed>|object Body parameters, or `[]` when no parsed body exists.
     */
    public function getBodyParams(string $methodParam): array|object
    {
        $parsedBody = $this->psrRequest->getParsedBody();

        if (is_array($parsedBody) && isset($parsedBody[$methodParam])) {
            $bodyParams = $parsedBody;

            unset($bodyParams[$methodParam]);

            return $bodyParams;
        }

        return $parsedBody ?? [];
    }

    /**
     * Returns PSR cookies with optional Yii signature and encoded-name validation.
     *
     * @param bool   $enableValidation Whether to require signed Yii cookie values.
     * @param string $validationKey    Secret key, required when validation is enabled.
     *
     * @throws InvalidConfigException when validation is enabled without a key.
     *
     * @return array<Cookie> Accepted cookies, keyed by cookie name.
     */
    public function getCookies(bool $enableValidation, string $validationKey = ''): array
    {
        return $enableValidation
            ? $this->getValidatedCookies($validationKey)
            : $this->getSimpleCookies();
    }

    /**
     * Retrieves all HTTP headers from the PSR-7 ServerRequestInterface as a Yii HeaderCollection instance.
     *
     * Iterates over each header in the PSR-7 ServerRequestInterface and adds it to a new {@see HeaderCollection}
     * instance, concatenating multiple values with a comma and space, as expected by Yii.
     *
     * @return HeaderCollection Collection of HTTP headers from the PSR-7 ServerRequestInterface.
     */
    public function getHeaders(): HeaderCollection
    {
        $headerCollection = new HeaderCollection();

        foreach ($this->psrRequest->getHeaders() as $name => $values) {
            $headerCollection->set((string) $name, implode(', ', $values));
        }

        return $headerCollection;
    }

    /**
     * Retrieves the HTTP method for the current request, supporting method override via body or header.
     *
     * Determines the HTTP method by checking for an override parameter in the parsed body (such as `_method`) or the
     * X-Http-Method-Override header.
     * - If a valid override is found and is not one of GET, HEAD, or OPTIONS, it is returned in uppercase.
     * - Otherwise, the original method from the PSR-7 ServerRequestInterface is returned.
     *
     * @param string $methodParam Name of the HTTP method override parameter to check in the body (default: `_method`).
     *
     * @return string Resolved HTTP method for the request.
     */
    public function getMethod(string $methodParam = '_method'): string
    {
        return $this->resolveMethod(
            $this->psrRequest->getParsedBody(),
            $this->psrRequest->getHeaderLine('X-Http-Method-Override'),
            $methodParam,
        );
    }

    /**
     * Retrieves the parsed body parameters from the PSR-7 ServerRequestInterface.
     *
     * @return array<mixed>|object|null Parsed body parameters, or `null` if not present.
     */
    public function getParsedBody(): array|object|null
    {
        return $this->psrRequest->getParsedBody();
    }

    /**
     * Returns query parameters from the attached PSR request.
     *
     * @return array<mixed> Query parameters.
     */
    public function getQueryParams(): array
    {
        return $this->psrRequest->getQueryParams();
    }

    /**
     * Retrieves the raw query string from the PSR-7 ServerRequestInterface URI.
     *
     * @return string Raw query string from the request URI, or an empty string if not present.
     */
    public function getQueryString(): string
    {
        return $this->psrRequest->getUri()->getQuery();
    }

    /**
     * Retrieves the raw body content from the PSR-7 ServerRequestInterface stream.
     *
     * The stream is rewound before reading (if seekable) to ensure the full content is returned from the beginning.
     *
     * @return string Raw body content from the PSR-7 ServerRequestInterface stream.
     */
    public function getRawBody(): string
    {
        $body = $this->psrRequest->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $body->getContents();
    }

    /**
     * Retrieves server parameters from the PSR-7 ServerRequestInterface.
     *
     * @return array<mixed> Server parameters.
     */
    public function getServerParams(): array
    {
        return $this->psrRequest->getServerParams();
    }

    /**
     * Retrieves uploaded files from the PSR-7 ServerRequestInterface.
     *
     * @return array<mixed> Uploaded files.
     */
    public function getUploadedFiles(): array
    {
        return $this->psrRequest->getUploadedFiles();
    }

    /**
     * Retrieves the request URL path and query string from the PSR-7 URI.
     *
     * This method provides the full URL as seen by the application, excluding the scheme, host, and fragment, ensuring
     * compatibility with Yii Routing and Request processing expectations.
     * - If the URI contains a query string, it is appended to the path with a '?' separator.
     * - If no query string is present, only the path is returned.
     *
     * @return string Request URL path and query string, excluding scheme, host, and fragment.
     */
    public function getUrl(): string
    {
        $uri = $this->psrRequest->getUri();
        $url = $uri->getPath();

        if ($uri->getQuery() !== '') {
            $url .= '?'.$uri->getQuery();
        }

        return $url;
    }

    /**
     * Resolves the HTTP method from a parsed body and an override header value, read from this request or elsewhere.
     *
     * The body parameter is checked first, then the header value. An override of `GET`, `HEAD` or `OPTIONS` is
     * ignored, and so is an empty header value; the method of the PSR-7 request is returned then.
     *
     * @param array<mixed>|object|null $parsedBody     Parsed body to look for `$methodParam` in.
     * @param string                   $headerOverride Value of the `X-Http-Method-Override` header, or `''` when there is none.
     * @param string                   $methodParam    Name of the HTTP method override parameter to check in the body.
     *
     * @return string Resolved HTTP method, in uppercase when it comes from an override.
     */
    public function resolveMethod(
        array|object|null $parsedBody,
        string $headerOverride,
        string $methodParam = '_method',
    ): string {
        if (
            is_array($parsedBody)
            && isset($parsedBody[$methodParam])
            && is_string($parsedBody[$methodParam])
        ) {
            $methodOverride = strtoupper($parsedBody[$methodParam]);

            if (in_array($methodOverride, ['GET', 'HEAD', 'OPTIONS'], true) === false) {
                return $methodOverride;
            }
        }

        if ($headerOverride !== '') {
            $methodOverride = strtoupper($headerOverride);

            if (in_array($methodOverride, ['GET', 'HEAD', 'OPTIONS'], true) === false) {
                return $methodOverride;
            }
        }

        return $this->psrRequest->getMethod();
    }

    /**
     * Extracts cookies from the PSR-7 ServerRequestInterface without validation.
     *
     * Iterates over the cookie parameters provided by the PSR-7 ServerRequestInterface and creates a {@see Cookie}
     * instance for each non-empty value.
     *
     * This method returns all cookies as-is, without applying Yii2 style validation or decoding.
     *
     * It is intended for use in cases where cookie integrity is not enforced by a validation key.
     *
     * @return array<Cookie> Cookies extracted from the request.
     */
    private function getSimpleCookies(): array
    {
        $cookies = [];
        $cookieParams = $this->psrRequest->getCookieParams();

        foreach ($cookieParams as $name => $value) {
            if ($value !== '') {
                $cookies[$name] = new Cookie(
                    [
                        'name' => $name,
                        'value' => $value,
                        'expire' => null,
                    ],
                );
            }
        }

        return $cookies;
    }

    /**
     * Extracts and validates cookies from the PSR-7 ServerRequestInterface using Yii style validation.
     *
     * - Iterates over cookie parameters from the PSR-7 request.
     * - Validates each value with the specified validation key.
     * - Only cookies that pass validation and decoding are included in the result.
     *
     * @param string $validationKey Validation key used for Yii Cookie validation.
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     *
     * @return array<Cookie> Cookies with validated names and values.
     */
    private function getValidatedCookies(string $validationKey): array
    {
        if ($validationKey === '') {
            throw new InvalidConfigException(
                Message::COOKIE_VALIDATION_KEY_REQUIRED->getMessage(),
            );
        }

        $cookies = [];
        $cookieParams = $this->psrRequest->getCookieParams();

        foreach ($cookieParams as $name => $value) {
            if (is_string($value) && $value !== '') {
                $data = Yii::$app->getSecurity()->validateData($value, $validationKey);

                if (is_string($data)) {
                    $data = @unserialize($data, ['allowed_classes' => false]);
                }

                if (is_array($data) && isset($data[0], $data[1]) && $data[0] === $name) {
                    $cookies[$name] = new Cookie(
                        [
                            'name' => $name,
                            'value' => $data[1],
                            'expire' => null,
                        ],
                    );
                }
            }
        }

        return $cookies;
    }

    /**
     * Parses the request body if needed using the configured parsers.
     *
     * If the PSR-7 request already has a parsed body (not `null`), this method returns it unchanged.
     * A parser result that is not `null`, an `array`, or an `object` is discarded.
     *
     * Otherwise, it extracts the Content-Type, finds a matching parser from the provided parsers array, parses the body
     * content, and returns a new request with the parsed body set.
     *
     * This approach avoids double parsing when the body was already parsed by a PSR-7 server (RoadRunner, FrankenPHP,
     * etc.).
     *
     * @param ServerRequestInterface $request Request to parse.
     * @param array<
     *   string,
     *   class-string<object>|array{class?: class-string<object>, __class?: class-string<object>, ...}|callable(): object
     * > $parsers Content-Type parser definitions.
     *
     * @throws InvalidConfigException if a configured parser does not implement RequestParserInterface.
     *
     * @return ServerRequestInterface Request with parsed body set if parsing was performed, or unchanged.
     */
    private function parseBody(ServerRequestInterface $request, array $parsers): ServerRequestInterface
    {
        if ($request->getParsedBody() !== null) {
            return $request;
        }

        $rawContentType = $request->getHeaderLine('Content-Type');

        $pos = strpos($rawContentType, ';');
        $contentType = $pos !== false ? substr($rawContentType, 0, $pos) : $rawContentType;

        $parsedParams = null;

        if (isset($parsers[$contentType])) {
            $parser = Yii::createObject($parsers[$contentType]);

            if ($parser instanceof RequestParserInterface === false) {
                throw new InvalidConfigException(
                    Message::INVALID_REQUEST_PARSER->getMessage($contentType, RequestParserInterface::class),
                );
            }

            $parsedParams = $parser->parse((string) $request->getBody(), $rawContentType);
        } elseif (isset($parsers['*'])) {
            $parser = Yii::createObject($parsers['*']);

            if ($parser instanceof RequestParserInterface === false) {
                throw new InvalidConfigException(
                    Message::INVALID_FALLBACK_REQUEST_PARSER->getMessage(RequestParserInterface::class),
                );
            }

            $parsedParams = $parser->parse((string) $request->getBody(), $rawContentType);
        } elseif (strcasecmp($contentType, 'application/x-www-form-urlencoded') === 0) {
            $parsedParams = [];
            mb_parse_str((string) $request->getBody(), $parsedParams);
        }

        if ($parsedParams === null || is_array($parsedParams) || is_object($parsedParams)) {
            return $request->withParsedBody($parsedParams);
        }

        return $request;
    }
}
