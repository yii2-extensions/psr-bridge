<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use PHPForge\Support\LineEndingNormalizer;
use PHPForge\Support\ReflectionHelper;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group, RequiresPhpExtension};
use RuntimeException;
use yii\base\{Event, Exception, InvalidConfigException};
use yii\helpers\Json;
use yii\log\{FileTarget, Logger};
use yii\web\IdentityInterface;
use yii2\extensions\psrbridge\http\{Application, Response, UploadedFile};
use yii2\extensions\psrbridge\tests\provider\ApplicationProvider;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

use function array_filter;
use function ob_get_level;
use function ob_start;
use function restore_error_handler;
use function set_error_handler;
use function str_contains;

/**
 * Unit tests for {@see Application} error handling in stateless mode.
 *
 * {@see ApplicationProvider} for test case data providers.
 */
#[Group('http')]
final class ApplicationErrorHandlerTest extends TestCase
{
    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testErrorAfterRequestIsAttachedKeepsRequestState(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'on beforeRequest' => static function (Event $event): void {
                    /** @var Application<IdentityInterface> $sender */
                    $sender = $event->sender;

                    $sender->request->setBodyParams(['marker' => 'kept']);
                },
            ],
        );

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/trigger-exception'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Action failure must be rendered.',
        );
        self::assertSame(
            ['marker' => 'kept'],
            $app->request->getBodyParams(),
            'Request must not be attached again for error handling.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testErrorBeforeRequestIsAttachedIsRenderedAndFinalizedWithCurrentRequest(): void
    {
        $app = ApplicationFactory::stateless(['requestScopedSingletons' => ['missingService']]);

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/index?marker=first'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Preparation failure must be rendered.',
        );
        self::assertStringContainsString(
            "Request-scoped singleton 'missingService' must be defined in 'container.singletons'",
            html_entity_decode($response->getBody()->getContents(), ENT_QUOTES | ENT_HTML5),
            'Original error must reach the client.',
        );
        self::assertSame(
            '/site/index?marker=first',
            $app->request->getUrl(),
            'Error handling must read the request being handled.',
        );

        // the log target reads the user IP from the request to prefix the logged error.
        $app->finalize();

        self::assertFalse(
            $app->clean(),
            'Finalization must leave the worker reusable.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testErrorBeforeRequestIsAttachedIsRenderedWhenBodyParserRejectsBody(): void
    {
        $app = ApplicationFactory::stateless(['requestScopedSingletons' => ['missingService']]);

        $body = HelperFactory::createStream();

        $body->write('{"broken":');

        $response = $app->handle(
            HelperFactory::createRequest('POST', '/site/post', ['Content-Type' => 'application/json'])
                ->withBody($body),
        );

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Preparation failure must win over the body parser failure.',
        );
        self::assertStringContainsString(
            "Request-scoped singleton 'missingService' must be defined in 'container.singletons'",
            html_entity_decode($response->getBody()->getContents(), ENT_QUOTES | ENT_HTML5),
            'Original error must reach the client.',
        );
        self::assertSame(
            '/site/post',
            $app->request->getUrl(),
            'Request must stay attached with its body unparsed.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testErrorBeforeRequestIsAttachedReplacesStateOfPreviousRequest(): void
    {
        $app = ApplicationFactory::stateless();

        $tmpPath = $this->createTmpFile();

        $app->handle(
            HelperFactory::createRequest('POST', '/site/post', parsedBody: ['action' => 'upload'])
                ->withUploadedFiles(
                    [
                        'avatar' => HelperFactory::createUploadedFile('first.txt', 'text/plain', $tmpPath, size: 0),
                    ],
                ),
        );

        self::assertNotNull(
            UploadedFile::getInstanceByName('avatar'),
            'First request must expose its upload.',
        );

        $app->finalize();

        // the property is not part of the config, so the invalid value survives reinitialization.
        $app->requestScopedSingletons = ['missingService'];

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/index?marker=second'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Preparation failure must be rendered.',
        );
        self::assertSame(
            '/site/index?marker=second',
            $app->request->getUrl(),
            'Error handling must read the second request.',
        );
        self::assertNull(
            UploadedFile::getInstanceByName('avatar'),
            'Upload of the first request must be dropped.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(ApplicationProvider::class, 'errorViewLogic')]
    #[RequiresPhpExtension('runkit7')]
    public function testErrorViewLogic(
        bool|int $debug,
        string $route,
        string $action,
        int $expectedStatusCode,
        string $expectedErrorViewContent,
        string $expectedAssertMessage,
    ): void {
        @\runkit_constant_redefine('YII_DEBUG', $debug);

        try {
            $app = ApplicationFactory::stateless(
                [
                    'components' => [
                        'errorHandler' => ['errorAction' => $action],
                    ],
                ],
            );

            $response = $app->handle(HelperFactory::createRequest('GET', $route));

            self::assertSame(
                $expectedStatusCode,
                $response->getStatusCode(),
                "Expected HTTP '{$expectedStatusCode}' for route '{$route}'.",
            );
            self::assertSame(
                'text/html; charset=UTF-8',
                $response->getHeaderLine('Content-Type'),
                "Expected Content-Type 'text/html; charset=UTF-8' for route '{$route}'.",
            );
            self::assertSame(
                LineEndingNormalizer::normalize($expectedErrorViewContent),
                LineEndingNormalizer::normalize($response->getBody()->getContents()),
                $expectedAssertMessage,
            );
        } finally {
            @\runkit_constant_redefine('YII_DEBUG', true);
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testEventAfterRequestIsTriggeredWhenHandlingException(): void
    {
        $eventTriggered = false;
        $eventName = null;
        $eventSender = null;
        $eventCount = 0;

        $app = ApplicationFactory::stateless(
            [
                'flushLogger' => false,
                'components' => [
                    'errorHandler' => ['errorAction' => null],
                ],
            ],
        );

        $app->on(
            Application::EVENT_AFTER_REQUEST,
            static function (Event $event) use (&$eventTriggered, &$eventCount, &$eventName, &$eventSender): void {
                if ($event->name === Application::EVENT_AFTER_REQUEST) {
                    $eventTriggered = true;
                    $eventName = $event->name;
                    $eventSender = $event->sender;
                    $eventCount++;
                }
            },
        );

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/trigger-exception'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Expected HTTP '500' for route 'site/trigger-exception'.",
        );
        self::assertSame(
            'text/html; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'text/html; charset=UTF-8' for route 'site/trigger-exception'.",
        );
        self::assertStringContainsString(
            LineEndingNormalizer::normalize(
                <<<HTML
                <pre>Exception (Exception) &apos;yii\base\Exception&apos; with message &apos;Exception error message.&apos;
                HTML,
            ),
            LineEndingNormalizer::normalize(
                $response->getBody()->getContents(),
            ),
            'Response body should contain content from Response object.',
        );
        self::assertTrue(
            $eventTriggered,
            'EVENT_AFTER_REQUEST should be triggered when handling an exception.',
        );
        self::assertSame(
            Application::EVENT_AFTER_REQUEST,
            $eventName,
            'Triggered event should be EVENT_AFTER_REQUEST.',
        );
        self::assertSame(
            $app,
            $eventSender,
            'Event sender should be the Application instance.',
        );
        self::assertSame(
            1,
            $eventCount,
            'EVENT_AFTER_REQUEST should be triggered exactly once when handling an exception.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testLogExceptionIsCalledWhenHandlingException(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'flushLogger' => false,
                'components' => [
                    'errorHandler' => ['errorAction' => null],
                    'log' => [
                        'traceLevel' => YII_DEBUG ? 1 : 0,
                        'targets' => [
                            [
                                'class' => FileTarget::class,
                                'levels' => ['error'],
                            ],
                        ],
                    ],
                ],
            ],
        );

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/trigger-exception'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Expected HTTP '500' for route 'site/trigger-exception'.",
        );
        self::assertSame(
            'text/html; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'text/html; charset=UTF-8' for route 'site/trigger-exception'.",
        );
        self::assertStringContainsString(
            LineEndingNormalizer::normalize(
                <<<HTML
                <pre>Exception (Exception) &apos;yii\base\Exception&apos; with message &apos;Exception error message.&apos;
                HTML,
            ),
            LineEndingNormalizer::normalize(
                $response->getBody()->getContents(),
            ),
            'Response body should contain content from Response object.',
        );

        $logMessages = $app->getLog()->getLogger()->messages;

        self::assertNotEmpty(
            $logMessages,
            'Logger should contain log messages after handling an exception.',
        );

        $exceptionLogFound = false;

        $expectedCategory = Exception::class;

        foreach ($logMessages as $logMessage) {
            if ($logMessage[1] === Logger::LEVEL_ERROR
                && $logMessage[0] instanceof Exception
                && $logMessage[2] === $expectedCategory
                && str_contains($logMessage[0]->getMessage(), 'Exception error message.')) {
                $exceptionLogFound = true;

                break;
            }
        }

        self::assertTrue(
            $exceptionLogFound,
            "Logger should contain an error log entry with category '{$expectedCategory}' and message "
            . "'Exception error message'.",
        );
        self::assertFalse(
            $app->flushLogger,
            "Test must keep logger messages in memory to assert on them; 'flushLogger' should be 'false'.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testRejectedBodyIsRenderedAndFinalizedWithCurrentRequest(): void
    {
        $app = ApplicationFactory::stateless();

        $body = HelperFactory::createStream();

        $body->write('{"broken":');

        $response = $app->handle(
            HelperFactory::createRequest('POST', '/site/post', ['Content-Type' => 'application/json'])
                ->withBody($body),
        );

        self::assertSame(
            400,
            $response->getStatusCode(),
            'Rejected body must be rendered as a client error.',
        );
        self::assertSame(
            '/site/post',
            $app->request->getUrl(),
            'Request must stay attached with its body unparsed.',
        );

        // the log target reads the user IP from the request to prefix the logged error.
        $app->finalize();

        self::assertFalse(
            $app->clean(),
            'Finalization must leave the worker reusable.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[RequiresPhpExtension('runkit7')]
    public function testRenderExceptionPassesExceptionParameterToTemplateView(): void
    {
        @\runkit_constant_redefine('YII_ENV_TEST', false);

        $initialBufferLevel = ob_get_level();

        $warningsCaptured = [];

        set_error_handler(
            static function ($errno, $errstr, $errfile, $errline) use (&$warningsCaptured): bool {
                if ($errno === E_WARNING || $errno === E_NOTICE) {
                    $warningsCaptured[] = [
                        'type' => $errno,
                        'message' => $errstr,
                        'file' => $errfile,
                        'line' => $errline,
                    ];
                }

                return false;
            },
        );

        try {
            $app = ApplicationFactory::stateless(
                [
                    'components' => [
                        'errorHandler' => ['errorAction' => null],
                    ],
                ],
            );

            $response = $app->handle(HelperFactory::createRequest('GET', '/site/trigger-exception'));

            self::assertSame(
                500,
                $response->getStatusCode(),
                "Expected HTTP '500' for route 'site/trigger-exception'.",
            );
            self::assertSame(
                'text/html; charset=UTF-8',
                $response->getHeaderLine('Content-Type'),
                "Expected Content-Type 'text/html; charset=UTF-8' for route 'site/trigger-exception'.",
            );

            $undefinedExceptionWarnings = array_filter(
                $warningsCaptured,
                static fn(array $warning): bool => str_contains($warning['message'], 'Undefined variable'),
            );

            self::assertEmpty(
                $undefinedExceptionWarnings,
                "Should be no 'Undefined variable' warnings.",
            );

            $responseBody = $response->getBody()->getContents();

            self::assertStringContainsString(
                Exception::class,
                $responseBody,
                'Response body should contain exception class.',
            );
            self::assertStringContainsString(
                'Stack trace:',
                $responseBody,
                "Response body should contain 'Stack trace:' section.",
            );
            self::assertStringContainsString(
                'Exception error message.',
                $responseBody,
                "Response body should contain the exact exception message 'Exception error message.'.",
            );
            self::assertStringContainsString(
                'SiteController.php',
                $responseBody,
                "Response body should contain reference to 'SiteController.php'.",
            );
        } finally {
            restore_error_handler();

            while (ob_get_level() < $initialBufferLevel) {
                ob_start();
            }

            @\runkit_constant_redefine('YII_ENV_TEST', true);
        }
    }

    /**
     * @param string[] $expectedContent
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(ApplicationProvider::class, 'exceptionRenderingFormats')]
    public function testRenderExceptionWithDifferentFormats(
        string $format,
        string $expectedContentType,
        int $expectedStatusCode,
        string $route,
        array $expectedContent,
    ): void {
        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'response' => ['format' => $format],
                    'errorHandler' => ['errorAction' => null],
                ],
            ],
        );

        $response = $app->handle(HelperFactory::createRequest('GET', $route));

        self::assertSame(
            $expectedStatusCode,
            $response->getStatusCode(),
            "Expected HTTP '{$expectedStatusCode}' for route '{$route}'.",
        );
        self::assertSame(
            $expectedContentType,
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type '{$expectedContentType}' for route '{$route}'.",
        );

        $body = $response->getBody()->getContents();

        foreach ($expectedContent as $content) {
            self::assertStringContainsString(
                $content,
                $body,
                "Response body should contain '{$content}' for {$format} format.",
            );
        }

        if ($format === Response::FORMAT_RAW) {
            self::assertStringNotContainsString(
                '<pre>',
                $body,
                "RAW format response should not contain HTML tag '<pre>'.",
            );
            self::assertStringNotContainsString(
                '</pre>',
                $body,
                "RAW format response should not contain HTML tag '</pre>'.",
            );
        }

        if ($format === Response::FORMAT_JSON) {
            $decodedResponse = Json::decode($body);

            self::assertIsArray(
                $decodedResponse,
                'JSON response should be decodable to array',
            );
            self::assertArrayHasKey(
                'message',
                $decodedResponse,
                'JSON error response should contain message key',
            );
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[RequiresPhpExtension('runkit7')]
    public function testRenderExceptionWithErrorActionReturningResponseObject(): void
    {
        @\runkit_constant_redefine('YII_DEBUG', false);

        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'errorHandler' => ['errorAction' => 'site/error-with-response'],
                ],
            ],
        );

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/trigger-exception'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Expected HTTP '500' for route 'site/trigger-exception'.",
        );
        self::assertSame(
            'text/html; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'text/html; charset=UTF-8' for route 'site/trigger-exception'.",
        );
        self::assertSame(
            LineEndingNormalizer::normalize(
                <<<HTML
                <div id="custom-response-error">
                Custom Response object from error action: Exception error message.
                </div>
                HTML,
            ),
            LineEndingNormalizer::normalize(
                $response->getBody()->getContents(),
            ),
            'Response body should contain content from Response object.',
        );

        @\runkit_constant_redefine('YII_DEBUG', true);
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnHtmlErrorResponseWhenErrorHandlerActionIsInvalid(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'errorHandler' => ['errorAction' => 'invalid/nonexistent-action'],
                ],
            ],
        );

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/nonexistent-action'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Expected HTTP '500' for route 'site/nonexistent-action'.",
        );
        self::assertSame(
            'text/html; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'text/html; charset=UTF-8' for route 'site/nonexistent-action'.",
        );
        self::assertStringContainsString(
            LineEndingNormalizer::normalize(
                <<<HTML
                <pre>An Error occurred while handling another error:
                yii\base\InvalidRouteException: Unable to resolve the request &quot;invalid/nonexistent-action&quot;.
                HTML,
            ),
            LineEndingNormalizer::normalize(
                $response->getBody()->getContents(),
            ),
            "Response body should contain error message about 'An Error occurred while handling another error'.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testSanitizesServerVariablesInFallbackExceptionMessage(): void
    {
        $_SERVER = [
            'API_KEY' => 'not-a-secret-api-key',
            'AUTH_TOKEN' => 'dummy-bearer-token',
            'DB_PASSWORD' => 'not-a-real-password',
            'HTTP_HOST' => 'example.com',
            'INVALID_UTF8' => "before\x80after",
            'PHP_SELF' => '/index.php/<script>alert(1)</script>',
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => 'site/nonexistent-action',
            'SAFE_VARIABLE' => 'this-should-appear',
            'SECRET_KEY' => 'not-a-real-secret-key',
        ];

        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'errorHandler' => [
                        'errorAction' => 'invalid/nonexistent-action',
                    ],
                ],
            ],
        );

        $response = $app->handle(HelperFactory::createServerRequestCreator()->createFromGlobals());

        self::assertSame(
            500,
            $response->getStatusCode(),
            "Expected HTTP '500' for route 'site/nonexistent-action'.",
        );
        self::assertSame(
            'text/html; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'text/html; charset=UTF-8' for route 'site/nonexistent-action'.",
        );

        $body = $response->getBody()->getContents();

        self::assertStringContainsString(
            'An Error occurred while handling another error:',
            $body,
            'Response body should contain fallback error message when ErrorHandler action is invalid.',
        );

        if (YII_DEBUG) {
            self::assertStringContainsString(
                '$_SERVER = [',
                $body,
                "Response body should contain '\$_SERVER = [' label.",
            );
            self::assertStringNotContainsString(
                'not-a-secret-api-key',
                $body,
                'Response body should NOT contain API_KEY value.',
            );
            self::assertStringNotContainsString(
                'dummy-bearer-token',
                $body,
                'Response body should NOT contain AUTH_TOKEN value.',
            );
            self::assertStringNotContainsString(
                'not-a-real-password',
                $body,
                'Response body should NOT contain DB_PASSWORD value.',
            );
            self::assertStringContainsString(
                'example.com',
                $body,
                'Response body should contain HTTP_HOST value.',
            );
            self::assertStringContainsString(
                "before\u{FFFD}after",
                $body,
                'Response body should substitute invalid byte sequences.',
            );
            self::assertStringNotContainsString(
                '<script>alert(1)</script>',
                $body,
                'Response body should not contain executable markup from server variables.',
            );
            self::assertStringContainsString(
                '&lt;script&gt;alert(1)&lt;/script&gt;',
                $body,
                'Response body should HTML-encode markup from server variables.',
            );
            self::assertStringNotContainsString(
                'not-a-real-secret-key',
                $body,
                'Response body should NOT contain SECRET_KEY value.',
            );
            self::assertStringContainsString(
                'this-should-appear',
                $body,
                'Response body should contain SAFE_VARIABLE value.',
            );
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testThrowableOccursDuringRequestHandling(): void
    {
        $app = ApplicationFactory::stateless();

        $response = $app->handle(HelperFactory::createRequest('GET', '/nonexistent/invalidaction'));

        self::assertSame(
            404,
            $response->getStatusCode(),
            "Expected HTTP '404' for route 'nonexistent/invalidaction'.",
        );
        self::assertSame(
            'text/html; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'text/html; charset=UTF-8' for route 'nonexistent/invalidaction'.",
        );
        self::assertStringContainsString(
            '<pre>Not Found: Page not found.</pre>',
            $response->getBody()->getContents(),
            "Response body should contain error message about 'Not Found: Page not found'.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testThrowNotFoundHttpExceptionWhenStrictParsingDisabledAndRouteIsMissing(): void
    {
        $app = ApplicationFactory::stateless();

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/profile/123'));

        self::assertSame(
            404,
            $response->getStatusCode(),
            "Expected HTTP '404' for route 'site/profile/123'.",
        );
        self::assertSame(
            'text/html; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'text/html; charset=UTF-8' for route 'site/profile/123'.",
        );
        self::assertStringContainsString(
            '<pre>Not Found: Page not found.</pre>',
            $response->getBody()->getContents(),
            "Response body should contain the default not found message '<pre>Not Found: Page not found.</pre>'.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[RequiresPhpExtension('runkit7')]
    public function testThrowNotFoundHttpExceptionWhenStrictParsingEnabledAndRouteIsMissing(): void
    {
        @\runkit_constant_redefine('YII_ENV_TEST', false);

        $initialBufferLevel = ob_get_level();

        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'errorHandler' => ['errorAction' => null],
                    'response' => ['format' => Response::FORMAT_JSON],
                    'urlManager' => [
                        'enableStrictParsing' => true,
                        'rules' => [],
                    ],
                ],
            ],
        );

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/profile/123'));

        self::assertSame(
            404,
            $response->getStatusCode(),
            "Expected HTTP '404' for route 'site/profile/123'.",
        );
        self::assertSame(
            'application/json; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'application/json; charset=UTF-8' for route 'site/profile/123'.",
        );
        self::assertJsonStringEqualsJsonString(
            <<<JSON
            {"name":"Not Found","message":"Page not found.","code":0,"status":404,"type":"yii\\\\web\\\\NotFoundHttpException"}
            JSON,
            $response->getBody()->getContents(),
            'Response body should contain JSON with NotFoundHttpException details.',
        );

        while (ob_get_level() < $initialBufferLevel) {
            ob_start();
        }

        @\runkit_constant_redefine('YII_ENV_TEST', true);
    }

    public function testThrowRuntimeExceptionWhenReinitializationApplicationFails(): void
    {
        $config = [
            'id' => 'test-app',
            'basePath' => __DIR__,
        ];

        $app = new class ($config) extends Application {
            protected function reinitializeApplication(): void
            {
                throw new RuntimeException('Bootstrap failed');
            }
        };

        try {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            self::fail('Expected RuntimeException to be rethrown when reinitialization fails.');
        } catch (RuntimeException $exception) {
            self::assertSame('Bootstrap failed', $exception->getMessage());
        }

        self::assertSame(
            [],
            ReflectionHelper::inaccessibleProperty(Event::class, '_events'),
            'Global class-level event handlers should be cleaned when initialization fails before error handler setup.',
        );
        self::assertSame(
            [],
            ReflectionHelper::inaccessibleProperty(Event::class, '_eventWildcards'),
            'Global wildcard event handlers should be cleaned when initialization fails before error handler setup.',
        );
    }

    protected function tearDown(): void
    {
        $this->closeApplication();

        parent::tearDown();
    }
}
