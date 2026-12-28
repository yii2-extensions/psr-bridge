<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use Closure;
use Psr\Http\Message\UploadedFileInterface;
use stdClass;
use yii2\extensions\psrbridge\creator\ServerRequest;
use yii2\extensions\psrbridge\exception\Message;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\creator\ServerRequestTest} test cases.
 */
final class ServerRequestProvider
{
    /**
     * @return array<string, array{Closure(ServerRequest): ServerRequest, Closure(ServerRequest): mixed, mixed}>
     */
    public static function changes(): array
    {
        return [
            'added header' => [
                static fn(ServerRequest $request): ServerRequest => $request->withAddedHeader('x-one', 'b'),
                static fn(ServerRequest $request): mixed => $request->getHeader('X-One'),
                [
                    'a',
                    'b',
                ],
            ],
            'attribute' => [
                static fn(ServerRequest $request): ServerRequest => $request->withAttribute('id', 7),
                static fn(ServerRequest $request): mixed => $request->getAttribute('id'),
                7,
            ],
            'cookies' => [
                static fn(ServerRequest $request): ServerRequest => $request->withCookieParams(['a' => 'b']),
                static fn(ServerRequest $request): mixed => $request->getCookieParams(),
                ['a' => 'b'],
            ],
            'header' => [
                static fn(ServerRequest $request): ServerRequest => $request->withHeader('X-ONE', 'b'),
                static fn(ServerRequest $request): mixed => $request->getHeaders(),
                [
                    'X-Two' => ['2'],
                    'X-ONE' => ['b'],
                ],
            ],
            'method' => [
                static fn(ServerRequest $request): ServerRequest => $request->withMethod('patch'),
                static fn(ServerRequest $request): mixed => $request->getMethod(),
                'patch',
            ],
            'new header' => [
                static fn(ServerRequest $request): ServerRequest => $request->withAddedHeader('X-New', ['a', 5, 1.5]),
                static fn(ServerRequest $request): mixed => $request->getHeaderLine('x-new'),
                'a,5,1.5',
            ],
            'no attribute' => [
                static fn(ServerRequest $request): ServerRequest => $request->withoutAttribute('known'),
                static fn(ServerRequest $request): mixed => $request->getAttributes(),
                ['null' => null],
            ],
            'no header' => [
                static fn(ServerRequest $request): ServerRequest => $request->withoutHeader('x-one'),
                static fn(ServerRequest $request): mixed => $request->getHeaders(),
                ['X-Two' => ['2']],
            ],
            'no parsed body' => [
                static fn(ServerRequest $request): ServerRequest => $request->withParsedBody(null),
                static fn(ServerRequest $request): mixed => $request->getParsedBody(),
                null,
            ],
            'parsed body' => [
                static fn(ServerRequest $request): ServerRequest => $request->withParsedBody(['a' => 'b']),
                static fn(ServerRequest $request): mixed => $request->getParsedBody(),
                ['a' => 'b'],
            ],
            'protocol version' => [
                static fn(ServerRequest $request): ServerRequest => $request->withProtocolVersion('2'),
                static fn(ServerRequest $request): mixed => $request->getProtocolVersion(),
                '2',
            ],
            'query parameters' => [
                static fn(ServerRequest $request): ServerRequest => $request->withQueryParams(['a' => 'b']),
                static fn(ServerRequest $request): mixed => $request->getQueryParams(),
                ['a' => 'b'],
            ],
            'request target' => [
                static fn(ServerRequest $request): ServerRequest => $request->withRequestTarget('*'),
                static fn(ServerRequest $request): mixed => $request->getRequestTarget(),
                '*',
            ],
            'uploaded files' => [
                static fn(ServerRequest $request): ServerRequest => $request->withUploadedFiles(['a' => []]),
                static fn(ServerRequest $request): mixed => $request->getUploadedFiles(),
                ['a' => []],
            ],
        ];
    }

    /**
     * @return array<string, array{array<mixed>, string}>
     */
    public static function invalidConstructorArguments(): array
    {
        return [
            'header name' => [
                ['headers' => ['X One' => 'a']],
                Message::HEADER_NAME_INVALID->getMessage(),
            ],
            'header value' => [
                ['headers' => ['X-One' => "a\r\nb"]],
                Message::HEADER_VALUE_INVALID->getMessage(),
            ],
            'protocol version' => [
                ['protocolVersion' => '4'],
                Message::PROTOCOL_VERSION_UNSUPPORTED->getMessage(),
            ],
            'target' => [
                ['uri' => 'http:///path'],
                Message::URI_MALFORMED->getMessage(),
            ],
            'uploaded files' => [
                ['uploadedFiles' => ['a' => ['b' => 'file']]],
                Message::UPLOADED_FILES_INVALID->getMessage(UploadedFileInterface::class, 'string'),
            ],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidHeaderNames(): array
    {
        return [
            'colon' => ['X:One'],
            'empty' => [''],
            'line feed at the end' => ["X-One\n"],
            'non-ASCII' => ["X-\xC3\xA9"],
            'parenthesis' => ['X(One)'],
            'space' => ['X One'],
        ];
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidHeaderValues(): array
    {
        return [
            'bool' => [true],
            'carriage return' => ["a\rb"],
            'delete' => ["a\x7F"],
            'empty array' => [[]],
            'escape' => ["\x1Ba"],
            'first control character' => ["a\x00b"],
            'line feed' => ["a\nb"],
            'line feed at the end' => ["a\n"],
            'nested array' => [[['a']]],
            'null' => [null],
            'object' => [new stdClass()],
            'one invalid value in an array' => [
                [
                    'a',
                    "b\n",
                    'c',
                ],
            ],
            'unit separator' => ["a\x1F"],
            'vertical tab' => ["a\x0B"],
        ];
    }

    /**
     * Server parameters that hold a header value.
     *
     * @return array<string, array{string}>
     */
    public static function invalidHeaderVariables(): array
    {
        return [
            'CONTENT_LENGTH' => ['CONTENT_LENGTH'],
            'CONTENT_TYPE' => ['CONTENT_TYPE'],
            'HTTP_X_ONE' => ['HTTP_X_ONE'],
            'REDIRECT_HTTP_AUTHORIZATION' => ['REDIRECT_HTTP_AUTHORIZATION'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidMethods(): array
    {
        return [
            'empty' => [''],
            'line feed at the end' => ["GET\n"],
            'space' => ['GET /'],
        ];
    }

    /**
     * Host and `preserveHost` cases: headers, URI, whether the host is preserved, and the resulting headers.
     *
     * @return array<string, array{array<string, string>, string, bool, array<string, list<string>>}>
     */
    public static function preservedHosts(): array
    {
        return [
            'added first when missing' => [
                ['X-One' => 'a'],
                'http://new.example',
                false,
                [
                    'Host' => ['new.example'],
                    'X-One' => ['a'],
                ],
            ],
            'added when missing and preserved' => [
                [],
                'http://new.example:8080',
                true,
                ['Host' => ['new.example:8080']],
            ],
            'kept when preserved' => [
                ['Host' => 'old.example'],
                'http://new.example',
                true,
                ['Host' => ['old.example']],
            ],
            'kept when the URI has no host' => [
                ['Host' => 'old.example'],
                '/path',
                false,
                ['Host' => ['old.example']],
            ],
            'missing when the URI has no host' => [
                [],
                '/path',
                true,
                [],
            ],
            'replaced under the given name' => [
                [
                    'X-One' => 'a',
                    'HOST' => 'old.example',
                ],
                'https://new.example:443',
                false,
                [
                    'HOST' => ['new.example'],
                    'X-One' => ['a'],
                ],
            ],
            'replaced when empty and preserved' => [
                ['Host' => ''],
                'http://new.example',
                true,
                ['Host' => ['new.example']],
            ],
        ];
    }

    /**
     * Targets the client can send that `parse_url()` misreads or rejects, with the resulting path and query string.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function targetsReadAsPaths(): array
    {
        return [
            'colon and digits at the end' => [
                '/foo:80',
                '/foo:80',
                '',
            ],
            'colon and digits before a slash' => [
                '/x:1/y?a=1',
                '/x:1/y',
                'a=1',
            ],
            'colon and digits out of the port range' => [
                '/foo:99999',
                '/foo:99999',
                '',
            ],
            'control character' => [
                "/a\x01b",
                '/a%01b',
                '',
            ],
            'host-like segment' => [
                '//example.com/admin',
                '/example.com/admin',
                '',
            ],
            'slashes only' => [
                '//',
                '/',
                '',
            ],
            'slashes to encode' => ["//\xC3\xA9?q=\xC3\xA9#top", '/%C3%A9', 'q=%C3%A9'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function whitespace(): array
    {
        return [
            'line feed' => ["/a\nb"],
            'space' => ['/a b'],
            'tab at the end' => ["/a\t"],
        ];
    }
}
