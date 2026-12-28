<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use Closure;
use PHPForge\Support\ReflectionHelper;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use Psr\Http\Message\ServerRequestInterface;
use ReflectionException;
use yii\base\InvalidConfigException;
use yii\web\UrlManager;
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\provider\PersistentUrlManagerProvider;
use yii2\extensions\psrbridge\tests\support\stub\{UrlManagerSpy, UrlRuleBootstrap};
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

/**
 * Unit tests for the state {@see Application} restores on persistent URL managers between requests in stateless mode.
 *
 * {@see PersistentUrlManagerProvider} for test case data providers.
 */
#[Group('http')]
final class ApplicationPersistentUrlManagerTest extends TestCase
{
    /**
     * Component list that keeps the URL manager next to the default persistent components.
     */
    private const PERSISTENT_COMPONENTS = [
        'db',
        'cache',
        'urlManager',
    ];

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testBootstrapRuleDoesNotAccumulateAcrossRequests(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'bootstrap' => [UrlRuleBootstrap::class],
                'persistentComponents' => self::PERSISTENT_COMPONENTS,
            ],
        );

        for ($i = 0; $i < 3; $i++) {
            $response = $app->handle(HelperFactory::createRequest('GET', "module/{$i}"));

            self::assertSame(
                "{\"site/update\":\"{$i}\"}",
                (string) $response->getBody(),
                "Bootstrap rule must resolve request #{$i}.",
            );
            self::assertCount(
                3,
                $app->urlManager->rules,
                "Request #{$i} must hold two configured rules and one bootstrap rule.",
            );

            $app->finalize();
        }
    }

    /**
     * @param array<string, string>       $config
     * @param Closure(UrlManager): string $read
     * @param Closure(UrlManager): void   $change
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(PersistentUrlManagerProvider::class, 'configuredUrlParts')]
    public function testConfiguredUrlPartIsRestoredForEveryRequest(
        array $config,
        Closure $read,
        Closure $change,
        string $expected,
    ): void {
        $app = ApplicationFactory::stateless(
            [
                'components' => ['urlManager' => $config],
                'persistentComponents' => self::PERSISTENT_COMPONENTS,
            ],
        );

        for ($i = 0; $i < 3; $i++) {
            $app->handle(HelperFactory::createRequest('GET', "http://host{$i}.example/site/index"));

            self::assertSame(
                $expected,
                $read($app->urlManager),
                "Configured value must apply to request #{$i}.",
            );

            // value an action sets for the current visitor only.
            $change($app->urlManager);

            $app->finalize();
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testEveryUrlManagerMatchedByPatternIsRestored(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'urlManagerFrontend' => [
                        'class' => UrlManagerSpy::class,
                        'baseUrl' => '/frontend',
                        'enablePrettyUrl' => true,
                        'showScriptName' => false,
                    ],
                ],
                'persistentComponents' => ['urlManager*'],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'http://first.example/site/index'));

        $frontend = $app->get('urlManagerFrontend');

        self::assertInstanceOf(
            UrlManagerSpy::class,
            $frontend,
            'Precondition: the configured subclass must be created.',
        );

        $frontend->addRules(['visitor' => 'site/index']);

        self::assertSame(
            'http://first.example/frontend/visitor',
            $frontend->createAbsoluteUrl(['site/index']),
            'Precondition: URL must use the first request and the added rule.',
        );
        self::assertSame(
            'http://first.example/site/index',
            $app->urlManager->createAbsoluteUrl(['site/index']),
            'Precondition: core URL manager must use the first request.',
        );

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'http://second.example/site/index'));

        self::assertSame(
            $frontend,
            $app->get('urlManagerFrontend'),
            'Persistent instance must be kept.',
        );
        self::assertSame(
            'http://second.example/frontend/site/index',
            $frontend->createAbsoluteUrl(['site/index']),
            'URL must use the current request and no added rule.',
        );
        self::assertSame(
            'http://second.example/site/index',
            $app->urlManager->createAbsoluteUrl(['site/index']),
            'Core URL manager must use the current request.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testInstanceAndConfiguredRulesAreKeptAcrossRequests(): void
    {
        $app = ApplicationFactory::stateless(['persistentComponents' => self::PERSISTENT_COMPONENTS]);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $urlManager = $app->urlManager;
        $rules = $urlManager->rules;

        self::assertCount(
            2,
            $rules,
            'Precondition: both configured rules must be built.',
        );

        for ($i = 0; $i < 3; $i++) {
            $app->finalize();
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            self::assertSame(
                $urlManager,
                $app->urlManager,
                'Persistent instance must be kept.',
            );
            self::assertSame(
                $rules,
                $app->urlManager->rules,
                'Built rule objects must be reused.',
            );
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     * @throws ReflectionException    if the property does not exist or is inaccessible.
     */
    public function testRuleCacheHoldsRoutesOfCurrentRequestOnly(): void
    {
        $app = ApplicationFactory::stateless(['persistentComponents' => self::PERSISTENT_COMPONENTS]);

        for ($i = 0; $i < 3; $i++) {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            // a URL that repeats the query parameter names of the visitor adds a new cache key.
            $app->urlManager->createUrl(['site/index', "visitor{$i}" => 1]);

            self::assertSame(
                ["site/index?visitor{$i}&" => []],
                ReflectionHelper::inaccessibleProperty($app->urlManager, '_ruleCache'),
                "Cache of request #{$i} must not hold earlier keys.",
            );

            $app->finalize();
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testRulesAddedDuringRequestDoNotReachNextRequest(): void
    {
        $app = ApplicationFactory::stateless(['persistentComponents' => self::PERSISTENT_COMPONENTS]);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        // rule an action adds for the current visitor only.
        $app->urlManager->addRules(['visitor/<id:\d+>' => 'site/update'], false);

        self::assertSame(
            '/visitor/7',
            $app->urlManager->createUrl(['site/update', 'id' => 7]),
            'Precondition: added rule must create URLs in its own request.',
        );

        $app->finalize();

        $response = $app->handle(HelperFactory::createRequest('GET', 'visitor/7'));

        self::assertSame(
            404,
            $response->getStatusCode(),
            'Added rule must not resolve a later request.',
        );
        self::assertSame(
            '/site/update/7',
            $app->urlManager->createUrl(['site/update', 'id' => 7]),
            'Configured rule must create the URL again.',
        );
        self::assertCount(
            2,
            $app->urlManager->rules,
            'Only the configured rules must remain.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testUrlManagerIsCreatedAgainForEveryRequestWhenItIsNotPersistent(): void
    {
        $app = ApplicationFactory::stateless();

        $app->handle(HelperFactory::createRequest('GET', 'http://first.example/site/index'));

        $urlManager = $app->urlManager;

        $urlManager->addRules(['visitor' => 'site/index']);

        self::assertSame(
            'http://first.example/visitor',
            $urlManager->createAbsoluteUrl(['site/index']),
            'Precondition: URL must use the first request and the added rule.',
        );

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'http://second.example/site/index'));

        self::assertNotSame(
            $urlManager,
            $app->urlManager,
            'Instance must be created again.',
        );
        self::assertSame(
            'http://second.example/site/index',
            $app->urlManager->createAbsoluteUrl(['site/index']),
            'New instance must use the current request.',
        );
        self::assertSame(
            'http://first.example/visitor',
            $urlManager->createAbsoluteUrl(['site/index']),
            'Replaced instance must be left untouched.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testUrlPartsResolvedAfterFinalizationDoNotReachNextRequest(): void
    {
        $app = ApplicationFactory::stateless(['persistentComponents' => self::PERSISTENT_COMPONENTS]);

        $app->handle(HelperFactory::createRequest('GET', 'http://first.example/site/index'));
        $app->finalize();

        // code of the worker loop that still runs for the finished request, such as an access log.
        self::assertSame(
            'http://first.example/site/index',
            $app->urlManager->createAbsoluteUrl(['site/index']),
            'Precondition: URL must still use the finished request.',
        );

        $app->handle(HelperFactory::createRequest('GET', 'http://second.example/site/index'));

        self::assertSame(
            'http://second.example/site/index',
            $app->urlManager->createAbsoluteUrl(['site/index']),
            'URL must use the current request.',
        );
    }

    /**
     * @param Closure(UrlManager): string $read
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(PersistentUrlManagerProvider::class, 'requestUrlParts')]
    public function testUrlPartWithoutConfigurationFollowsCurrentRequest(
        bool $showScriptName,
        Closure $read,
        string $first,
        string $second,
    ): void {
        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'request' => ['scriptUrl' => null],
                    'urlManager' => ['showScriptName' => $showScriptName],
                ],
                'persistentComponents' => self::PERSISTENT_COMPONENTS,
            ],
        );

        $app->handle(self::requestForHost('first'));

        self::assertSame(
            $first,
            $read($app->urlManager),
            'Value must come from the first request.',
        );

        $app->finalize();
        $app->handle(self::requestForHost('second'));

        self::assertSame(
            $second,
            $read($app->urlManager),
            'Value must come from the second request.',
        );
    }

    /**
     * Creates a request for a host that serves the application from its own directory.
     */
    private static function requestForHost(string $name): ServerRequestInterface
    {
        return HelperFactory::createRequest(
            'GET',
            "http://{$name}.example/{$name}/site/index",
            serverParams: ['SCRIPT_NAME' => "/{$name}/index.php"],
        );
    }
}
