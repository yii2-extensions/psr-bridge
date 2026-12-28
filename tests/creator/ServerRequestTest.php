<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\creator;

use Closure;
use HttpSoft\Message\Uri as HttpSoftUri;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use ReflectionProperty;
use stdClass;
use yii2\extensions\psrbridge\adapter\ContentStream;
use yii2\extensions\psrbridge\creator\{ServerRequest, Uri};
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\tests\provider\ServerRequestProvider;
use yii2\extensions\psrbridge\tests\support\stub\StreamFactorySpy;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

use function array_keys;
use function str_repeat;

/**
 * Unit tests for the {@see ServerRequest} PSR-7 server request.
 *
 * {@see ServerRequestProvider} for test case data providers.
 */
#[Group('creator')]
final class ServerRequestTest extends TestCase
{
    public function testAttributeWithNullValueIsNotReplacedByDefault(): void
    {
        $request = $this->createRequest();

        self::assertNull(
            $request->getAttribute('null', 'default'),
            "Stored 'null' must win over the default.",
        );
        self::assertSame(
            'default',
            $request->getAttribute('missing', 'default'),
            'Missing attribute must yield the default.',
        );
    }

    public function testBodyIsEmptyByDefault(): void
    {
        $body = new ServerRequest()->getBody();

        self::assertInstanceOf(
            ContentStream::class,
            $body,
            'Default body must need no factory.',
        );
        self::assertSame(
            '',
            (string) $body,
            'Default body must be empty.',
        );
    }

    public function testBodyIsOpenedOnFirstReadAndSharedWithCopies(): void
    {
        $factory = new StreamFactorySpy(HelperFactory::createStreamFactory());

        $request = ServerRequest::fromGlobals($factory, HelperFactory::createUploadedFileFactory());

        $copy = $request->withAttribute('id', 1);

        self::assertFalse(
            $factory->createdFromResource,
            'No stream must be opened before the body is read.',
        );

        $body = $copy->getBody();

        self::assertTrue(
            $factory->createdFromResource,
            'Reading the body must open it with the factory.',
        );
        self::assertSame(
            $body,
            $request->getBody(),
            'Copies must share the stream and its position.',
        );
    }

    /**
     * @param Closure(ServerRequest): ServerRequest $change
     * @param Closure(ServerRequest): mixed $read
     */
    #[DataProviderExternal(ServerRequestProvider::class, 'changes')]
    public function testChangeReturnsCopyAndKeepsOriginal(Closure $change, Closure $read, mixed $expected): void
    {
        $request = $this->createRequest();

        $changed = $change($request);

        self::assertNotSame(
            $request,
            $changed,
            'Change must return another instance.',
        );
        self::assertSame(
            $expected,
            $read($changed),
            'Copy must have the change.',
        );
        self::assertEquals(
            $this->createRequest(),
            $request,
            'Original must stay as it was.',
        );
    }

    public function testConstructorKeepsEveryPart(): void
    {
        $file = HelperFactory::createUploadedFile('a.txt');

        $body = new ContentStream('content');
        $request = new ServerRequest(
            method: 'get it',
            uri: '/path?a=1',
            headers: [
                'X-One' => [
                    'a',
                    ' b ',
                ],
                'x-one' => 'c',
                'X-Int' => 5,
                12 => 'numeric',
            ],
            body: $body,
            protocolVersion: '2.0',
            serverParams: ['A' => 'server'],
            cookieParams: ['a' => 'cookie'],
            queryParams: ['a' => 'query'],
            parsedBody: ['a' => 'body'],
            uploadedFiles: ['a' => ['b' => $file]],
            attributes: ['a' => 'attribute'],
        );

        self::assertSame(
            'get it',
            $request->getMethod(),
            'Method must be kept as received.',
        );
        self::assertSame(
            '/path?a=1',
            $request->getRequestTarget(),
            'Target must come from the URI.',
        );
        self::assertSame(
            [
                'X-One' => [
                    'a',
                    'b',
                    'c',
                ],
                'X-Int' => ['5'],
                12 => ['numeric'],
            ],
            $request->getHeaders(),
            'Names that differ in letter case must be merged, and values trimmed.',
        );
        self::assertSame(
            ['numeric'],
            $request->getHeader('12'),
            'Numeric name must be readable.',
        );
        self::assertSame(
            $body,
            $request->getBody(),
            'Body must be kept.',
        );
        self::assertSame(
            '2.0',
            $request->getProtocolVersion(),
            'Protocol version must be kept.',
        );
        self::assertSame(
            ['A' => 'server'],
            $request->getServerParams(),
            'Server parameters must be kept.',
        );
        self::assertSame(
            ['a' => 'cookie'],
            $request->getCookieParams(),
            'Cookies must be kept.',
        );
        self::assertSame(
            ['a' => 'query'],
            $request->getQueryParams(),
            'Query parameters must be kept.',
        );
        self::assertSame(
            ['a' => 'body'],
            $request->getParsedBody(),
            'Parsed body must be kept.',
        );
        self::assertSame(
            ['a' => ['b' => $file]],
            $request->getUploadedFiles(),
            'Uploaded files must be kept.',
        );
        self::assertSame(
            ['a' => 'attribute'],
            $request->getAttributes(),
            'Attributes must be kept.',
        );
    }

    public function testConstructorSetsHostFromUriOnlyWhenMissing(): void
    {
        $uri = new Uri('http://example.com:8080/path');

        self::assertSame(
            [
                'Host' => ['example.com:8080'],
                'X-One' => ['a'],
            ],
            new ServerRequest(uri: $uri, headers: ['X-One' => 'a'])->getHeaders(),
            'Missing header must be the first one.',
        );
        self::assertSame(
            ['host' => ['given.example']],
            new ServerRequest(uri: $uri, headers: ['host' => 'given.example'])->getHeaders(),
            'Given header must be kept.',
        );
        self::assertSame(
            'example.com',
            new ServerRequest(uri: 'http://example.com/path')->getHeaderLine('Host'),
            'Target in absolute form must give the host.',
        );
    }

    public function testFromGlobalsKeepsHostOfAbsoluteTargetOnlyWithoutHostHeader(): void
    {
        $_SERVER = [
            'REQUEST_URI' => 'http://example.com/path',
            'HTTP_X_ONE' => 'a',
        ];

        self::assertSame(
            [
                'Host' => ['example.com'],
                'X-One' => ['a'],
            ],
            HelperFactory::createRequestFromGlobals()->getHeaders(),
            'Host of the target must stay, as the first header.',
        );

        $_SERVER['HTTP_HOST'] = 'given.example';

        self::assertSame(
            [
                'X-One' => ['a'],
                'Host' => ['given.example'],
            ],
            HelperFactory::createRequestFromGlobals()->getHeaders(),
            'Received header must replace the host of the target.',
        );
    }

    public function testHeaderNameCacheIsUsedAndBounded(): void
    {
        $cache = new ReflectionProperty(ServerRequest::class, 'httpVariables');

        $longest = 'HTTP_' . str_repeat('A', 59);

        $tooLong = "{$longest}A";

        $_SERVER = [
            $longest => 'cached',
            $tooLong => 'not cached',
        ];

        $cache->setValue(
            null,
            [],
        );

        $request = HelperFactory::createRequestFromGlobals();

        self::assertSame(
            [$longest],
            array_keys((array) $cache->getValue()),
            "Names over '64' bytes must be left out.",
        );
        self::assertSame(
            'not cached',
            $request->getHeaderLine(str_repeat('a', 60)),
            'Long name must still be read.',
        );

        $cache->setValue(
            null,
            [
                $longest => [
                    'x-cached',
                    'X-Cached',
                ],
            ],
        );

        self::assertSame(
            'cached',
            HelperFactory::createRequestFromGlobals()->getHeaderLine('X-Cached'),
            'Cached name must be used.',
        );

        $_SERVER = [];

        for ($i = 0; $i < 257; $i++) {
            $_SERVER["HTTP_X_{$i}"] = "value {$i}";
        }

        $cache->setValue(
            null,
            [],
        );

        $request = HelperFactory::createRequestFromGlobals();

        self::assertSame(
            ['HTTP_X_256'],
            array_keys((array) $cache->getValue()),
            "Cache must restart at '256' names.",
        );
        self::assertCount(
            257,
            $request->getHeaders(),
            'Restarting the cache must not lose headers.',
        );
        self::assertSame(
            'value 0',
            $request->getHeaderLine('X-0'),
            'First header must be read.',
        );

        $cache->setValue(
            null,
            [],
        );
    }

    public function testHeaderNameCacheKeepsEveryNameBelowItsLimit(): void
    {
        $cache = new ReflectionProperty(ServerRequest::class, 'httpVariables');

        $cache->setValue(
            null,
            [],
        );

        $_SERVER = [
            'HTTP_X_ONE' => '1',
            'HTTP_X_TWO' => '2',
            'HTTP_X_THREE' => '3',
        ];

        HelperFactory::createRequestFromGlobals();

        self::assertSame(
            ['HTTP_X_ONE', 'HTTP_X_TWO', 'HTTP_X_THREE'],
            array_keys((array) $cache->getValue()),
            'Names must accumulate until the limit is reached.',
        );
    }

    public function testHeadersAcceptEveryByteExceptControlCharacters(): void
    {
        self::assertSame(
            [
                "a\tb",
                "!\x20~\x80\xFF",
                '',
            ],
            new ServerRequest()
                ->withHeader('X-One', ["\ta\tb ", "!\x20~\x80\xFF", " \t"])
                ->getHeader('X-One'),
            'Values must be kept, without the spaces and tabs around them.',
        );
    }

    public function testHeaderValuesFromGlobalsAreTrimmed(): void
    {
        $_SERVER = [
            'HTTP_X_ONE' => " \ta b\t ",
            'CONTENT_TYPE' => "\t text/plain ",
        ];

        $request = HelperFactory::createRequestFromGlobals();

        self::assertSame(
            'a b',
            $request->getHeaderLine('X-One'),
            'Spaces and tabs around a client header value must be removed.',
        );
        self::assertSame(
            'text/plain',
            $request->getHeaderLine('Content-Type'),
            'Spaces and tabs around a server header value must be removed.',
        );
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, list<string>> $expected
     */
    #[DataProviderExternal(ServerRequestProvider::class, 'preservedHosts')]
    public function testHostHeaderFollowsUri(array $headers, string $uri, bool $preserveHost, array $expected): void
    {
        self::assertSame(
            $expected,
            new ServerRequest(headers: $headers)
                ->withUri(new HttpSoftUri($uri), $preserveHost)
                ->getHeaders(),
            'Host header must follow the PSR-7 rules.',
        );
    }

    public function testHostHeaderFollowsUriByDefault(): void
    {
        self::assertSame(
            'new.example',
            new ServerRequest(headers: ['Host' => 'old.example'])
                ->withUri(new HttpSoftUri('http://new.example/'))
                ->getHeaderLine('Host'),
            'Host header must be replaced unless asked to keep it.',
        );
    }

    public function testNumericHeaderNameFromClientIsAccepted(): void
    {
        $_SERVER = ['HTTP_123' => 'value'];

        self::assertSame(
            'value',
            HelperFactory::createRequestFromGlobals()->getHeaderLine('123'),
            'Numeric name is a valid HTTP token.',
        );
    }

    public function testRequestTargetHasSlashWhenUriHasNoPath(): void
    {
        self::assertSame(
            '/?a=1',
            new ServerRequest(uri: 'http://example.com?a=1')->getRequestTarget(),
            'Query string must be kept after the slash.',
        );
        self::assertSame(
            '/',
            new ServerRequest(uri: '')->getRequestTarget(),
            'Empty URI must give a slash.',
        );
    }

    public function testSameValueReturnsSameInstance(): void
    {
        $body = new ContentStream();
        $data = new stdClass();
        $request = new ServerRequest(body: $body, parsedBody: $data);

        self::assertSame(
            $request,
            $request->withBody($body),
            'Same body must need no copy.',
        );
        self::assertSame(
            $request,
            $request->withParsedBody($data),
            'Same parsed body must need no copy.',
        );
        self::assertSame(
            $request,
            $request->withUri($request->getUri()),
            'Same URI must need no copy.',
        );
        self::assertSame(
            'new',
            (string) $request
                ->withBody(new ContentStream('new'))
                ->getBody(),
            'Another body must be set.',
        );
    }

    /**
     * Such targets made the creation of the request fail, or name a host the client did not mean.
     */
    #[DataProviderExternal(ServerRequestProvider::class, 'targetsReadAsPaths')]
    public function testTargetThatStartsWithSlashIsPath(string $target, string $path, string $query): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $target,
        ];

        $request = HelperFactory::createRequestFromGlobals();

        self::assertSame(
            [],
            $request->getHeaders(),
            'Path must not set the host header.',
        );
        self::assertSame(
            '',
            $request->getUri()->getHost(),
            'Path must not name a host.',
        );
        self::assertNull(
            $request->getUri()->getPort(),
            'Path must not name a port.',
        );
        self::assertSame(
            $path,
            $request->getUri()->getPath(),
            'Path must be the whole target.',
        );
        self::assertSame(
            $query,
            $request->getUri()->getQuery(),
            'Query string must be kept.',
        );
    }

    public function testTargetWithColonAndDigitsReachesApplication(): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/missing:80',
        ];

        $app = ApplicationFactory::stateless();

        self::assertSame(
            404,
            $app
                ->handle(HelperFactory::createRequestFromGlobals())
                ->getStatusCode(),
            'Unknown path must be answered by the application.',
        );

        $app->finalize();
    }

    /**
     * @param array<mixed> $arguments
     */
    #[DataProviderExternal(ServerRequestProvider::class, 'invalidConstructorArguments')]
    public function testThrowInvalidArgumentExceptionForConstructorArgument(array $arguments, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            $message,
        );

        // @phpstan-ignore argument.type (the arguments are invalid on purpose.)
        new ServerRequest(...$arguments);
    }

    #[DataProviderExternal(ServerRequestProvider::class, 'invalidHeaderNames')]
    public function testThrowInvalidArgumentExceptionForHeaderName(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::HEADER_NAME_INVALID->getMessage(),
        );

        new ServerRequest()->withHeader($name, 'value');
    }

    #[DataProviderExternal(ServerRequestProvider::class, 'invalidHeaderNames')]
    public function testThrowInvalidArgumentExceptionForHeaderNameFromGlobals(string $name): void
    {
        $_SERVER = ["HTTP_{$name}" => 'value'];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::HEADER_NAME_INVALID->getMessage(),
        );

        HelperFactory::createRequestFromGlobals();
    }

    #[DataProviderExternal(ServerRequestProvider::class, 'invalidHeaderValues')]
    public function testThrowInvalidArgumentExceptionForHeaderValue(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::HEADER_VALUE_INVALID->getMessage(),
        );

        new ServerRequest()->withAddedHeader('X-One', $value);
    }

    #[DataProviderExternal(ServerRequestProvider::class, 'invalidHeaderVariables')]
    public function testThrowInvalidArgumentExceptionForHeaderValueFromGlobals(string $variable): void
    {
        // valid values follow the invalid one in every group of variables, so each value has to be checked.
        $_SERVER = [
            'HTTP_ACCEPT' => '*/*',
            $variable => "a\r\nX-Injected: b",
            'HTTP_X_LAST' => 'valid',
        ] + [
            'CONTENT_LENGTH' => '1',
            'CONTENT_TYPE' => 'text/plain',
            'CONTENT_MD5' => 'valid',
            'REDIRECT_HTTP_AUTHORIZATION' => 'Basic valid',
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::HEADER_VALUE_INVALID->getMessage(),
        );

        HelperFactory::createRequestFromGlobals();
    }

    public function testThrowInvalidArgumentExceptionForHostWithControlCharacter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::HEADER_VALUE_INVALID->getMessage(),
        );

        new ServerRequest()->withUri(new Uri()->withHost("example.com\r\nX-Injected: b"));
    }

    #[DataProviderExternal(ServerRequestProvider::class, 'invalidMethods')]
    public function testThrowInvalidArgumentExceptionForMethod(string $method): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::METHOD_INVALID->getMessage(),
        );

        new ServerRequest()->withMethod($method);
    }

    public function testThrowInvalidArgumentExceptionForParsedBody(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::PARSED_BODY_INVALID->getMessage('string'),
        );

        new ServerRequest()->withParsedBody('a=1');
    }

    public function testThrowInvalidArgumentExceptionForProtocolVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::PROTOCOL_VERSION_UNSUPPORTED->getMessage(),
        );

        new ServerRequest()->withProtocolVersion('HTTP/1.1');
    }

    #[DataProviderExternal(ServerRequestProvider::class, 'whitespace')]
    public function testThrowInvalidArgumentExceptionForRequestTarget(string $target): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::REQUEST_TARGET_INVALID->getMessage(),
        );

        new ServerRequest()->withRequestTarget($target);
    }

    public function testThrowInvalidArgumentExceptionForUploadedFiles(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            Message::UPLOADED_FILES_INVALID->getMessage(UploadedFileInterface::class, 'int'),
        );

        new ServerRequest()->withUploadedFiles(['a' => HelperFactory::createUploadedFile(), 'b' => 5]);
    }

    public function testUriIsParsedOnFirstRead(): void
    {
        $uri = new ReflectionProperty(ServerRequest::class, 'uri');

        $request = $this->createRequest();

        self::assertSame(
            '/path?a=1',
            $uri->getValue($request),
            'Target must not be parsed before it is read.',
        );
        self::assertSame(
            $request->getUri(),
            $request->getUri(),
            'Target must be parsed once.',
        );
    }

    private function createRequest(): ServerRequest
    {
        return new ServerRequest(
            uri: '/path?a=1',
            headers: [
                'X-One' => 'a',
                'X-Two' => '2',
            ],
            parsedBody: ['parsed' => 'yes'],
            attributes: [
                'known' => 'yes',
                'null' => null,
            ],
        );
    }
}
