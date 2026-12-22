<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http;

use Closure;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, TestWith};
use stdClass;
use Yii;
use yii\base\InvalidConfigException;
use yii\web\{BadRequestHttpException, JsonParser, NotFoundHttpException};
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\http\{Request, UploadedFile};
use yii2\extensions\psrbridge\tests\provider\RequestProvider;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};
use yii2\extensions\psrbridge\tests\support\stub\UrlManagerSpy;

use function array_filter;
use function str_starts_with;

/**
 * Unit tests for {@see Request} HTTP request handling behavior.
 *
 * {@see RequestProvider} for test case data providers.
 */
#[Group('http')]
final class RequestTest extends TestCase
{
    /**
     * @param string[] $trustedHosts
     */
    #[DataProviderExternal(RequestProvider::class, 'alreadyResolvedIp')]
    public function testAlreadyResolvedIp(
        string $remoteAddress,
        string $xForwardedFor,
        string $xForwardedProto,
        array $trustedHosts,
        string $expectedRemoteAddress,
        string $expectedUserIp,
        bool $expectedIsSecureConnection,
    ): void {
        $_SERVER = [
            'HTTP_X_FORWARDED_FOR' => $xForwardedFor,
            'HTTP_X_FORWARDED_PROTO' => $xForwardedProto,
            'REMOTE_ADDR' => $remoteAddress,
        ];

        $request = new Request(
            [
                'trustedHosts' => $trustedHosts,
                'ipHeaders' => [],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expectedRemoteAddress,
            $request->remoteIP,
            'Remote IP fail!.',
        );
        self::assertSame(
            $expectedUserIp,
            $request->userIP,
            'User IP fail!.',
        );
        self::assertSame(
            $expectedIsSecureConnection,
            $request->isSecureConnection,
            'Secure connection fail!.',
        );
    }

    public function testCsrfHeaderValidation(): void
    {
        ApplicationFactory::web();

        $request = new Request();

        $request->validateCsrfHeaderOnly = true;
        $request->enableCsrfValidation = true;

        // only accept valid header on unsafe requests
        foreach (['GET', 'HEAD', 'POST'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            $request->headers->remove(Request::CSRF_HEADER);

            self::assertFalse(
                $request->validateCsrfToken(),
                'CSRF token validation should fail when the CSRF header is missing for unsafe HTTP methods.',
            );

            $request->headers->add(Request::CSRF_HEADER, '');

            self::assertTrue(
                $request->validateCsrfToken(),
                'CSRF token validation should pass when the CSRF header is present for unsafe HTTP methods.',
            );
        }

        // accept no value on other requests
        foreach (['DELETE', 'PATCH', 'PUT', 'OPTIONS'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            self::assertTrue(
                $request->validateCsrfToken(),
                'CSRF token validation should pass for safe HTTP methods regardless of CSRF header.',
            );
        }

        $this->closeApplication();
    }

    /**
     * @see https://github.com/yiisoft/yii2/issues/14542
     */
    public function testCsrfTokenContainsASCIIOnly(): void
    {
        ApplicationFactory::web();

        $request = new Request();

        $request->enableCsrfCookie = false;

        $token = $request->getCsrfToken();

        self::assertNotNull(
            $token,
            'CSRF token should not be null after generation.',
        );
        self::assertMatchesRegularExpression(
            '~[-_=a-z0-9]~i',
            $token,
            "CSRF token should only contain ASCII characters ('a-z', '0-9', '-', '_', '=').",
        );

        $this->closeApplication();
    }

    /**
     * Test CSRF token validation by POST param.
     */
    public function testCsrfTokenHeader(): void
    {
        ApplicationFactory::web();

        $request = new Request();

        $request->enableCsrfCookie = false;

        $token = $request->getCsrfToken();

        // accept no value on GET request
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $_POST[$request->methodParam] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            self::assertTrue(
                $request->validateCsrfToken(),
                "CSRF token validation should pass for safe HTTP methods ('GET', 'HEAD', 'OPTIONS') even if no token "
                . 'is provided.',
            );
        }

        // only accept valid token on POST
        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            unset($_POST[$request->methodParam]);

            $_SERVER['REQUEST_METHOD'] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            $request->setBodyParams([]);
            $request->headers->remove(Request::CSRF_HEADER);

            self::assertFalse(
                $request->validateCsrfToken(),
                "CSRF token validation should fail for unsafe HTTP methods ('POST', 'PUT', 'DELETE') if no token is "
                . 'provided.',
            );
            self::assertNotNull(
                $token,
                "CSRF token should not be 'null' after generation.",
            );

            $request->headers->add(Request::CSRF_HEADER, $token);

            self::assertTrue(
                $request->validateCsrfToken(),
                "CSRF token validation should pass for unsafe HTTP methods ('POST', 'PUT', 'DELETE') if a valid "
                . 'token is provided in the header.',
            );
        }

        $this->closeApplication();
    }

    /**
     * Test CSRF token validation by POST param.
     */
    public function testCsrfTokenPost(): void
    {
        ApplicationFactory::web();

        $request = new Request();

        $request->enableCsrfCookie = false;

        $token = $request->getCsrfToken();

        // accept no value on GET request
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $_POST[$request->methodParam] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            self::assertTrue(
                $request->validateCsrfToken(),
                "CSRF token validation should pass for safe HTTP methods ('GET', 'HEAD', 'OPTIONS') even if no token "
                . "is provided in 'POST' params.",
            );
        }

        // only accept valid token on POST
        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            unset($_POST[$request->methodParam]);

            $_SERVER['REQUEST_METHOD'] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            $request->setBodyParams([]);

            self::assertFalse(
                $request->validateCsrfToken(),
                "CSRF token validation should fail for unsafe HTTP methods ('POST', 'PUT', 'DELETE') if no token is "
                . "provided in 'POST' params.",
            );

            $request->setBodyParams([$request->csrfParam => $token]);

            self::assertTrue(
                $request->validateCsrfToken(),
                "CSRF token validation should pass for unsafe HTTP methods ('POST', 'PUT', 'DELETE') if a valid "
                . "token is provided in 'POST' params.",
            );
        }

        $this->closeApplication();
    }

    public function testCsrfTokenValidation(): void
    {
        ApplicationFactory::web();

        $request = new Request();

        $request->enableCsrfCookie = false;

        $token = $request->getCsrfToken();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        // accept any value if CSRF validation is disabled
        $request->enableCsrfValidation = false;

        self::assertTrue(
            $request->validateCsrfToken($token),
            'CSRF token validation should pass for any value if CSRF validation is disabled.',
        );
        self::assertTrue(
            $request->validateCsrfToken($token . 'a'),
            'CSRF token validation should pass for any value if CSRF validation is disabled.',
        );
        self::assertTrue(
            $request->validateCsrfToken(),
            "CSRF token validation should pass for 'null' value if CSRF validation is disabled.",
        );

        // enable validation
        $request->enableCsrfValidation = true;

        // accept any value on GET request
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $_POST[$request->methodParam] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            self::assertTrue(
                $request->validateCsrfToken($token),
                "CSRF token validation should pass for valid token on safe HTTP methods ('GET', 'HEAD', 'OPTIONS').",
            );
            self::assertTrue(
                $request->validateCsrfToken($token . 'a'),
                "CSRF token validation should pass for any value on safe HTTP methods ('GET', 'HEAD', 'OPTIONS').",
            );
            self::assertTrue(
                $request->validateCsrfToken(),
                "CSRF token validation should pass for 'null' value on safe HTTP methods ('GET', 'HEAD', 'OPTIONS').",
            );
        }

        // only accept valid token on POST
        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $_POST[$request->methodParam] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            self::assertTrue(
                $request->validateCsrfToken($token),
                "CSRF token validation should pass for valid token on unsafe HTTP methods ('POST', 'PUT', 'DELETE').",
            );
            self::assertFalse(
                $request->validateCsrfToken($token . 'a'),
                "CSRF token validation should fail for invalid token on unsafe HTTP methods ('POST', 'PUT', 'DELETE').",
            );
            self::assertFalse(
                $request->validateCsrfToken(),
                "CSRF token validation should fail for 'null' value on unsafe HTTP methods ('POST', 'PUT', 'DELETE').",
            );
        }

        $this->closeApplication();
    }

    public function testCustomHeaderCsrfHeaderValidation(): void
    {
        ApplicationFactory::web();

        $request = new Request();

        $request->csrfHeader = 'X-JGURDA';
        $request->validateCsrfHeaderOnly = true;
        $request->enableCsrfValidation = true;

        // only accept valid header on unsafe requests
        foreach (['GET', 'HEAD', 'POST'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            $request->headers->remove('X-JGURDA');

            self::assertFalse(
                $request->validateCsrfToken(),
                'CSRF token validation should fail when the custom CSRF header is missing for unsafe HTTP methods.',
            );

            $request->headers->add('X-JGURDA', '');

            self::assertTrue(
                $request->validateCsrfToken(),
                'CSRF token validation should pass when the custom CSRF header is present for unsafe HTTP methods.',
            );
        }

        $this->closeApplication();
    }

    public function testCustomSafeMethodsCsrfTokenValidation(): void
    {
        ApplicationFactory::web();

        $request = new Request();

        $request->csrfTokenSafeMethods = ['OPTIONS'];
        $request->enableCsrfCookie = false;
        $request->enableCsrfValidation = true;

        $token = $request->getCsrfToken();

        // accept any value on custom safe request
        $_SERVER['REQUEST_METHOD'] = 'OPTIONS';

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertTrue(
            $request->validateCsrfToken($token),
            "CSRF token validation should pass for valid token on custom safe HTTP methods ('OPTIONS').",
        );
        self::assertTrue(
            $request->validateCsrfToken($token . 'a'),
            "CSRF token validation should pass for any value on custom safe HTTP methods ('OPTIONS').",
        );
        self::assertTrue(
            $request->validateCsrfToken(),
            "CSRF token validation should pass for 'null' value on custom safe HTTP methods ('OPTIONS').",
        );
        self::assertTrue(
            $request->validateCsrfToken(),
            "CSRF token validation should pass when no token is provided on custom safe HTTP methods ('OPTIONS').",
        );

        // only accept valid token on other requests
        foreach (['GET', 'HEAD', 'POST'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            self::assertTrue(
                $request->validateCsrfToken($token),
                "CSRF token validation should pass for valid token on HTTP methods ('GET', 'HEAD', 'POST').",
            );
            self::assertFalse(
                $request->validateCsrfToken($token . 'a'),
                "CSRF token validation should fail for invalid token on HTTP methods ('GET', 'HEAD', 'POST').",
            );
            self::assertFalse(
                $request->validateCsrfToken(),
                "CSRF token validation should fail for 'null' value on HTTP methods ('GET', 'HEAD', 'POST').",
            );
            self::assertFalse(
                $request->validateCsrfToken(),
                "CSRF token validation should fail when no token is provided on HTTP methods ('GET', 'HEAD', 'POST').",
            );
        }

        $this->closeApplication();
    }

    public function testCustomUnsafeMethodsCsrfHeaderValidation(): void
    {
        ApplicationFactory::web();

        $request = new Request();

        $request->csrfHeaderUnsafeMethods = ['POST'];
        $request->validateCsrfHeaderOnly = true;
        $request->enableCsrfValidation = true;

        // only accept valid custom header on unsafe requests
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        $request->headers->remove(Request::CSRF_HEADER);

        self::assertFalse(
            $request->validateCsrfToken(),
            "CSRF token validation should fail when the custom header is missing for unsafe HTTP methods ('POST').",
        );

        $request->headers->add(Request::CSRF_HEADER, '');

        self::assertTrue(
            $request->validateCsrfToken(),
            "CSRF token validation should pass when the custom header is present for unsafe HTTP methods ('POST').",
        );

        // accept no value on other requests
        foreach (['GET', 'HEAD'] as $method) {
            $_SERVER['REQUEST_METHOD'] = $method;

            $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

            $request->headers->remove(Request::CSRF_HEADER);

            self::assertTrue(
                $request->validateCsrfToken(),
                "CSRF token validation should pass for safe HTTP methods ('GET', 'HEAD') regardless of custom header "
                . 'presence.',
            );
        }

        $this->closeApplication();
    }

    public function testForwardedNotTrusted(): void
    {
        $_SERVER = [
            'HTTP_FORWARDED' => 'for=8.8.8.8;host=spoofed.host;proto=https',
            'HTTP_HOST' => 'example.com',
            'HTTP_X_FORWARDED_FOR' => '10.0.0.1',
            'HTTP_X_FORWARDED_HOST' => 'yiiframework.com',
            'HTTP_X_FORWARDED_PROTO' => 'http',
            'REMOTE_ADDR' => '192.168.10.10',
        ];

        $request = new Request(
            [
                'trustedHosts' => [
                    '192.168.10.0/24',
                    '192.168.20.0/24',
                ],
                'secureHeaders' => [
                    'X-Forwarded-For',
                    'X-Forwarded-Host',
                    'X-Forwarded-Proto',
                ],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            '10.0.0.1',
            $request->userIP,
            'User IP fail!.',
        );
        self::assertSame(
            'http://yiiframework.com',
            $request->hostInfo,
            'Host info fail!.',
        );
    }

    public function testGetAuthCredentialsWithNoAuthenticationData(): void
    {
        unset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']);

        // test when no authentication data is available at all
        $_SERVER = array_filter(
            $_SERVER,
            static fn(string $key): bool => str_starts_with($key, 'HTTP_AUTHORIZATION') === false
            && str_starts_with($key, 'REDIRECT_HTTP_AUTHORIZATION') === false,
            ARRAY_FILTER_USE_KEY,
        );

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            [null, null],
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should return ['null', 'null'] when no authentication data is available.",
        );

        // test when Authorization header is present but not basic auth
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9';

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            [null, null],
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should return ['null', 'null'] when 'Authorization' header is not basic "
            . 'authentication.',
        );

        // test when Authorization header is empty
        $_SERVER['HTTP_AUTHORIZATION'] = '';

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            [null, null],
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should return ['null', 'null'] when 'Authorization' header is empty.",
        );

        // test when Authorization header contains only basic without credentials
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic';

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            [null, null],
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should return ['null', 'null'] when 'Authorization' header contains only basic "
            . 'without credentials.',
        );
    }

    public function testGetBodyParam(): void
    {
        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequest('POST', '/'));

        $request->setBodyParams(
            [
                'someParam' => 'some value',
                'param.dot' => 'value.dot',
            ],
        );

        self::assertSame(
            'value.dot',
            $request->getBodyParam('param.dot'),
            "'getBodyParam()' should return the correct value for a parameter with a dot in its name.",
        );
        self::assertNull(
            $request->getBodyParam('unexisting'),
            "'getBodyParam()' should return 'null' for a non-existing parameter.",
        );
        self::assertSame(
            'default',
            $request->getBodyParam('unexisting', 'default'),
            "'getBodyParam()' should return the default value when the parameter does not exist.",
        );

        // @see https://github.com/yiisoft/yii2/issues/14135
        $bodyParams = new stdClass();

        $bodyParams->someParam = 'some value';
        $bodyParams->{'param.dot'} = 'value.dot';

        $request->setBodyParams($bodyParams);

        self::assertSame(
            'some value',
            $request->getBodyParam('someParam'),
            "'getBodyParam()' should return the correct value for an existing parameter in 'stdClass'.",
        );
        self::assertSame(
            'value.dot',
            $request->getBodyParam('param.dot'),
            "'getBodyParam()' should return the correct value for a parameter with a dot in its name in 'stdClass'.",
        );
        self::assertNull(
            $request->getBodyParam('unexisting'),
            "'getBodyParam()' should return 'null' for a non-existing parameter in 'stdClass'.",
        );
        self::assertSame(
            'default',
            $request->getBodyParam('unexisting', 'default'),
            "'getBodyParam()' should return the default value when the parameter does not exist in 'stdClass'.",
        );
    }

    /**
     * @param array<string, mixed> $expected
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(RequestProvider::class, 'getBodyParams')]
    public function testGetBodyParams(string $contentType, string $rawBody, array $expected): void
    {
        $request = new Request();

        $request->parsers = [
            'application/json' => JsonParser::class,
            'application/javascript' => JsonParser::class,
        ];

        $body = HelperFactory::createStream();

        $body->write($rawBody);

        $request->setPsr7Request(
            HelperFactory::createRequest('POST', '/', ['Content-Type' => $contentType])->withBody($body),
        );

        self::assertSame(
            $expected,
            $request->getBodyParams(),
            "'getBodyParams()' should return the expected array for the provided content type and raw body.",
        );
    }

    /**
     * @param array<string, mixed> $server
     * @param array{string|null, string|null} $expected
     */
    #[DataProviderExternal(RequestProvider::class, 'getHostInfo')]
    public function testGetHostInfo(array $server, array $expected): void
    {
        $original = $_SERVER;
        $_SERVER = $server;

        $request = new Request(
            [
                'trustedHosts' => [
                    '192.168.0.0/24',
                ],
                'secureHeaders' => [
                    'X-Forwarded-For',
                    'X-Forwarded-Host',
                    'X-Forwarded-Proto',
                    'forwarded',
                ],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected[0],
            $request->getHostInfo(),
            "'getHostInfo()' should return the expected value for the given 'secureHeaders' and 'trustedHosts' "
            . 'configuration.',
        );
        self::assertSame(
            $expected[1],
            $request->getHostName(),
            "'getHostName()' should return the expected value for the given 'secureHeaders' and 'trustedHosts' "
            . 'configuration.',
        );

        $request = new Request(
            [
                'trustedHosts' => [
                    '192.168.0.0/24' => [
                        'X-Forwarded-Host',
                        'forwarded',
                    ],
                ],
                'secureHeaders' => [
                    'X-Forwarded-For',
                    'X-Forwarded-Host',
                    'X-Forwarded-Proto',
                    'forwarded',
                ],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected[0],
            $request->getHostInfo(),
            "'getHostInfo()' should return the expected value when 'trustedHosts' is an associative array.",
        );
        self::assertSame(
            $expected[1],
            $request->getHostName(),
            "'getHostName()' should return the expected value when 'trustedHosts' is an associative array.",
        );

        $_SERVER = $original;
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProviderExternal(RequestProvider::class, 'getIsAjax')]
    public function testGetIsAjax(array $server, bool $expected): void
    {
        $original = $_SERVER;
        $_SERVER = $server;

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getIsAjax(),
            "'getIsAjax()' should return the expected value based on the simulated \$_SERVER input.",
        );

        $_SERVER = $original;
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProviderExternal(RequestProvider::class, 'getIsPjax')]
    public function testGetIsPjax(array $server, bool $expected): void
    {
        $original = $_SERVER;
        $_SERVER = $server;

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getIsPjax(),
            "'getIsPjax()' should return the expected value based on the simulated \$_SERVER input.",
        );

        $_SERVER = $original;
    }

    /**
     * @param array<string, int|string> $server
     */
    #[DataProviderExternal(RequestProvider::class, 'isSecureServer')]
    public function testGetIsSecureConnection(array $server, bool $expected): void
    {
        $original = $_SERVER;
        $_SERVER = $server;

        $request = new Request(
            [
                'trustedHosts' => [
                    '192.168.0.0/24',
                ],
                'secureHeaders' => [
                    'Front-End-Https',
                    'X-Rewrite-Url',
                    'X-Forwarded-For',
                    'X-Forwarded-Host',
                    'X-Forwarded-Proto',
                    'forwarded',
                ],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getIsSecureConnection(),
            "'getIsSecureConnection()' should return the expected value for the given 'secureHeaders' and "
            . "'trustedHosts'.",
        );

        $request = new Request(
            [
                'trustedHosts' => [
                    '192.168.0.0/24' => [
                        'Front-End-Https',
                        'X-Forwarded-Proto',
                        'forwarded',
                    ],
                ],
                'secureHeaders' => [
                    'Front-End-Https',
                    'X-Rewrite-Url',
                    'X-Forwarded-For',
                    'X-Forwarded-Host',
                    'X-Forwarded-Proto',
                    'forwarded',
                ],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getIsSecureConnection(),
            "'getIsSecureConnection()' should return the expected value for the associative 'trustedHosts' and "
            . "'secureHeaders'.",
        );

        $_SERVER = $original;
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProviderExternal(RequestProvider::class, 'isSecureServerWithoutTrustedHost')]
    public function testGetIsSecureConnectionWithoutTrustedHost(array $server, bool $expected): void
    {
        $original = $_SERVER;
        $_SERVER = $server;

        $request = new Request(
            [
                'trustedHosts' => [
                    '192.168.0.0/24' => [
                        'Front-End-Https',
                        'X-Forwarded-Proto',
                    ],
                ],
                'secureHeaders' => [
                    'Front-End-Https',
                    'X-Rewrite-Url',
                    'X-Forwarded-For',
                    'X-Forwarded-Host',
                    'X-Forwarded-Proto',
                    'forwarded',
                ],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getIsSecureConnection(),
            "'getIsSecureConnection()' should return the expected value for the associative 'trustedHosts' and "
            . "'secureHeaders'.",
        );

        $_SERVER = $original;
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProviderExternal(RequestProvider::class, 'getMethod')]
    public function testGetMethod(array $server, string $expected): void
    {
        $_SERVER = $server;

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getMethod(),
            "'getMethod()' should return the expected value based on the simulated \$_SERVER input.",
        );
    }

    public function testGetOrigin(): void
    {
        $_SERVER['HTTP_ORIGIN'] = 'https://www.w3.org';

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            'https://www.w3.org',
            $request->getOrigin(),
            "'getOrigin()' should return the correct origin when 'HTTP_ORIGIN' is set.",
        );

        unset($_SERVER['HTTP_ORIGIN']);

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertNull(
            $request->getOrigin(),
            "'getOrigin()' should return 'null' when 'HTTP_ORIGIN' is not set.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testGetParsedBodyReturnsObjectWhenParserReturnsObject(): void
    {
        $body = HelperFactory::createStream();

        $body->write('{"foo":"bar"}');

        $request = new Request();

        $request->parsers = [
            'application/json' => [
                'class' => JsonParser::class,
                'asArray' => false,
            ],
        ];

        $request->setPsr7Request(
            HelperFactory::createRequest('POST', '/', ['Content-Type' => 'application/json'])->withBody($body),
        );

        self::assertInstanceOf(
            stdClass::class,
            $request->getParsedBody(),
            'Object body must pass through.',
        );
    }

    public function testGetServerName(): void
    {
        $_SERVER['SERVER_NAME'] = 'servername';

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            'servername',
            $request->getServerName(),
            "'getServerName()' should return the value of \$_SERVER['SERVER_NAME'] when it is set.",
        );

        unset($_SERVER['SERVER_NAME']);

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertNull(
            $request->getServerName(),
            "'getServerName()' should return 'null' when \$_SERVER['SERVER_NAME'] is not set.",
        );
    }

    public function testGetServerParamsReturnsExpectedServerArray(): void
    {
        $_SERVER = [
            'HTTP_HOST' => 'example.com',
            'QUERY_STRING' => 'param=value',
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/test',
            'SERVER_NAME' => 'example.com',
            'SERVER_PORT' => '80',
        ];

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            [
                'HTTP_HOST' => 'example.com',
                'QUERY_STRING' => 'param=value',
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/test',
                'SERVER_NAME' => 'example.com',
                'SERVER_PORT' => '80',
            ],
            $request->getServerParams(),
            "'getServerParams()' should return the expected server parameters array.",
        );
    }

    public function testGetServerPort(): void
    {
        $_SERVER['SERVER_PORT'] = 33;

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            33,
            $request->getServerPort(),
            "'getServerPort()' should return the value of \$_SERVER['SERVER_PORT'] when it is set.",
        );

        unset($_SERVER['SERVER_PORT']);

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertNull(
            $request->getServerPort(),
            "'getServerPort()' should return 'null' when \$_SERVER['SERVER_PORT'] is not set.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testGetUrlWhenRequestUriIsSet(): void
    {
        $_SERVER['REQUEST_URI'] = '/search?q=hello+world&category=books&price[min]=10&price[max]=50';

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            '/search?q=hello+world&category=books&price%5Bmin%5D=10&price%5Bmax%5D=50',
            $request->getUrl(),
            "URL should match the value of 'REQUEST_URI' when it is set.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testGetUrlWithRootPath(): void
    {
        $_SERVER['REQUEST_URI'] = '/';

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            '/',
            $request->getUrl(),
            "URL should return 'root' path when 'REQUEST_URI' is set to 'root'.",
        );
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProviderExternal(RequestProvider::class, 'getUserIP')]
    public function testGetUserIP(array $server, string $expected): void
    {
        $_SERVER = $server;

        $request = new Request(
            [
                'trustedHosts' => [
                    '192.168.0.0/24',
                ],
                'secureHeaders' => [
                    'Front-End-Https',
                    'X-Rewrite-Url',
                    'X-Forwarded-For',
                    'X-Forwarded-Host',
                    'X-Forwarded-Proto',
                    'forwarded',
                ],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getUserIP(),
            "'getUserIP()' should return the expected value for the given 'secureHeaders' and 'trustedHosts'.",
        );

        $request = new Request(
            [
                'trustedHosts' => [
                    '192.168.0.0/24' => [
                        'X-Forwarded-For',
                        'forwarded',
                    ],
                ],
                'secureHeaders' => [
                    'Front-End-Https',
                    'X-Rewrite-Url',
                    'X-Forwarded-For',
                    'X-Forwarded-Host',
                    'X-Forwarded-Proto',
                    'forwarded',
                ],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getUserIP(),
            "'getUserIP()' should return the expected value for the associative 'trustedHosts' and 'secureHeaders'.",
        );
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProviderExternal(RequestProvider::class, 'getUserIPWithoutTrustedHost')]
    public function testGetUserIPWithoutTrustedHost(array $server, string $expected): void
    {
        $_SERVER = $server;

        $request = new Request(
            [
                'trustedHosts' => [
                    '192.168.0.0/24' => [
                        'X-Forwarded-For',
                    ],
                ],
                'secureHeaders' => [
                    'Front-End-Https',
                    'X-Rewrite-Url',
                    'X-Forwarded-For',
                    'X-Forwarded-Host',
                    'X-Forwarded-Proto',
                    'forwarded',
                ],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getUserIP(),
            "'getUserIP()' should return the expected value for the associative 'trustedHosts' and 'secureHeaders'.",
        );
    }

    public function testHttpAuthCredentialsFallbackToPsrServerParamsWhenAuthorizationHeaderIsAbsent(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/auth',
                serverParams: [
                    'PHP_AUTH_USER' => 'server-user',
                    'PHP_AUTH_PW' => 'server-password',
                ],
            ),
        );

        self::assertSame(
            ['server-user', 'server-password'],
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should fall back to request-scoped 'PHP_AUTH_*' server params.",
        );
        self::assertSame(
            'server-user',
            $request->getAuthUser(),
            "'getAuthUser()' should return the username from request-scoped 'PHP_AUTH_USER'.",
        );
        self::assertSame(
            'server-password',
            $request->getAuthPassword(),
            "'getAuthPassword()' should return the password from request-scoped 'PHP_AUTH_PW'.",
        );
    }

    public function testHttpAuthCredentialsFallbackToPsrServerParamsWhenOnlyPasswordIsPresent(): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/auth',
                serverParams: [
                    'PHP_AUTH_PW' => 'server-password',
                ],
            ),
        );

        self::assertSame(
            [null, 'server-password'],
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should preserve a password-only request-scoped 'PHP_AUTH_PW' fallback.",
        );
        self::assertNull(
            $request->getAuthUser(),
            "'getAuthUser()' should be 'null' when request-scoped 'PHP_AUTH_USER' is absent.",
        );
        self::assertSame(
            'server-password',
            $request->getAuthPassword(),
            "'getAuthPassword()' should return the password from request-scoped 'PHP_AUTH_PW'.",
        );
    }

    /**
     * @param array{string|null, string|null} $expected
     */
    #[DataProviderExternal(RequestProvider::class, 'httpAuthorizationHeaders')]
    public function testHttpAuthCredentialsFromHttpAuthorizationHeader(string $secret, array $expected): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = "Basic {$secret}";

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should return the expected credentials from 'HTTP_AUTHORIZATION'.",
        );
        self::assertSame(
            $expected[0],
            $request->getAuthUser(),
            "'getAuthUser()' should return the expected username from 'HTTP_AUTHORIZATION'.",
        );
        self::assertSame(
            $expected[1],
            $request->getAuthPassword(),
            "'getAuthPassword()' should return the expected password from 'HTTP_AUTHORIZATION'.",
        );
    }

    /**
     * @param array{string|null, string|null} $expected
     */
    #[DataProviderExternal(RequestProvider::class, 'httpAuthorizationHeaders')]
    public function testHttpAuthCredentialsFromRedirectedAuthorizationHeader(string $secret, array $expected): void
    {
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = "Basic {$secret}";

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expected,
            $request->getAuthCredentials(),
            "Credentials must come from 'REDIRECT_HTTP_AUTHORIZATION'.",
        );
        self::assertSame(
            $expected[0],
            $request->getAuthUser(),
            "Username must come from 'REDIRECT_HTTP_AUTHORIZATION'.",
        );
        self::assertSame(
            $expected[1],
            $request->getAuthPassword(),
            "Password must come from 'REDIRECT_HTTP_AUTHORIZATION'.",
        );
    }

    public function testHttpAuthCredentialsFromServerSuperglobal(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'foo';
        $_SERVER['PHP_AUTH_PW'] = 'bar';
        [$user, $pw] = ['less-priority', 'than-PHP_AUTH_*'];

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        $request->getHeaders()->set('Authorization', 'Basic ' . base64_encode('less-priority:than-PHP_AUTH_*'));

        self::assertSame(
            [$user, $pw],
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should return credentials from 'Authorization' when available.",
        );
        self::assertSame(
            $user,
            $request->getAuthUser(),
            "'getAuthUser()' should return the username from 'Authorization' when available.",
        );
        self::assertSame(
            $pw,
            $request->getAuthPassword(),
            "'getAuthPassword()' should return the password from 'Authorization' when available.",
        );
    }

    public function testHttpAuthCredentialsIgnoreStaleSuperglobalsWhenPsrRequestHasNoCredentials(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'stale-user';
        $_SERVER['PHP_AUTH_PW'] = 'stale-password';

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequest('GET', '/auth'));

        self::assertSame(
            [null, null],
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should not read stale process-global 'PHP_AUTH_*' values in PSR mode.",
        );
        self::assertNull(
            $request->getAuthUser(),
            "'getAuthUser()' should be 'null' when the current PSR request has no Basic credentials.",
        );
        self::assertNull(
            $request->getAuthPassword(),
            "'getAuthPassword()' should be 'null' when the current PSR request has no Basic credentials.",
        );
    }

    public function testHttpAuthCredentialsPreferPsrAuthorizationHeaderOverStaleSuperglobals(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'stale-user';
        $_SERVER['PHP_AUTH_PW'] = 'stale-password';

        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/auth',
                ['Authorization' => 'Basic ' . base64_encode('current-user:current-password')],
            ),
        );

        self::assertSame(
            ['current-user', 'current-password'],
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should prefer the current PSR 'Authorization' header over stale superglobals.",
        );
        self::assertSame(
            'current-user',
            $request->getAuthUser(),
            "'getAuthUser()' should return the username from the current PSR 'Authorization' header.",
        );
        self::assertSame(
            'current-password',
            $request->getAuthPassword(),
            "'getAuthPassword()' should return the password from the current PSR 'Authorization' header.",
        );
    }

    public function testHttpAuthCredentialsPreserveEmptyPasswordFromPsrAuthorizationHeader(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'stale-user';
        $_SERVER['PHP_AUTH_PW'] = 'stale-password';

        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest(
                'GET',
                '/auth',
                ['Authorization' => 'Basic ' . base64_encode('current-user:')],
            ),
        );

        self::assertSame(
            ['current-user', ''],
            $request->getAuthCredentials(),
            "'getAuthCredentials()' should preserve an empty password from the current PSR 'Authorization' header.",
        );
        self::assertSame(
            'current-user',
            $request->getAuthUser(),
            "'getAuthUser()' should return the username from the current PSR 'Authorization' header.",
        );
        self::assertSame(
            '',
            $request->getAuthPassword(),
            "'getAuthPassword()' should preserve the empty password from the current PSR 'Authorization' header.",
        );
    }

    public function testIssue15317(): void
    {
        ApplicationFactory::web();

        $_COOKIE[(new Request())->csrfParam] = '';

        $request = new Request();

        $request->enableCsrfCookie = true;
        $request->enableCookieValidation = false;

        $_SERVER['REQUEST_METHOD'] = 'POST';

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        Yii::$app->security->unmaskToken('');

        self::assertFalse(
            $request->validateCsrfToken(''),
            "'validateCsrfToken()' should return 'false' when an empty CSRF token is provided.",
        );
        self::assertNotEmpty(
            $request->getCsrfToken(),
            "'getCsrfToken()' should return a non-empty value after an empty CSRF token is validated.",
        );
    }

    public function testNoCsrfTokenCsrfHeaderValidation(): void
    {
        ApplicationFactory::web();

        $request = new Request();

        $request->validateCsrfHeaderOnly = true;

        self::assertNull(
            $request->getCsrfToken(),
            "'getCsrfToken()' should return 'null' when no CSRF token is set.",
        );
    }

    public function testParseAcceptHeader(): void
    {
        $request = new Request();

        self::assertSame(
            [],
            $request->parseAcceptHeader(' '),
            "'parseAcceptHeader()' should return an empty array when the header is blank.",
        );
        self::assertSame(
            [
                'audio/basic' => ['q' => 1],
                'audio/*' => ['q' => 0.2],
            ],
            $request->parseAcceptHeader('audio/*; q=0.2, audio/basic'),
            "'parseAcceptHeader()' should correctly parse media types and quality values.",
        );
        self::assertSame(
            [
                'application/json' => ['q' => 1, 'version' => '1.0'],
                'application/xml' => ['q' => 1, 'version' => '2.0', 'x'],
                'text/x-c' => ['q' => 1],
                'text/x-dvi' => ['q' => 0.8],
                'text/plain' => ['q' => 0.5],
            ],
            $request->parseAcceptHeader(
                'text/plain; q=0.5,
                application/json; version=1.0,
                application/xml; version=2.0; x,
                text/x-dvi; q=0.8, text/x-c',
            ),
            "'parseAcceptHeader()' should correctly parse complex 'Accept' headers with parameters and quality values.",
        );
    }

    #[DataProviderExternal(RequestProvider::class, 'parseForwardedHeader')]
    public function testParseForwardedHeaderParts(
        string $remoteAddress,
        string $forwardedHeader,
        string $expectedHostInfo,
        string $expectedUserIp,
    ): void {
        $_SERVER = [
            'HTTP_FORWARDED' => $forwardedHeader,
            'HTTP_HOST' => 'example.com',
            'REMOTE_ADDR' => $remoteAddress,
        ];

        $request = new Request(
            [
                'trustedHosts' => [
                    '192.168.10.0/24',
                    '192.168.20.0/24',
                ],
                'secureHeaders' => [
                    'X-Forwarded-For',
                    'X-Forwarded-Host',
                    'X-Forwarded-Proto',
                    'forwarded',
                ],
            ],
        );

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expectedUserIp,
            $request->userIP,
            "'userIP' should match the expected value parsed from the 'Forwarded' header.",
        );
        self::assertSame(
            $expectedHostInfo,
            $request->hostInfo,
            "'hostInfo' should match the expected value parsed from the 'Forwarded' header.",
        );
    }

    public function testPreferredLanguage(): void
    {
        ApplicationFactory::web(
            [
                'language' => 'en',
            ],
        );

        $request = new Request();

        $request->acceptableLanguages = [];

        self::assertSame(
            'en',
            $request->getPreferredLanguage(),
            "Should return 'en' when no 'acceptableLanguages' are set.",
        );

        $request = new Request();

        $request->acceptableLanguages = ['de'];

        self::assertSame(
            'en',
            $request->getPreferredLanguage(),
            "Should return 'en' when 'acceptableLanguages' does not match the default.",
        );

        $request = new Request();

        $request->acceptableLanguages = ['en-us', 'de', 'ru-RU'];

        self::assertSame(
            'en',
            $request->getPreferredLanguage(['en']),
            "Should return 'en' when 'en' is in the preferred list.",
        );

        $request = new Request();

        $request->acceptableLanguages = ['en-us', 'de', 'ru-RU'];

        self::assertSame(
            'de',
            $request->getPreferredLanguage(['ru', 'de']),
            "Should return 'de' when 'de' is in the preferred list.",
        );
        self::assertSame(
            'de-DE',
            $request->getPreferredLanguage(['ru', 'de-DE']),
            "Should return 'de-DE' when 'de-DE' is in the preferred list.",
        );

        $request = new Request();

        $request->acceptableLanguages = ['en-us', 'de', 'ru-RU'];

        self::assertSame(
            'de',
            $request->getPreferredLanguage(['de', 'ru']),
            "Should return 'de' when 'de' is the first match in the preferred list.",
        );

        $request = new Request();

        $request->acceptableLanguages = ['en-us', 'de', 'ru-RU'];

        self::assertSame(
            'ru-ru',
            $request->getPreferredLanguage(['ru-ru']),
            "Should return 'ru-ru' when 'ru-ru' is in the preferred list.",
        );

        $request = new Request();

        $request->acceptableLanguages = ['en-us', 'de'];

        self::assertSame(
            'ru-ru',
            $request->getPreferredLanguage(['ru-ru', 'pl']),
            "Should return 'ru-ru' when 'ru-ru' is the first in the preferred list.",
        );
        self::assertSame(
            'ru-RU',
            $request->getPreferredLanguage(['ru-RU', 'pl']),
            "Should return 'ru-RU' when 'ru-RU' is the first in the preferred list.",
        );

        $request = new Request();

        $request->acceptableLanguages = ['en-us', 'de'];

        self::assertSame(
            'pl',
            $request->getPreferredLanguage(['pl', 'ru-ru']),
            "Should return 'pl' when 'pl' is the first in the preferred list and not present in 'acceptableLanguages'.",
        );
    }

    #[TestWith(['POST', 'GET', 'POST'])]
    #[TestWith(['POST', 'OPTIONS', 'POST'])]
    #[TestWith(['POST', 'HEAD', 'POST'])]
    #[TestWith(['POST', 'DELETE', 'DELETE'])]
    #[TestWith(['POST', 'CUSTOM', 'CUSTOM'])]
    public function testRequestMethodCanNotBeDowngraded(
        string $requestMethod,
        string $requestOverrideMethod,
        string $expectedMethod,
    ): void {
        $request = new Request();

        $_SERVER['REQUEST_METHOD'] = $requestMethod;
        $_POST[$request->methodParam] = $requestOverrideMethod;

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expectedMethod,
            $request->getMethod(),
            "'getMethod()' should return the expected HTTP method after considering override logic.",
        );
    }

    public function testRequestStaysAttachedWithUnparsedBodyWhenParserRejectsBody(): void
    {
        UploadedFile::reset();

        $body = HelperFactory::createStream();

        $body->write('{"broken":');

        $request = new Request(['parsers' => ['application/json' => JsonParser::class]]);

        $thrown = null;

        try {
            $request->setPsr7Request(
                HelperFactory::createRequest('POST', '/api/items?page=2', ['Content-Type' => 'application/json'])
                    ->withBody($body),
            );
        } catch (BadRequestHttpException $e) {
            $thrown = $e;
        }

        self::assertInstanceOf(
            BadRequestHttpException::class,
            $thrown,
            'Parser failure must propagate.',
        );
        self::assertSame(
            '/api/items?page=2',
            $request->getUrl(),
            'Request must stay readable after the failure.',
        );
        self::assertNull(
            $request->getParsedBody(),
            'Rejected body must stay unparsed.',
        );
        self::assertNull(
            UploadedFile::getInstanceByName('avatar'),
            'Uploaded files must be read from the attached request.',
        );
    }

    /**
     * @throws NotFoundHttpException if the request cannot be resolved.
     */
    public function testResolve(): void
    {
        ApplicationFactory::web(
            [
                'components' => [
                    'urlManager' => [
                        'cache' => null,
                        'enablePrettyUrl' => true,
                        'showScriptName' => false,
                        'rules' => [
                            'posts' => 'post/list',
                            'post/<id>' => 'post/view',
                        ],
                    ],
                ],
            ],
        );

        $_GET = ['id' => 63];

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequest('GET', '/posts?page=1'));

        self::assertSame(
            [
                'post/list',
                ['page' => '1'],
            ],
            $request->resolve(),
            'Route must carry the query parameters of the attached request.',
        );
        self::assertSame(
            ['page' => '1'],
            $request->getQueryParams(),
            'Resolved parameters must become the query parameters.',
        );

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequest('GET', '/post/21'));

        self::assertSame(
            [
                'post/view',
                ['id' => '21'],
            ],
            $request->resolve(),
            "Route parameter 'id' must be resolved from the path.",
        );

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequest('GET', '/post/21?id=42'));

        self::assertSame(
            [
                'post/view',
                ['id' => '21'],
            ],
            $request->resolve(),
            'Route parameter must win over a query parameter of the same name.',
        );

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequest('GET', '/post/21?token=secret'));

        self::assertSame(
            [
                'post/view',
                [
                    'id' => '21',
                    'token' => 'secret',
                ],
            ],
            $request->resolve(),
            'Route parameters must be merged with the query parameters.',
        );
        self::assertSame(
            ['id' => 63],
            $_GET,
            "'\$_GET' must be neither read nor written.",
        );
    }

    public function testResolveWithPsr7AdapterInvokesParseRequestOnlyOnceWhenRouteMissing(): void
    {
        UrlManagerSpy::reset();

        ApplicationFactory::web(
            [
                'components' => [
                    'urlManager' => [
                        'class' => UrlManagerSpy::class,
                    ],
                ],
            ],
        );

        $request = new Request();
        $request->setPsr7Request(HelperFactory::createRequest('GET', '/missing-route'));

        try {
            $request->resolve();

            self::fail("'resolve()' should throw NotFoundHttpException when route parsing fails.");
        } catch (NotFoundHttpException $exception) {
            self::assertSame(
                Yii::t('yii', Message::PAGE_NOT_FOUND->getMessage()),
                $exception->getMessage(),
                'The unresolved route must preserve the translated package message.',
            );

            self::assertSame(
                1,
                UrlManagerSpy::$parseRequestCalls,
                "'parseRequest()' should be called exactly once when resolving fails in PSR-7 adapter mode.",
            );
        }
    }

    public function testSetHostInfo(): void
    {
        $request = new Request();

        unset($_SERVER['SERVER_NAME'], $_SERVER['HTTP_HOST']);

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertNull(
            $request->getHostInfo(),
            "'getHostInfo()' should return 'null' when no host information is available in the server variables.",
        );
        self::assertNull(
            $request->getHostName(),
            "'getHostName()' should return 'null' when no host information is available in the server variables.",
        );

        $request->setHostInfo('http://servername.com:80');

        self::assertSame(
            'http://servername.com:80',
            $request->getHostInfo(),
            "'getHostInfo()' should return the value set by 'setHostInfo()'.",
        );
        self::assertSame(
            'servername.com',
            $request->getHostName(),
            "'getHostName()' should return the host name extracted from the value set by 'setHostInfo()'.",
        );
    }

    public function testSetPsr7RequestClearsCachedQueryParamsFromPreviousRequest(): void
    {
        ApplicationFactory::web(
            [
                'components' => [
                    'urlManager' => [
                        'cache' => null,
                        'enablePrettyUrl' => true,
                        'showScriptName' => false,
                        'rules' => [
                            'posts' => 'post/list',
                        ],
                    ],
                ],
            ],
        );

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequest('GET', '/posts?token=first'));

        $request->resolve();

        $request->setPsr7Request(HelperFactory::createRequest('GET', '/posts?token=second'));

        self::assertSame(
            ['token' => 'second'],
            $request->getQueryParams(),
            'Should clear stale cached query parameters before attaching a new PSR-7 request.',
        );
    }

    public function testThrowExceptionWhenAdapterPSR7IsNotSet(): void
    {
        $request = new Request();

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            Message::PSR7_REQUEST_ADAPTER_NOT_SET->getMessage(),
        );

        $request->getPsr7Request();
    }

    public function testThrowInvalidConfigExceptionWhenBodyOverrideIsReadBeforeRequestIsAttached(): void
    {
        $request = new Request();

        $request->setBodyParams(['title' => 'draft']);

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(Message::PSR7_REQUEST_ADAPTER_NOT_SET->getMessage());

        $request->getBodyParams();
    }

    public function testThrowInvalidConfigExceptionWhenGetScriptFileItsEmptyServer(): void
    {
        $request = new Request();

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            'Unable to determine the entry script file path.',
        );

        $request->getScriptFile();
    }

    /**
     * @param Closure(Request): mixed $read
     */
    #[DataProviderExternal(RequestProvider::class, 'requestDataReaders')]
    public function testThrowInvalidConfigExceptionWhenRequestIsNotAttached(Closure $read): void
    {
        // the classic Yii sources hold data, so a value read from them would be returned instead of failing.
        $_COOKIE = ['theme' => 'dark'];
        $_GET = ['page' => '1'];
        $_POST = ['title' => 'draft'];
        $_SERVER = [
            'HTTP_HOST' => 'example.com',
            'REMOTE_ADDR' => '192.168.1.10',
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/classic?page=1',
            'SCRIPT_FILENAME' => '/app/web/index.php',
            'SCRIPT_NAME' => '/index.php',
            'SERVER_NAME' => 'example.com',
            'SERVER_PORT' => '80',
        ];

        $request = new Request();

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(Message::PSR7_REQUEST_ADAPTER_NOT_SET->getMessage());

        $read($request);
    }

    /**
     * @param array<string>|null $ipHeaders
     * @param array<string> $trustedHosts
     */
    #[DataProviderExternal(RequestProvider::class, 'trustedHostAndInjectedXForwardedFor')]
    public function testTrustedHostAndInjectedXForwardedFor(
        string $remoteAddress,
        string $xForwardedFor,
        array|null $ipHeaders,
        array $trustedHosts,
        string $expectedUserIp,
    ): void {
        $_SERVER = [
            'HTTP_X_FORWARDED_FOR' => $xForwardedFor,
            'REMOTE_ADDR' => $remoteAddress,
        ];
        $params = ['trustedHosts' => $trustedHosts];

        if ($ipHeaders !== null) {
            $params['ipHeaders'] = $ipHeaders;
        }

        $request = new Request($params);

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expectedUserIp,
            $request->getUserIP(),
            "'getUserIP()' should return the expected user 'IP', considering trusted hosts and the 'X-Forwarded-For'"
            . 'header with possible injection attempts.',
        );
    }

    /**
     * @param array<string>|null $trustedHosts
     */
    #[DataProviderExternal(RequestProvider::class, 'trustedHostAndXForwardedPort')]
    public function testTrustedHostAndXForwardedPort(
        string $remoteAddress,
        int $requestPort,
        int|null $xForwardedPort,
        array|null $trustedHosts,
        int $expectedPort,
    ): void {
        $_SERVER['REMOTE_ADDR'] = $remoteAddress;
        $_SERVER['SERVER_PORT'] = $requestPort;

        // a SAPI passes header values as strings; the request creator copies only those.
        if ($xForwardedPort !== null) {
            $_SERVER['HTTP_X_FORWARDED_PORT'] = (string) $xForwardedPort;
        }

        $params = ['trustedHosts' => $trustedHosts];

        $request = new Request($params);

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            $expectedPort,
            $request->getServerPort(),
            "'getServerPort()' should return the expected 'PORT', considering trusted hosts and the 'X-Forwarded-Port' "
            . 'header when present.',
        );
    }
}
