<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use yii\base\{InvalidConfigException, Security};
use yii\helpers\Json;
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\http\Request;
use yii2\extensions\psrbridge\tests\provider\{ApplicationProvider, CookieValidationProvider};
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

use function array_filter;
use function explode;
use function implode;
use function serialize;
use function str_starts_with;
use function strlen;
use function substr;
use function urldecode;

/**
 * Unit tests for {@see \yii2\extensions\psrbridge\http\Application} cookie handling in stateless mode.
 *
 * {@see ApplicationProvider} and {@see CookieValidationProvider} for test case data providers.
 */
#[Group('http')]
final class ApplicationCookieTest extends TestCase
{
    /**
     * @param array<string, object|string> $cookieParams
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(ApplicationProvider::class, 'cookies')]
    public function testReturnCookiesForValidationAndSignature(
        bool $enableCookieValidation,
        bool $signedCookies,
        array $cookieParams,
        string $expectedJson,
        string $expectedAssertMessage,
    ): void {
        $cookies = $signedCookies ? $this->signCookies($cookieParams) : $cookieParams;

        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'request' => [
                        'cookieValidationKey' => self::COOKIE_VALIDATION_KEY,
                        'enableCookieValidation' => $enableCookieValidation,
                    ],
                ],
            ],
        );

        $response = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/getcookies',
            )->withCookieParams($cookies),
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
            "Expected HTTP '200' for route 'site/getcookies'.",
        );
        self::assertSame(
            'application/json; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'application/json; charset=UTF-8' for route 'site/getcookies'.",
        );
        self::assertJsonStringEqualsJsonString(
            $expectedJson,
            $response->getBody()->getContents(),
            $expectedAssertMessage,
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(CookieValidationProvider::class, 'responseCookieRoutes')]
    public function testReturnPlainResponseCookiesWhenRequestDisablesValidation(string $route): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'request' => [
                        'cookieValidationKey' => self::COOKIE_VALIDATION_KEY,
                        'enableCookieValidation' => false,
                    ],
                ],
            ],
        );

        $response = $app->handle(
            HelperFactory::createRequest(
                'GET',
                $route,
            ),
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
            "Status must be '200'.",
        );
        self::assertStringStartsWith(
            'test=test;',
            $response->getHeader('Set-Cookie')[0] ?? '',
            "Cookie 'test' must carry its plain value.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnSetCookieHeadersForCookieDeletionWithEmptyValues(): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => 'site/deletecookie',
        ];

        $app = ApplicationFactory::stateless();

        $response = $app->handle(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            200,
            $response->getStatusCode(),
            "Expected HTTP '200' for route 'site/deletecookie'.",
        );
        self::assertSame(
            'application/json; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'application/json; charset=UTF-8' for route 'site/deletecookie'.",
        );
        self::assertJsonStringEqualsJsonString(
            <<<'JSON'
            ["user_preference=; Expires=Fri, 22-Aug-2025 13:03:16 GMT; Max-Age=0; Path=/app; Secure; HttpOnly; SameSite=Lax"]
            JSON,
            Json::encode($response->getHeader('Set-Cookie')),
            "Response Set-Cookie headers should contain the deletion header for 'user_preference' cookie.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReturnSetCookieHeadersForMultipleCookieTypesIncludingDeletion(): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => 'site/multiplecookies',
        ];

        $app = ApplicationFactory::stateless();

        $response = $app->handle(HelperFactory::createRequestFromGlobals());

        self::assertSame(
            200,
            $response->getStatusCode(),
            "Expected HTTP '200' for route 'site/multiplecookies'.",
        );
        self::assertSame(
            'application/json; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'application/json; charset=UTF-8' for route 'site/multiplecookies'.",
        );

        // filter out session cookies to focus on test cookies
        $testCookieHeaders = array_filter(
            $response->getHeader('Set-Cookie'),
            static fn(string $header): bool => str_starts_with($header, $app->session->getName().'=') === false,
        );

        self::assertCount(
            2,
            $testCookieHeaders,
            "Response should contain exactly '2' non-session Set-Cookie headers.",
        );

        $headerString = implode('|', $testCookieHeaders);

        self::assertStringContainsString(
            'theme=dark',
            $headerString,
            "Response Set-Cookie headers should contain 'theme=dark' for regular cookie.",
        );
        self::assertStringContainsString(
            'old_session=',
            $headerString,
            "Response Set-Cookie headers should contain 'old_session=' for regular cookie.",
        );
        self::assertStringNotContainsString(
            'temp_data=',
            $headerString,
            "Response Set-Cookie headers should NOT contain 'temp_data=' for deleted cookie.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(CookieValidationProvider::class, 'responseCookieRoutes')]
    public function testReturnSignedResponseCookiesWithRequestValidationKey(string $route): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'request' => [
                        'cookieValidationKey' => self::COOKIE_VALIDATION_KEY,
                        'enableCookieValidation' => true,
                    ],
                ],
            ],
        );

        $response = $app->handle(
            HelperFactory::createRequest(
                'GET',
                $route,
            ),
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
            "Status must be '200'.",
        );

        $header = $response->getHeader('Set-Cookie')[0] ?? '';

        self::assertStringStartsWith(
            'test=',
            $header,
            "First cookie must be 'test'.",
        );

        $signedValue = urldecode(substr(explode(';', $header, 2)[0], strlen('test=')));

        self::assertSame(
            serialize(['test', 'test']),
            new Security()->validateData($signedValue, self::COOKIE_VALIDATION_KEY),
            "Cookie 'test' must be signed with the request key.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testThrowInvalidConfigExceptionWhenResponseIsConvertedWithoutValidationKey(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'request' => [
                        'cookieValidationKey' => '',
                        'enableCookieValidation' => true,
                    ],
                ],
            ],
        );

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(
            Message::COOKIE_VALIDATION_KEY_NOT_CONFIGURED->getMessage(Request::class),
        );

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/add-cookies-to-response',
            ),
        );
    }
}
