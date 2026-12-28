<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\support;

use HttpSoft\Message\{ResponseFactory, StreamFactory};
use Psr\Http\Message\{ResponseFactoryInterface, StreamFactoryInterface};
use yii\base\InvalidConfigException;
use yii\caching\FileCache;
use yii\helpers\ArrayHelper;
use yii\log\FileTarget;
use yii\web\{IdentityInterface, JsonParser};
use yii2\extensions\psrbridge\http\{Application, Request};
use yii2\extensions\psrbridge\tests\support\stub\{ApplicationPathSpy, ApplicationRest, Identity};

/**
 * Creates Yii application instances used by tests.
 */
final class ApplicationFactory
{
    private const string BASE_PATH = __DIR__ . '/../..';

    private const string COOKIE_VALIDATION_KEY = 'test-cookie-validation-key';

    /**
     * Creates a test {@see Application} instance that records the calls that set its vendor and runtime paths.
     *
     * @param array<string, mixed> $override Application configuration overrides.
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     *
     * @return ApplicationPathSpy<IdentityInterface> Configured test application instance.
     */
    public static function pathSpy(array $override = []): ApplicationPathSpy
    {
        $config = ArrayHelper::merge(
            self::commonBase(),
            $override,
        );

        return new ApplicationPathSpy($config);
    }

    /**
     * Creates a REST-focused test {@see Application} instance.
     *
     * @param array<string, mixed> $override Application configuration overrides.
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     *
     * @return ApplicationRest<IdentityInterface> Configured REST test application instance.
     */
    public static function rest(array $override = []): ApplicationRest
    {
        $config = ArrayHelper::merge(
            self::commonBase(),
            $override,
        );

        return new ApplicationRest($config);
    }

    /**
     * Creates a stateless test {@see Application} instance.
     *
     * @param array<string, mixed> $override Application configuration overrides.
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     *
     * @return Application<IdentityInterface> Configured stateless test application instance.
     */
    public static function stateless(array $override = []): Application
    {
        $config = ArrayHelper::merge(
            self::commonBase(),
            [
                'bootstrap' => ['log'],
                'components' => [
                    'cache' => [
                        'class' => FileCache::class,
                    ],
                    'log' => [
                        'traceLevel' => YII_DEBUG ? 3 : 0,
                        'targets' => [
                            [
                                'class' => FileTarget::class,
                                'levels' => ['error', 'info', 'warning'],
                            ],
                        ],
                    ],
                    'user' => [
                        'enableAutoLogin' => false,
                        'identityClass' => Identity::class,
                    ],
                ],
            ],
            $override,
        );

        return new Application($config);
    }

    /**
     * Boots a Yii web application for test scenarios.
     *
     * @param array<string, mixed> $override Application configuration overrides.
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public static function web(array $override = []): void
    {
        /**
         * @var array<string, mixed> $config
         */
        $config = ArrayHelper::merge(
            self::commonBase(),
            [
                'id' => 'web-test-app',
                'aliases' => [
                    '@bower' => '@vendor/bower-asset',
                    '@npm' => '@vendor/npm-asset',
                ],
                'components' => [
                    'request' => [
                        'class' => Request::class,
                        'cookieValidationKey' => self::COOKIE_VALIDATION_KEY,
                        'isConsoleRequest' => false,
                    ],
                ],
            ],
            $override,
        );

        new \yii\web\Application($config);
    }

    /**
     * Common base configuration for all application types.
     *
     * @return array<string, mixed>
     */
    private static function commonBase(): array
    {
        return [
            'id' => 'test-app',
            'basePath' => self::BASE_PATH,
            'controllerNamespace' => '\yii2\extensions\psrbridge\tests\support\stub',
            'container' => [
                'definitions' => [
                    ResponseFactoryInterface::class => ResponseFactory::class,
                    StreamFactoryInterface::class => StreamFactory::class,
                ],
            ],
            'components' => [
                'request' => [
                    'scriptFile' => __DIR__ . '/index.php',
                    'scriptUrl' => '/index.php',
                    'parsers' => [
                        'application/json' => JsonParser::class,
                    ],
                    'enableCookieValidation' => false,
                    'enableCsrfValidation' => false,
                    'enableCsrfCookie' => false,
                ],
                'urlManager' => [
                    'enablePrettyUrl' => true,
                    'showScriptName' => false,
                    'enableStrictParsing' => false,
                    'rules' => [
                        'site/query/<test:\w+>' => 'site/query',
                        'site/update/<id:\d+>' => 'site/update',
                    ],
                ],
            ],
        ];
    }
}
