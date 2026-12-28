<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\adapter;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use Psr\Http\Message\ServerRequestInterface;
use stdClass;
use yii\base\InvalidConfigException;
use yii\web\{JsonParser, RequestParserInterface};
use yii2\extensions\psrbridge\adapter\ServerRequestAdapter;
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\http\Request;
use yii2\extensions\psrbridge\tests\provider\RequestProvider;
use yii2\extensions\psrbridge\tests\support\{HelperFactory, TestCase};

/**
 * Unit tests for {@see Request} request-data handling with the PSR-7 adapter.
 *
 * {@see RequestProvider} for test case data providers.
 */
#[Group('adapter')]
final class ServerRequestAdapterTest extends TestCase
{
    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testHandlesUnconfiguredParsersGracefully(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/items',
                ['Content-Type' => 'application/json'],
            )->withBody(HelperFactory::createStream()),
        );

        self::assertNull(
            $request->getPsr7Request()->getParsedBody(),
            "PSR-7 request parsed body should be 'null' when 'parsers' property is not configured.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testParsedBodyIsNullWhenContentTypeIsEmptyString(): void
    {
        $jsonData = '{"action":"create","item":"product"}';

        $stream = HelperFactory::createStream();

        $stream->write($jsonData);

        $request = new Request();

        $request->parsers = ['application/json' => JsonParser::class];

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/items',
                ['Content-Type' => ''],
            )->withBody($stream),
        );

        self::assertEmpty(
            $request->getPsr7Request()->getHeaderLine('Content-Type'),
            "PSR-7 request 'Content-Type' header should be an empty string.",
        );
        self::assertNull(
            $request->getPsr7Request()->getParsedBody(),
            "PSR-7 request parsed body should be 'null' when 'Content-Type' header is empty.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testParsedBodyIsNullWhenContentTypeMissing(): void
    {
        $jsonData = '{"action":"create","item":"product"}';

        $stream = HelperFactory::createStream();

        $stream->write($jsonData);

        $request = new Request();

        $request->parsers = ['application/json' => JsonParser::class];

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/items',
            )->withBody($stream),
        );

        self::assertNull(
            $request->getPsr7Request()->getParsedBody(),
            "PSR-7 request parsed body should be 'null' when 'Content-Type' header is missing.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testParsedBodyIsNullWhenParsersArrayIsEmpty(): void
    {
        $jsonData = '{"action":"create","item":"product"}';

        $stream = HelperFactory::createStream();

        $stream->write($jsonData);

        $request = new Request();

        $request->parsers = [];

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/items',
                ['Content-Type' => 'application/json'],
            )->withBody($stream),
        );

        self::assertSame(
            'application/json',
            $request->getPsr7Request()->getHeaderLine('Content-Type'),
            "PSR-7 request 'Content-Type' header should be 'application/json'.",
        );
        self::assertNull(
            $request->getPsr7Request()->getParsedBody(),
            "PSR-7 request parsed body should remain 'null' when parsers array is empty.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testParsesBodyFromNonRewindedStream(): void
    {
        $jsonContent = '{"name": "test", "value": 123}';

        $stream = HelperFactory::createStream();

        $stream->write($jsonContent);
        $stream->getContents();

        $request = new Request();

        $request->parsers = ['application/json' => JsonParser::class];

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/items',
                ['Content-Type' => 'application/json'],
            )->withBody($stream),
        );

        self::assertSame(
            [
                'name' => 'test',
                'value' => 123,
            ],
            $request->getPsr7Request()->getParsedBody(),
            'PSR-7 request parsed body should match the expected array structure from JSON stream.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testParsesBodyFromStreamWhenParsedBodyIsNull(): void
    {
        $jsonData = '{"action":"create","item":"product"}';

        $stream = HelperFactory::createStream();

        $stream->write($jsonData);

        $request = new Request();

        $request->parsers = ['application/json' => JsonParser::class];

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/items',
                ['Content-Type' => 'application/json'],
            )->withBody($stream),
        );

        self::assertSame(
            'application/json',
            $request->getPsr7Request()->getHeaderLine('Content-Type'),
            "PSR-7 request 'Content-Type' header should be 'application/json'.",
        );
        self::assertSame(
            [
                'action' => 'create',
                'item' => 'product',
            ],
            $request->getPsr7Request()->getParsedBody(),
            'PSR-7 request parsed body should match the expected array structure from JSON stream.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testPreservesExistingParsedBodyWithoutReparsing(): void
    {
        $existingParsedBody = [
            'username' => 'john_doe',
            'email' => 'john@example.com',
            'data' => ['nested' => 'value'],
        ];

        $request = new Request();

        $request->parsers = ['application/json' => JsonParser::class];

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/users',
                ['Content-Type' => 'application/json'],
                $existingParsedBody,
            ),
        );

        self::assertSame(
            'application/json',
            $request->getPsr7Request()->getHeaderLine('Content-Type'),
            "PSR-7 request 'Content-Type' header should be 'application/json'.",
        );
        self::assertSame(
            $existingParsedBody,
            $request->getPsr7Request()->getParsedBody(),
            'PSR-7 request parsed body should remain unchanged when it was already set.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnBodyParamsWithMethodParamRemoved(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/test',
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                [
                    'key1' => 'value1',
                    'key2' => 'value2',
                    '_method' => 'PUT',
                ],
            ),
        );

        $bodyParams = $request->getBodyParams();

        self::assertIsArray(
            $bodyParams,
            'Body parameters should be returned as an array when method parameter is present.',
        );
        self::assertArrayNotHasKey(
            '_method',
            $bodyParams,
            "Method parameter '_method' should be removed from body parameters.",
        );
        self::assertArrayHasKey(
            'key1',
            $bodyParams,
            "Body parameters should contain the key 'key1' after method parameter removal.",
        );
        self::assertSame(
            'value1',
            $bodyParams['key1'] ?? null,
            "Body parameter 'key1' should have the expected value after method parameter removal.",
        );
        self::assertArrayHasKey(
            'key2',
            $bodyParams,
            "Body parameters should contain the key 'key2' after method parameter removal.",
        );
        self::assertSame(
            'value2',
            $bodyParams['key2'] ?? null,
            "Body parameter 'key2' should have the expected value after method parameter removal.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnEmptyQueryParamsWhenAdapterIsSet(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/products',
            ),
        );

        self::assertEmpty(
            $request->getQueryParams(),
            'Query parameters should be empty when PSR-7 request has no query string.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnEmptyQueryStringWhenAdapterIsSetWithNoQuery(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/test',
            ),
        );

        self::assertEmpty(
            $request->getQueryString(),
            'Query string should be empty when no query parameters are present.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnHttpMethodFromAdapterWhenAdapterIsSet(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/test',
            ),
        );

        self::assertSame(
            'POST',
            $request->getMethod(),
            'HTTP method should be returned from adapter when adapter is set.',
        );
    }

    public function testReturnHttpMethodFromAdapterWithBodyAndHeaderOverrides(): void
    {
        $adapter = new ServerRequestAdapter(
            HelperFactory::createRequest(
                'POST',
                '/test',
                ['X-Http-Method-Override' => 'DELETE'],
            )->withParsedBody(['_method' => 'put']),
        );

        self::assertSame(
            'PUT',
            $adapter->getMethod(),
            'Body override must take precedence over the header.',
        );
        self::assertSame(
            'DELETE',
            $adapter->getMethod('custom_method'),
            'Header override must apply when the body lacks the method parameter.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnHttpMethodWithBodyOverrideAndLowerCaseMethodsWhenAdapterIsSet(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'post',
                '/test',
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                [
                    '_method' => 'put',
                    'data' => 'value',
                ],
            ),
        );

        self::assertSame(
            'PUT',
            $request->getMethod(),
            'HTTP method should be overridden by body parameter when adapter is set.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnHttpMethodWithBodyOverrideWhenAdapterIsSet(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/test',
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                [
                    '_method' => 'PUT',
                    'data' => 'value',
                ],
            ),
        );

        self::assertSame(
            'PUT',
            $request->getMethod(),
            'HTTP method should be overridden by body parameter when adapter is set.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnHttpMethodWithCustomMethodParamWhenAdapterIsSet(): void
    {
        $request = new Request();

        $request->methodParam = 'custom_method';

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/test',
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                [
                    'custom_method' => 'PATCH',
                    'data' => 'value',
                ],
            ),
        );

        self::assertSame(
            'PATCH',
            $request->getMethod(),
            'HTTP method should be overridden by custom method parameter when adapter is set.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnHttpMethodWithHeaderOverrideSurroundedByWhitespace(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/test',
            ),
        );

        $request->getHeaders()->set('X-Http-Method-Override', " put\t");

        self::assertSame(
            'PUT',
            $request->getMethod(),
            'Surrounding spaces and tabs must be ignored.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnHttpMethodWithHeaderOverrideWhenAdapterIsSet(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/test',
                ['X-Http-Method-Override' => 'DELETE'],
            ),
        );

        self::assertSame(
            'DELETE',
            $request->getMethod(),
            'HTTP method should be overridden by header when adapter is set.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnHttpMethodWithLowercaseHeaderOverrideWhenAdapterIsSet(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/test',
                ['X-Http-Method-Override' => 'patch'],
            ),
        );

        self::assertSame(
            'PATCH',
            $request->getMethod(),
            'HTTP method header override should be normalized to uppercase when adapter is set.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnHttpMethodWithoutOverrideWhenAdapterIsSet(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/test',
            ),
        );

        self::assertSame(
            'GET',
            $request->getMethod(),
            'HTTP method should return original method when no override is present and adapter is set.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(RequestProvider::class, 'safeHeaderOverrides')]
    public function testReturnOriginalHttpMethodWithSafeHeaderOverrideWhenAdapterIsSet(string $overrideMethod): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/test',
                ['X-Http-Method-Override' => $overrideMethod],
            ),
        );

        self::assertSame(
            'POST',
            $request->getMethod(),
            'HTTP method safe header override should be ignored when adapter is set.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnParsedBodyArrayWhenAdapterIsSet(): void
    {
        $parsedBodyData = [
            'name' => 'John',
            'email' => 'john@example.com',
            'age' => 30,
        ];

        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/users',
                ['Content-Type' => 'application/json'],
                $parsedBodyData,
            ),
        );

        $result = $request->getParsedBody();

        self::assertIsArray(
            $result,
            'Parsed body should return an array when PSR-7 request contains array data.',
        );
        self::assertSame(
            $parsedBodyData,
            $result,
            'Parsed body should match the original data from PSR-7 request.',
        );
        self::assertArrayHasKey(
            'name',
            $result,
            "Parsed body should contain the 'name' field.",
        );
        self::assertSame(
            'John',
            $result['name'],
            "'name' field should match the expected value.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnParsedBodyNullWhenAdapterIsSetWithNullBody(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/api/users',
            ),
        );

        self::assertNull(
            $request->getParsedBody(),
            "Parsed body should return 'null' when PSR-7 request has no parsed body.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnParsedBodyObjectWhenAdapterIsSet(): void
    {
        $parsedBodyObject = (object) [
            'title' => 'Test Article',
            'content' => 'Article content',
        ];

        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'PUT',
                '/api/articles/1',
                ['Content-Type' => 'application/json'],
                $parsedBodyObject,
            ),
        );

        $result = $request->getParsedBody();

        self::assertIsObject(
            $result,
            'Parsed body should return an object when PSR-7 request contains object data.',
        );
        self::assertSame(
            $parsedBodyObject,
            $result,
            'Parsed body object should match the original object from PSR-7 request.',
        );
        self::assertSame(
            'Test Article',
            $result->title,
            "Object 'title' property should match the expected value.",
        );
        self::assertSame(
            'Article content',
            $result->content,
            "Object 'content' property should match the expected value.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnPsr7RequestInstanceWhenAdapterIsSet(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/test',
            ),
        );

        self::assertInstanceOf(
            ServerRequestInterface::class,
            $request->getPsr7Request(),
            'Should return a ' . ServerRequestInterface::class . ' instance when the PSR-7 adapter is set.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnQueryParamsWhenAdapterIsSet(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/products?category=electronics&price=500&sort=desc',
            ),
        );

        $queryParams = $request->getQueryParams();

        self::assertArrayHasKey(
            'category',
            $queryParams,
            "Query parameters should contain the key 'category' when present in the PSR-7 request URI.",
        );
        self::assertSame(
            'electronics',
            $queryParams['category'] ?? null,
            "Query parameter 'category' should have the expected value from the PSR-7 request URI.",
        );
        self::assertArrayHasKey(
            'price',
            $queryParams,
            "Query parameters should contain the key 'price' when present in the PSR-7 request URI.",
        );
        self::assertSame(
            '500',
            $queryParams['price'] ?? null,
            "Query parameter 'price' should have the expected value from the PSR-7 request URI.",
        );
        self::assertArrayHasKey(
            'sort',
            $queryParams,
            "Query parameters should contain the key 'sort' when present in the PSR-7 request URI.",
        );
        self::assertSame(
            'desc',
            $queryParams['sort'] ?? null,
            "Query parameter 'sort' should have the expected value from the PSR-7 request URI.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(RequestProvider::class, 'getQueryString')]
    public function testReturnQueryStringWhenAdapterIsSet(string $queryString, string $expectedString): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                "/test?{$queryString}",
            ),
        );

        self::assertSame(
            $expectedString,
            $request->getQueryString(),
            "Query string should match the expected value for: '{$queryString}'.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnRawBodyFromAdapterWhenAdapterIsSet(): void
    {
        $bodyContent = '{"name":"John","email":"john@example.com","message":"Hello World"}';

        $stream = HelperFactory::createStream();

        $stream->write($bodyContent);

        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/contact',
            )->withBody($stream),
        );

        self::assertSame(
            $bodyContent,
            $request->getRawBody(),
            'Raw body should return the exact content from the PSR-7 request body when adapter is set.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnRawBodyWhenAdapterIsSetWithEmptyBody(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/test',
            ),
        );

        self::assertEmpty(
            $request->getRawBody(),
            'Raw body should return empty string when PSR-7 request has no body content.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(RequestProvider::class, 'getUrl')]
    public function testReturnUrlFromAdapterWhenAdapterIsSet(string $url, string $expectedUrl): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                $url,
            ),
        );

        self::assertSame(
            $expectedUrl,
            $request->getUrl(),
            "URL should match the expected value for: {$url}.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testScalarParsedBodyFromParserIsIgnored(): void
    {
        $stream = HelperFactory::createStream();

        $stream->write('false');

        $request = new Request();

        $request->parsers = ['application/json' => JsonParser::class];

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/items',
                ['Content-Type' => 'application/json; charset=UTF-8'],
            )->withBody($stream),
        );

        self::assertNull(
            $request->getPsr7Request()->getParsedBody(),
            "PSR-7 request parsed body should remain 'null' when parser returns a scalar value.",
        );
        self::assertSame(
            [],
            $request->getBodyParams(),
            'Body parameters should fallback to an empty array when parser returns a scalar value.',
        );
    }

    public function testThrowInvalidConfigExceptionWhenContentTypeParserIsInvalid(): void
    {
        $request = new Request();

        $request->parsers = ['application/json' => stdClass::class];

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            Message::INVALID_REQUEST_PARSER->getMessage('application/json', RequestParserInterface::class),
        );

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/items',
                ['Content-Type' => 'application/json; charset=UTF-8'],
            ),
        );
    }

    public function testThrowInvalidConfigExceptionWhenFallbackParserIsInvalid(): void
    {
        $request = new Request();

        $request->parsers = ['*' => stdClass::class];

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            Message::INVALID_FALLBACK_REQUEST_PARSER->getMessage(RequestParserInterface::class),
        );

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'POST',
                '/api/items',
                ['Content-Type' => 'application/json'],
            ),
        );
    }
}
