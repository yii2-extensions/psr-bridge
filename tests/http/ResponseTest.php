<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http;

use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\{ResponseFactoryInterface, StreamFactoryInterface};
use Yii;
use yii\base\{InvalidConfigException, Security};
use yii\di\NotInstantiableException;
use yii\helpers\Json;
use yii\web\{Cookie, Session};
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\http\{Request, Response};
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

use function count;
use function serialize;
use function str_contains;
use function strlen;
use function substr;
use function time;
use function urldecode;
use function urlencode;

/**
 * Unit tests for {@see Response} PSR-7 conversion behavior.
 */
#[Group('http')]
final class ResponseTest extends TestCase
{
    public function testCompleteSendTriggersAfterSendAndMarksResponseSent(): void
    {
        $eventsAfter = [];

        $response = new Response();

        $response->on(
            Response::EVENT_AFTER_SEND,
            static function () use (&$eventsAfter): void {
                $eventsAfter[] = 'EVENT_AFTER_SEND';
            },
        );

        self::assertFalse(
            $response->isSent,
            'Fresh response must not be marked as sent.',
        );

        $response->completeSend();

        self::assertContains(
            'EVENT_AFTER_SEND',
            $eventsAfter,
            "'EVENT_AFTER_SEND' must fire on finalization.",
        );
        self::assertTrue(
            $response->isSent,
            'Response must be marked as sent after finalization.',
        );

        $response->completeSend();

        self::assertCount(
            1,
            $eventsAfter,
            'Repeated finalization must be a no-op.',
        );
    }

    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a class or service can't be instantiated.
     */
    public function testConvertResponseWithActiveSession(): void
    {
        ApplicationFactory::web(
            [
                'components' => [
                    'request' => ['enableCookieValidation' => true],
                    'session' => [
                        'class' => Session::class,
                        'name' => 'PHPSESSID',
                    ],
                ],
            ],
        );

        $eventsBefore = [];
        $eventsAfter = [];

        $response = new Response();

        $response->content = 'Test content with session';

        $response->setStatusCode(
            201,
            'Created',
        );
        $response->headers->add(
            'X-Custom-Header',
            'custom-value',
        );
        $response->on(
            Response::EVENT_BEFORE_SEND,
            static function () use (&$eventsBefore): void {
                $eventsBefore[] = 'EVENT_BEFORE_SEND';
            },
        );
        $response->on(
            Response::EVENT_AFTER_PREPARE,
            static function () use (&$eventsBefore): void {
                $eventsBefore[] = 'EVENT_AFTER_PREPARE';
            },
        );
        $response->on(
            Response::EVENT_AFTER_SEND,
            static function () use (&$eventsAfter): void {
                $eventsAfter[] = 'EVENT_AFTER_SEND';
            },
        );

        Yii::$container->set(
            ResponseFactoryInterface::class,
            HelperFactory::createResponseFactory(),
        );
        Yii::$container->set(
            StreamFactoryInterface::class,
            HelperFactory::createStreamFactory(),
        );

        $session = Yii::$app->getSession();

        $session->open();

        $sessionId = $session->getId();

        $session->setCookieParams(
            [
                'path' => '/custom/path',
                'domain' => 'example.com',
                'secure' => true,
                'httponly' => false,
                'samesite' => 'Strict',
            ],
        );

        $psr7Response = $response->getPsr7Response();

        self::assertSame(
            201,
            $psr7Response->getStatusCode(),
            'PSR-7 response should have the correct status code.',
        );
        self::assertSame(
            'Created',
            $psr7Response->getReasonPhrase(),
            'PSR-7 response should have the correct reason phrase.',
        );
        self::assertSame(
            'Test content with session',
            (string) $psr7Response->getBody(),
            'PSR-7 response should have the correct body content.',
        );
        self::assertSame(
            ['custom-value'],
            $psr7Response->getHeader('X-Custom-Header'),
            'PSR-7 response should have the correct custom header.',
        );

        $setCookieHeaders = $psr7Response->getHeader('Set-Cookie');

        self::assertGreaterThanOrEqual(
            1,
            count($setCookieHeaders),
            "PSR-7 response should have at least one 'Set-Cookie' header for session.",
        );

        $sessionCookieFound = false;

        foreach ($setCookieHeaders as $cookieHeader) {
            if (str_contains($cookieHeader, 'PHPSESSID=')) {
                $sessionCookieFound = true;

                self::assertStringStartsWith(
                    'PHPSESSID=',
                    $cookieHeader,
                    "Session cookie should start with 'PHPSESSID='",
                );
                self::assertStringNotContainsString(
                    'PHPSESSID='.urlencode($sessionId),
                    $cookieHeader,
                    "Session cookie value should be hashed, not plain session 'ID'.",
                );
                self::assertStringContainsString(
                    '; Path=/custom/path',
                    $cookieHeader,
                    'Session cookie should have the custom path.',
                );
                self::assertStringContainsString(
                    '; Domain=example.com',
                    $cookieHeader,
                    'Session cookie should have the custom domain.',
                );
                self::assertStringContainsString(
                    '; Secure',
                    $cookieHeader,
                    "Session cookie should have the 'Secure' flag.",
                );
                self::assertStringNotContainsString(
                    '; HttpOnly',
                    $cookieHeader,
                    "Session cookie should NOT have 'HttpOnly' flag when set to 'false'.",
                );
                self::assertStringContainsString(
                    '; SameSite=Strict',
                    $cookieHeader,
                    "Session cookie should have the custom 'SameSite' attribute.",
                );
            }
        }

        self::assertTrue(
            $sessionCookieFound,
            "Session cookie should be found in 'Set-Cookie' headers.",
        );
        self::assertContains(
            'EVENT_BEFORE_SEND',
            $eventsBefore,
            "'EVENT_BEFORE_SEND' should be triggered.",
        );
        self::assertContains(
            'EVENT_AFTER_PREPARE',
            $eventsBefore,
            "'EVENT_AFTER_PREPARE' should be triggered.",
        );
        self::assertNotContains(
            'EVENT_AFTER_SEND',
            $eventsAfter,
            "'EVENT_AFTER_SEND' should NOT be triggered during conversion.",
        );
        self::assertFalse(
            $response->isSent,
            "Response should NOT be marked as sent after 'getPsr7Response()' - only converted.",
        );
        self::assertFalse(
            $session->getIsActive(),
            "Session should be closed after 'getPsr7Response()'.",
        );
    }

    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a class or service can't be instantiated.
     */
    public function testConvertResponseWithInactiveSession(): void
    {
        ApplicationFactory::web(
            [
                'components' => [
                    'session' => [
                        'class' => Session::class,
                        'name' => 'TESTSESSID',
                    ],
                ],
            ],
        );

        $response = new Response();

        $response->content = 'Test content with inactive session';

        Yii::$container->set(
            ResponseFactoryInterface::class,
            HelperFactory::createResponseFactory(),
        );
        Yii::$container->set(
            StreamFactoryInterface::class,
            HelperFactory::createStreamFactory(),
        );

        $session = Yii::$app->getSession();

        self::assertFalse(
            $session->getIsActive(),
            "Session should not be 'active' initially.",
        );

        $psr7Response = $response->getPsr7Response();

        self::assertSame(
            'Test content with inactive session',
            (string) $psr7Response->getBody(),
            'PSR-7 response should have the correct body content.',
        );

        $setCookieHeaders = $psr7Response->getHeader('Set-Cookie');
        $sessionCookieFound = false;

        foreach ($setCookieHeaders as $cookieHeader) {
            if (str_contains($cookieHeader, 'TESTSESSID=')) {
                $sessionCookieFound = true;
            }
        }

        self::assertFalse(
            $sessionCookieFound,
            "No session cookie should be added when session is 'not active'.",
        );
        self::assertFalse(
            $response->isSent,
            "Response should NOT be marked as sent after 'getPsr7Response()' - only converted.",
        );
    }

    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a class or service can't be instantiated.
     */
    public function testConvertResponseWithoutSession(): void
    {
        ApplicationFactory::web();

        $eventsBefore = [];
        $eventsAfter = [];

        $response = new Response();

        $response->content = 'Test content without session';

        $response->setStatusCode(200);

        $response->headers->add(
            'X-Test-Header',
            'test-value',
        );
        $response->cookies->add(
            new Cookie(
                [
                    'name' => 'test_cookie',
                    'value' => 'test_value',
                ],
            ),
        );

        $response->on(
            Response::EVENT_BEFORE_SEND,
            static function () use (&$eventsBefore): void {
                $eventsBefore[] = 'EVENT_BEFORE_SEND';
            },
        );
        $response->on(
            Response::EVENT_AFTER_PREPARE,
            static function () use (&$eventsBefore): void {
                $eventsBefore[] = 'EVENT_AFTER_PREPARE';
            },
        );
        $response->on(
            Response::EVENT_AFTER_SEND,
            static function () use (&$eventsAfter): void {
                $eventsAfter[] = 'EVENT_AFTER_SEND';
            },
        );

        Yii::$container->set(
            ResponseFactoryInterface::class,
            HelperFactory::createResponseFactory(),
        );
        Yii::$container->set(
            StreamFactoryInterface::class,
            HelperFactory::createStreamFactory(),
        );
        Yii::$app->clear('session');

        $psr7Response = $response->getPsr7Response();

        self::assertSame(
            200,
            $psr7Response->getStatusCode(),
            'PSR-7 response should have the correct status code.',
        );
        self::assertSame(
            'Test content without session',
            (string) $psr7Response->getBody(),
            'PSR-7 response should have the correct body content.',
        );
        self::assertSame(
            ['test-value'],
            $psr7Response->getHeader('X-Test-Header'),
            'PSR-7 response should have the correct custom header.',
        );

        $setCookieHeaders = $psr7Response->getHeader('Set-Cookie');

        self::assertCount(
            1,
            $setCookieHeaders,
            "PSR-7 response should have one 'Set-Cookie' header.",
        );
        self::assertStringContainsString(
            'test_cookie=',
            $setCookieHeaders[0] ?? '',
            "'Set-Cookie' header should contain the test cookie.",
        );
        self::assertContains(
            'EVENT_BEFORE_SEND',
            $eventsBefore,
            "'EVENT_BEFORE_SEND' should be triggered.",
        );
        self::assertContains(
            'EVENT_AFTER_PREPARE',
            $eventsBefore,
            "'EVENT_AFTER_PREPARE' should be triggered.",
        );
        self::assertNotContains(
            'EVENT_AFTER_SEND',
            $eventsAfter,
            "'EVENT_AFTER_SEND' should NOT be triggered during conversion.",
        );
        self::assertFalse(
            $response->isSent,
            "Response should NOT be marked as sent after 'getPsr7Response()' - only converted.",
        );
    }

    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a class or service can't be instantiated.
     */
    public function testFormatSessionCookieWithDefaultParams(): void
    {
        // pin PHP session cookie defaults, since `setCookieParams([])` below defers to them and they vary by version.
        $this->setSessionIni(
            [
                'session.cookie_httponly' => '1',
                'session.cookie_samesite' => '',
            ],
        );

        ApplicationFactory::web(
            [
                'components' => [
                    'request' => ['enableCookieValidation' => true],
                    'session' => [
                        'class' => Session::class,
                        'name' => 'DEFAULTSESS',
                    ],
                ],
            ],
        );

        $response = new Response();

        $response->content = 'Test with default session params';

        Yii::$container->set(
            ResponseFactoryInterface::class,
            HelperFactory::createResponseFactory(),
        );
        Yii::$container->set(
            StreamFactoryInterface::class,
            HelperFactory::createStreamFactory(),
        );

        $session = Yii::$app->getSession();

        $session->setCookieParams([]);
        $session->open();

        $psr7Response = $response->getPsr7Response();
        $setCookieHeaders = $psr7Response->getHeader('Set-Cookie');

        $sessionCookieFound = false;

        foreach ($setCookieHeaders as $cookieHeader) {
            if (str_contains($cookieHeader, 'DEFAULTSESS=')) {
                $sessionCookieFound = true;

                self::assertStringContainsString(
                    'DEFAULTSESS=',
                    $cookieHeader,
                    'Session cookie should contain the session name.',
                );
                self::assertStringContainsString(
                    '; Path=/',
                    $cookieHeader,
                    "Session cookie should have default path '/'.",
                );
                self::assertStringNotContainsString(
                    '; Domain=',
                    $cookieHeader,
                    "'Domain' should not be present when not specified.",
                );
                self::assertStringNotContainsString(
                    '; Secure',
                    $cookieHeader,
                    "'Secure' flag should not be present by default.",
                );
                self::assertStringContainsString(
                    '; HttpOnly',
                    $cookieHeader,
                    "'HttpOnly' flag should be present by default.",
                );
                self::assertStringNotContainsString(
                    '; SameSite',
                    $cookieHeader,
                    "'SameSite' should not be present when not specified.",
                );
            }
        }

        self::assertTrue(
            $sessionCookieFound,
            'Session cookie should be found with default parameters.',
        );
    }

    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a class or service can't be instantiated.
     */
    public function testPrepareMethodIsCalledDuringPsr7Conversion(): void
    {
        ApplicationFactory::web();

        $response = new Response();

        $response->format = Response::FORMAT_JSON;

        $response->data = [
            'status' => 'success',
            'message' => 'Test data',
            'timestamp' => time(),
        ];

        Yii::$container->set(
            ResponseFactoryInterface::class,
            HelperFactory::createResponseFactory(),
        );
        Yii::$container->set(
            StreamFactoryInterface::class,
            HelperFactory::createStreamFactory(),
        );

        $psr7Response = $response->getPsr7Response();
        $body = (string) $psr7Response->getBody();

        $decodedData = Json::decode($body);

        self::assertIsArray(
            $decodedData,
            'Response body should be valid JSON after preparation.',
        );
        self::assertSame(
            'success',
            $decodedData['status'] ?? null,
            'JSON response should contain the correct status.',
        );
        self::assertSame(
            'Test data',
            $decodedData['message'] ?? null,
            'JSON response should contain the correct message.',
        );

        $contentTypeHeaders = $psr7Response->getHeader('Content-Type');

        self::assertNotEmpty(
            $contentTypeHeaders,
            "'Content-Type' header should be set after 'prepare()' is called.",
        );
        self::assertStringContainsString(
            'application/json',
            $contentTypeHeaders[0] ?? '',
            "'Content-Type' should be 'application/json' for JSON format responses.",
        );
        self::assertFalse(
            $response->isSent,
            "Response should NOT be marked as sent after 'getPsr7Response()' - only converted.",
        );
    }

    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a class or service can't be instantiated.
     */
    public function testReadCookieValidationSettingsFromRequestOnEachConversion(): void
    {
        ApplicationFactory::web();

        $response = new Response();

        $response->cookies->add(
            new Cookie(
                [
                    'name' => 'test_cookie',
                    'value' => 'test_value',
                ],
            ),
        );

        self::assertSame(
            'test_cookie=test_value; Path=/; HttpOnly; SameSite=Lax',
            $response->getPsr7Response()->getHeaderLine('Set-Cookie'),
            'Cookie must be sent unsigned while the request disables validation.',
        );

        $request = Yii::$app->getRequest();

        $request->enableCookieValidation = true;

        $header = $response->getPsr7Response()->getHeaderLine('Set-Cookie');

        $signedValue = urldecode(substr($header, strlen('test_cookie='), -strlen('; Path=/; HttpOnly; SameSite=Lax')));

        self::assertSame(
            serialize(
                [
                    'test_cookie',
                    'test_value',
                ],
            ),
            new Security()->validateData($signedValue, self::COOKIE_VALIDATION_KEY),
            'Cookie must be signed with the request key once the request enables validation.',
        );
    }

    /**
     * @throws NotInstantiableException if a class or service can't be instantiated.
     */
    public function testThrowInvalidConfigExceptionWhenRequestHasNoCookieValidationKey(): void
    {
        ApplicationFactory::web(
            [
                'components' => [
                    'request' => [
                        'cookieValidationKey' => '',
                        'enableCookieValidation' => true,
                    ],
                ],
            ],
        );

        $response = new Response();

        $response->cookies->add(
            new Cookie(
                [
                    'name' => 'test_cookie',
                    'value' => 'test_value',
                ],
            ),
        );

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            Message::COOKIE_VALIDATION_KEY_NOT_CONFIGURED->getMessage(Request::class),
        );

        $response->getPsr7Response();
    }

    protected function tearDown(): void
    {
        $this->closeApplication();

        parent::tearDown();
    }
}
