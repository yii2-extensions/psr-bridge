<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use Closure;
use PHPForge\Support\ReflectionHelper;
use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use ReflectionClass;
use ReflectionException;
use stdClass;
use Yii;
use yii\base\{Component, InvalidConfigException, Widget};
use yii\data\{ArrayDataProvider, Pagination, Sort};
use yii\helpers\ArrayHelper;
use yii\widgets\Pjax;
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\provider\PathRestorationProvider;
use yii2\extensions\psrbridge\tests\support\stub\ErrorHandlerSpy;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

use function array_flip;
use function array_intersect_key;
use function array_slice;
use function array_unique;
use function count;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function dirname;
use function is_countable;

/**
 * Unit tests for the {@see Application} class reinitialization behavior in stateless mode.
 *
 * {@see PathRestorationProvider} for test case data providers.
 */
#[Group('http')]
final class ApplicationReinitializationTest extends TestCase
{
    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testApplicationStateTransitionsCorrectlyDuringReinitialization(): void
    {
        $app = ApplicationFactory::stateless();

        // First request
        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            Application::STATE_END,
            $app->state,
            'Application state should be STATE_END after first request.',
        );

        // Second request - reinitialization should properly transition states
        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            Application::STATE_END,
            $app->state,
            'Application state should be STATE_END after subsequent request.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testComponentRegisteredBeforeFirstRequestIsPreserved(): void
    {
        $service = new stdClass();

        $app = ApplicationFactory::stateless();

        $app->set(
            'workerService',
            $service,
        );

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            $service,
            $app->get('workerService'),
            'Worker-level component must keep its instance.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testComponentRegisteredDuringRequestIsPreservedWhenPersistent(): void
    {
        $service = new stdClass();

        $app = ApplicationFactory::stateless(
            [
                'persistentComponents' => [
                    'db',
                    'cache',
                    'pool*',
                ],
            ],
        );

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $app->set(
            'poolPrimary',
            $service,
        );

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            $service,
            $app->get('poolPrimary'),
            'Persistent pattern must keep the instance.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testComponentRegisteredDuringRequestIsRemovedBeforeNextRequest(): void
    {
        $app = ApplicationFactory::stateless();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        // registered by an action or a bootstrap component for the current visitor only.
        $app->set(
            'requestService',
            new stdClass(),
        );

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertFalse(
            $app->has('requestService'),
            'Request-level component must not survive.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testMultipleRequestsWithReinitialization(): void
    {
        $app = ApplicationFactory::stateless();

        // Simulate multiple requests to verify stability
        for ($i = 0; $i < 10; $i++) {
            $response = $app->handle(
                HelperFactory::createRequest(
                    'GET',
                    'site/index',
                ),
            );

            $this->assertSiteIndexJsonResponse($response);

            self::assertSame(
                $app,
                Yii::$app,
                "Yii::\$app should remain consistent after request #{$i}.",
            );
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testPersistentComponentAddedToListWithPatternsRestoresItsEventHandlers(): void
    {
        $app = ApplicationFactory::stateless(['components' => ['mailer' => ['class' => Component::class]]]);

        $app->persistentComponents = ['queue*'];

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        // the list changes during the request; the component is loaded before anything else reads the list.
        $app->persistentComponents = [
            'queue*',
            'mailer',
        ];

        /**
         * @var Component $mailer
         */
        $mailer = $app->get('mailer');

        $mailer->on(
            'ping',
            static fn(): null => null,
        );

        $app->finalize();

        self::assertFalse(
            $mailer->hasEventHandlers('ping'),
            'Handler attached during the request must be removed.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testPersistentComponentEntryChangedThroughReferenceAppliesToNextRequest(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'mailer' => ['class' => Component::class],
                    'queueMain' => ['class' => Component::class],
                ],
            ],
        );

        $entry = 'mailer';

        // the list holds a reference, so the entry changes without the list being assigned again.
        $app->persistentComponents = [&$entry];

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $mailer = $app->get('mailer');
        $queue = $app->get('queueMain');

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            $mailer,
            $app->get('mailer'),
            'Listed ID must keep the loaded instance.',
        );
        self::assertNotSame(
            $queue,
            $app->get('queueMain'),
            'Unlisted component must be created again.',
        );

        $queue = $app->get('queueMain');

        $entry = 'queue*';

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertNotSame(
            $mailer,
            $app->get('mailer'),
            'Replaced entry must stop keeping the instance.',
        );
        self::assertSame(
            $queue,
            $app->get('queueMain'),
            'New entry must keep the loaded instance.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testPersistentComponentLoadedBeforeFirstRequestIsRebuiltOnceItStopsBeingPersistent(): void
    {
        $app = ApplicationFactory::stateless(['components' => ['mailer' => ['class' => Component::class]]]);

        $app->persistentComponents = ['mailer'];

        $mailer = new Component();

        // instance the worker loads before its first request, for example to warm a connection.
        $app->set(
            'mailer',
            $mailer,
        );

        $app->get('mailer');

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            $mailer,
            $app->get('mailer'),
            'Loaded persistent instance must be kept.',
        );

        $app->persistentComponents = [];

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertNotSame(
            $mailer,
            $app->get('mailer'),
            'Removed ID must be rebuilt from its configured definition.',
        );

        $app->finalize();
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testPersistentComponentsArePreservedAcrossReinitialization(): void
    {
        $app = ApplicationFactory::stateless();

        $response1 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response1);

        $cache1 = $app->cache;

        // Second request
        $response2 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response2);

        $cache2 = $app->cache;

        self::assertSame(
            $cache1,
            $cache2,
            'Persistent cache component should maintain the same instance across reinitialization.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testPersistentComponentsChangedAtRuntimeApplyToNextRequest(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'mailer' => ['class' => Component::class],
                    'queueMain' => ['class' => Component::class],
                ],
            ],
        );

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $mailer = $app->get('mailer');
        $queue = $app->get('queueMain');

        $app->persistentComponents = [
            'mailer',
            'queue*',
        ];

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            $mailer,
            $app->get('mailer'),
            'Added ID must keep the loaded instance.',
        );
        self::assertSame(
            $queue,
            $app->get('queueMain'),
            'Added pattern must keep the loaded instance.',
        );

        $app->persistentComponents = [];

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertNotSame(
            $mailer,
            $app->get('mailer'),
            'Removed ID must stop keeping the instance.',
        );
        self::assertNotSame(
            $queue,
            $app->get('queueMain'),
            'Removed pattern must stop keeping the instance.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testPersistentCoreComponentKeepsInstanceAndConfigurationAcrossReinitialization(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => ['formatter' => ['nullDisplay' => 'not set']],
                'persistentComponents' => [
                    'db',
                    'cache',
                    'formatter',
                ],
            ],
        );

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $formatter = $app->formatter;

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            $formatter,
            $app->formatter,
            'Persistent core component must keep its instance.',
        );
        self::assertSame(
            'not set',
            $app->formatter->nullDisplay,
            'Configured value must not fall back to the core default.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testPersistentErrorHandlerStillAnswersLaterRequests(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'persistentComponents' => [
                    'db',
                    'cache',
                    'errorHandler',
                ],
            ],
        );

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $app->finalize();

        // Yii calls `exit(1)` during reinitialization when the error handler definition is missing.
        $response = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            200,
            $response->getStatusCode(),
            'Later request must be answered.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationAppliesConfiguredTimeZoneToEveryRequest(): void
    {
        $timeZone = date_default_timezone_get();

        $configured = $timeZone === 'America/Caracas' ? 'Europe/Madrid' : 'America/Caracas';

        $app = ApplicationFactory::stateless(['timeZone' => $configured]);

        try {
            for ($i = 0; $i < 3; $i++) {
                $app->handle(
                    HelperFactory::createRequest(
                        'GET',
                        'site/index',
                    ),
                );

                self::assertSame(
                    $configured,
                    $app->getTimeZone(),
                    "Request #{$i} must run in the configured time zone.",
                );

                // zone an action changes for the current visitor only.
                $app->setTimeZone('Asia/Tokyo');
                $app->finalize();
            }
        } finally {
            date_default_timezone_set($timeZone);
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationHandlesErrorsCorrectly(): void
    {
        $app = ApplicationFactory::stateless(['components' => ['errorHandler' => ['errorAction' => null]]]);

        // First request - success
        $response1 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response1);

        // Second request - error
        $response2 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/trigger-exception',
            ),
        );

        self::assertSame(
            500,
            $response2->getStatusCode(),
            "Expected HTTP '500' for route 'site/trigger-exception'.",
        );

        // Third request - success again (verify recovery)
        $response3 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response3);
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     * @throws ReflectionException if the property does not exist or is inaccessible.
     */
    public function testReinitializationKeepsConfigAdjustedAfterParentPreInit(): void
    {
        /**
         * @var array<string, mixed> $config
         */
        $config = ReflectionHelper::inaccessibleProperty(
            ApplicationFactory::stateless(
                [
                    'name' => 'Configured',
                    'persistentComponents' => [
                        'db',
                        'cache',
                        'mailer',
                    ],
                    'components' => ['mailer' => ['class' => Component::class]],
                ],
            ),
            'config',
        );

        $app = new class ($config) extends Application {
            public int $preparations = 0;

            /**
             * @param array<mixed> $config
             */
            public function preInit(&$config): void
            {
                parent::preInit($config);

                $this->preparations++;

                $config = ArrayHelper::merge(
                    $config,
                    [
                        'name' => "Adjusted {$this->preparations}",
                        'components' => [
                            'extra' => ['class' => Component::class],
                            'formatter' => ['nullDisplay' => "adjusted {$this->preparations}"],
                        ],
                    ],
                );
            }
        };

        for ($i = 1; $i <= 3; $i++) {
            $app->handle(
                HelperFactory::createRequest(
                    'GET',
                    'site/index',
                ),
            );

            self::assertSame(
                "Adjusted {$i}",
                $app->name,
                "Adjusted property must apply to request #{$i}.",
            );
            self::assertSame(
                "adjusted {$i}",
                $app->formatter->nullDisplay,
                "Adjusted core component must apply to request #{$i}.",
            );
            self::assertFalse(
                $app->has('extra', true),
                "Added component must be defined again for request #{$i}.",
            );
            self::assertInstanceOf(
                Component::class,
                $app->get('extra'),
                "Added component must be available in request #{$i}.",
            );

            $app->get('mailer');

            $app->name = 'Changed';

            $app->finalize();
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationKeepsNoStateOfComponentIdsRegisteredDuringRequests(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'persistentComponents' => [
                    'db',
                    'cache',
                    'pool*',
                ],
            ],
        );

        $sizes = [];

        for ($i = 0; $i < 5; $i++) {
            $app->handle(
                HelperFactory::createRequest(
                    'GET',
                    'site/index',
                ),
            );

            // one new ID per request, as an action that names a component after the current visitor.
            $app->set(
                "visitor{$i}",
                ['class' => Component::class],
            );

            $app->get("visitor{$i}");

            $app->finalize();

            $size = 0;

            foreach (new ReflectionClass(Application::class)->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() === Application::class) {
                    $value = $property->getValue($app);

                    $size += is_countable($value) ? count($value, COUNT_RECURSIVE) : 0;
                }
            }

            $sizes[] = $size;
        }

        // the first request builds the worker state; every later one must leave it at the same size.
        self::assertCount(
            1,
            array_unique(array_slice($sizes, 1)),
            'Bridge state must not grow with the number of requests.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationPreservesAliases(): void
    {
        $app = ApplicationFactory::stateless();

        // First request
        $response1 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response1);

        $webAlias1 = Yii::getAlias('@web');
        $webrootAlias1 = Yii::getAlias('@webroot');

        // Second request
        $response2 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response2);

        $webAlias2 = Yii::getAlias('@web');
        $webrootAlias2 = Yii::getAlias('@webroot');

        self::assertSame(
            $webAlias1,
            $webAlias2,
            '@web alias should be preserved across reinitialization.',
        );
        self::assertSame(
            $webrootAlias1,
            $webrootAlias2,
            '@webroot alias should be preserved across reinitialization.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationPreservesLanguageSetBeforeFirstRequest(): void
    {
        $app = ApplicationFactory::stateless();

        $app->language = 'pt-BR';

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $app->language = 'es-ES';

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            'pt-BR',
            $app->language,
            'Worker-level language must be restored.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationResetsDataProviderCounter(): void
    {
        $app = ApplicationFactory::stateless();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        // data providers an action creates without an explicit ID for the current visitor.
        new ArrayDataProvider();
        new ArrayDataProvider();

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $dataProvider = new ArrayDataProvider();

        self::assertNull(
            $dataProvider->id,
            'First data provider of a request must not get a numbered ID.',
        );

        $pagination = $dataProvider->getPagination();
        $sort = $dataProvider->getSort();

        self::assertInstanceOf(
            Pagination::class,
            $pagination,
            'Pagination must be enabled.',
        );
        self::assertSame(
            'page',
            $pagination->pageParam,
            "Page parameter must be 'page'.",
        );
        self::assertInstanceOf(
            Sort::class,
            $sort,
            'Sorting must be enabled.',
        );
        self::assertSame(
            'sort',
            $sort->sortParam,
            "Sort parameter must be 'sort'.",
        );
        self::assertSame(
            'dp-1',
            new ArrayDataProvider()->id,
            "Second data provider of a request must be 'dp-1'.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationResetsWidgetCountersAndStack(): void
    {
        $app = ApplicationFactory::stateless();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        // widgets rendered for the current visitor, the last one left open by a failed render.
        new Widget()->getId();

        Widget::begin();

        $pjax = new ReflectionClass(Pjax::class);
        $widget = new ReflectionClass(Widget::class);

        $pjax->setStaticPropertyValue('counter', 2);

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            [],
            $widget->getStaticPropertyValue('stack'),
            'Widget left open by the previous request must not survive.',
        );
        self::assertSame(
            0,
            $pjax->getStaticPropertyValue('counter'),
            'Pjax counter must restart.',
        );
        self::assertSame(
            'w0',
            new Widget()->getId(),
            "First automatic widget ID must be 'w0'.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationRestoresApplicationAliasWhenBasePathIsUnchanged(): void
    {
        $app = ApplicationFactory::stateless();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $basePath = $app->getBasePath();

        // alias an action changes for the current visitor only; the base path stays as configured.
        Yii::setAlias('@app', '/changed');

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            $basePath,
            Yii::getAlias('@app'),
            "Alias '@app' must point to the base path again.",
        );
        self::assertSame(
            $basePath,
            $app->getBasePath(),
            'Base path must stay as configured.',
        );

        $app->finalize();
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationRestoresConfiguredPathsAndAliases(): void
    {
        $basePath = dirname(__DIR__, 3);

        $app = ApplicationFactory::stateless(
            [
                'vendorPath' => "{$basePath}/vendor",
                'runtimePath' => "{$basePath}/runtime",
            ],
        );

        $configured = [
            'basePath' => $basePath,
            'vendorPath' => "{$basePath}/vendor",
            'runtimePath' => "{$basePath}/runtime",
            '@app' => $basePath,
            '@vendor' => "{$basePath}/vendor",
            '@runtime' => "{$basePath}/runtime",
        ];

        for ($i = 0; $i < 3; $i++) {
            $app->handle(
                HelperFactory::createRequest(
                    'GET',
                    'site/index',
                ),
            );

            self::assertSame(
                $configured,
                [
                    'basePath' => $app->getBasePath(),
                    'vendorPath' => $app->getVendorPath(),
                    'runtimePath' => $app->getRuntimePath(),
                    '@app' => Yii::getAlias('@app'),
                    '@vendor' => Yii::getAlias('@vendor'),
                    '@runtime' => Yii::getAlias('@runtime'),
                ],
                "Configured paths must apply to request #{$i}.",
            );

            // paths and aliases an action changes for the current visitor only.
            $app->setBasePath(__DIR__);
            $app->setVendorPath(__DIR__);
            $app->setRuntimePath(__DIR__);

            Yii::setAlias('@app', '/changed');
            Yii::setAlias('@vendor', '/changed');
            Yii::setAlias('@runtime', '/changed');

            $app->finalize();
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationRestoresLocaleStateChangedDuringRequest(): void
    {
        $timeZone = date_default_timezone_get();

        $app = ApplicationFactory::stateless();

        try {
            $app->handle(
                HelperFactory::createRequest(
                    'GET',
                    'site/index',
                ),
            );

            // state an action or a locale component changes for the current visitor only.
            $app->language = 'es-ES';
            $app->sourceLanguage = 'es-ES';

            $app->setTimeZone($timeZone === 'America/Caracas' ? 'Europe/Madrid' : 'America/Caracas');

            $app->finalize();

            $app->handle(
                HelperFactory::createRequest(
                    'GET',
                    'site/index',
                ),
            );

            self::assertSame(
                'en-US',
                $app->language,
                'Language of the previous request must not survive.',
            );
            self::assertSame(
                'en-US',
                $app->sourceLanguage,
                'Source language of the previous request must not survive.',
            );
            self::assertSame(
                $timeZone,
                $app->getTimeZone(),
                'Time zone of the previous request must not survive.',
            );
        } finally {
            date_default_timezone_set($timeZone);
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(PathRestorationProvider::class, 'aliases')]
    public function testReinitializationRestoresPathAliasChangedAfterPathsSettled(string $alias): void
    {
        $basePath = dirname(__DIR__, 3);

        $app = ApplicationFactory::stateless(
            [
                'vendorPath' => "{$basePath}/vendor",
                'runtimePath' => "{$basePath}/runtime",
            ],
        );

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $expected = Yii::getAlias($alias);

        // alias an action changes for the current visitor only; the paths stay as configured.
        Yii::setAlias($alias, '/changed');

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            $expected,
            Yii::getAlias($alias),
            'Alias must point to its path again.',
        );

        $app->finalize();
    }

    /**
     * @param Closure(\yii\base\Application): string $read Reads the path.
     * @param Closure(\yii\base\Application, string): void $change Sets the path.
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(PathRestorationProvider::class, 'paths')]
    public function testReinitializationRestoresPathChangedWhileAliasesStay(Closure $read, Closure $change): void
    {
        $basePath = dirname(__DIR__, 3);

        $app = ApplicationFactory::stateless(
            [
                'vendorPath' => "{$basePath}/vendor",
                'runtimePath' => "{$basePath}/runtime",
            ],
        );

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $aliases = Yii::$aliases;

        $expected = $read($app);

        // path an action changes for the current visitor only, with the aliases put back as they were.
        $change($app, __DIR__);

        Yii::$aliases = $aliases;

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            $expected,
            $read($app),
            'Path must be the configured one again.',
        );

        $app->finalize();
    }

    /**
     * @param list<string> $configured Names of the configured paths, in the order Yii sets them.
     *
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(PathRestorationProvider::class, 'configuredPaths')]
    public function testReinitializationSetsConfiguredPathsAgainOnlyAfterChange(array $configured): void
    {
        $basePath = dirname(__DIR__, 3);

        $paths = [
            'vendorPath' => "{$basePath}/vendor",
            'runtimePath' => "{$basePath}/runtime",
        ];

        $app = ApplicationFactory::pathSpy(array_intersect_key($paths, array_flip($configured)));

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $app->finalize();

        $app->pathCalls = [];

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            [],
            $app->pathCalls,
            'Unchanged paths must not be set again.',
        );

        // alias an action changes for the current visitor only.
        Yii::setAlias('@app', '/changed');

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            $configured,
            $app->pathCalls,
            'Configured paths must be set again after a change.',
        );

        $app->finalize();
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationUnregistersPreviousErrorHandler(): void
    {
        ErrorHandlerSpy::reset();

        $app = ApplicationFactory::stateless(['components' => ['errorHandler' => ['class' => ErrorHandlerSpy::class]]]);

        $response1 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response1);

        self::assertSame(
            0,
            ErrorHandlerSpy::$unregisterCalls,
            'The first request should not unregister an error handler on a fresh application instance.',
        );

        $response2 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse(
            $response2,
        );
        self::assertSame(
            1,
            ErrorHandlerSpy::$unregisterCalls,
            'The previous error handler should be unregistered before application reinitialization.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationWithCustomComponentConfiguration(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'persistentComponents' => ['customPersistent'],
                'components' => ['customPersistent' => ['class' => Component::class]],
            ],
        );

        // First request
        $response1 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response1);

        $customComponent1 = $app->get('customPersistent');

        // Second request
        $response2 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response2);

        $customComponent2 = $app->get('customPersistent');

        self::assertSame(
            $customComponent1,
            $customComponent2,
            'Custom persistent component should maintain the same instance across reinitialization.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testRequestScopedComponentsAreRecreatedOnEachRequest(): void
    {
        $app = ApplicationFactory::stateless();

        $response1 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response1);

        $request1 = $app->request;
        $response1Component = $app->response;

        $response2 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/statuscode',
            ),
        );

        self::assertSame(
            201,
            $response2->getStatusCode(),
            "Expected HTTP '201' for route 'site/statuscode'.",
        );

        $request2 = $app->request;
        $response2Component = $app->response;

        self::assertNotSame(
            $request1,
            $request2,
            'Request component should be a new instance on each request.',
        );
        self::assertNotSame(
            $response1Component,
            $response2Component,
            'Response component should be a new instance on each request.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testYiiAppReferenceIsMaintainedAcrossRequests(): void
    {
        $app = ApplicationFactory::stateless();

        $response1 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response1);

        self::assertSame(
            $app,
            Yii::$app,
            'Yii::$app should reference the same Application instance after first request.',
        );

        $response2 = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response2);

        self::assertSame(
            $app,
            Yii::$app,
            'Yii::$app should reference the same Application instance after subsequent requests.',
        );
    }
}
