<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use Psr\Http\Message\ResponseFactoryInterface;
use WeakReference;
use Yii;
use yii\base\InvalidConfigException;
use yii\di\Instance;
use yii2\extensions\psrbridge\di\{Container, LazyService};
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\provider\ContainerProvider;
use yii2\extensions\psrbridge\tests\support\stub\ApplicationWithYiiContainer;
use yii2\extensions\psrbridge\tests\support\stub\di\{Color, CustomContainer, Engine, PlainList};
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

/**
 * Unit tests for the container {@see Application} installs in `Yii::$container` when the worker starts.
 *
 * {@see ContainerProvider} for test case data providers.
 */
#[Group('http')]
final class ApplicationContainerReplacementTest extends TestCase
{
    private \yii\di\Container|null $previousContainer = null;

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testActionReceivesOnlyRegisteredClasses(): void
    {
        $app = ApplicationFactory::stateless();

        $unregistered = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'part/index',
            ),
        );

        $app->finalize();

        Yii::$container->set(
            Color::class,
            ['name' => 'red'],
        );

        $registered = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'part/index',
            ),
        );

        self::assertSame(
            '{"color":null}',
            $unregistered->getBody()->getContents(),
            "Nullable parameter must stay 'null' although the container could create the class.",
        );
        self::assertSame(
            '{"color":"red"}',
            $registered->getBody()->getContents(),
            'Registered class must be injected.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testApplicationContainerIsKept(): void
    {
        $custom = new CustomContainer();

        Yii::$container = $custom;

        ApplicationFactory::stateless();

        self::assertSame(
            $custom,
            Yii::$container,
            "Subclass of Yii's container must not be replaced.",
        );
        self::assertTrue(
            $custom->has(ResponseFactoryInterface::class),
            'Configuration must be applied to it.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testEntriesRegisteredBeforeTheWorkerStartsCarryOver(): void
    {
        $yii = new \yii\di\Container(['resolveArrays' => true]);

        $yii->set(
            'engine',
            Engine::class,
            [3],
        );
        $yii->set(
            'color',
            [
                'class' => Color::class,
                'name' => 'red',
            ],
        );
        $yii->setSingleton(
            'built',
            Engine::class,
        );
        $yii->setSingleton(
            'pending',
            PlainList::class,
            [[Instance::of('built')]],
        );

        $built = $yii->get('built');

        Yii::$container = $yii;

        ApplicationFactory::stateless();

        $container = Yii::$container;

        self::assertInstanceOf(
            Container::class,
            $container,
            "Yii's container must be replaced.",
        );
        self::assertEquals(
            [
                new Engine(3),
                new Color(['name' => 'red']),
            ],
            [
                $container->get('engine'),
                $container->get('color'),
            ],
            'Arguments and property values must be kept.',
        );
        self::assertSame(
            $built,
            $container->get('built'),
            'Singleton already built must be the same object.',
        );
        self::assertFalse(
            $container->hasSingleton('pending', true),
            'Singleton not built yet must stay so.',
        );
        self::assertEquals(
            new PlainList([$built]),
            $container->get('pending'),
            'Setting for references inside arrays must be kept.',
        );
        self::assertFalse(
            $container->hasSingleton('engine'),
            'Entry that is not a singleton must stay so.',
        );
        self::assertTrue(
            $container->has(ResponseFactoryInterface::class),
            'Configuration must be applied to the new container.',
        );
        self::assertFalse(
            $yii->has(ResponseFactoryInterface::class),
            'Replaced container must stay as it was.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testInstalledContainerIsKeptByALaterApplication(): void
    {
        ApplicationFactory::stateless();

        $container = Yii::$container;

        ApplicationFactory::stateless();

        self::assertInstanceOf(
            Container::class,
            $container,
            "Yii's container must be replaced by default.",
        );
        self::assertSame(
            $container,
            Yii::$container,
            'Container must be installed once.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReplacementCanBeDisabled(): void
    {
        $container = Yii::$container;

        $app = ApplicationFactory::stateless(['replaceContainer' => false]);

        self::assertSame(
            $container,
            Yii::$container,
            'Configuration must decide.',
        );

        $response = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $this->assertSiteIndexJsonResponse($response);

        new ApplicationWithYiiContainer();

        self::assertSame(
            $container,
            Yii::$container,
            'Default of a subclass must decide when the configuration does not.',
        );

        new ApplicationWithYiiContainer(['replaceContainer' => true]);

        self::assertInstanceOf(
            Container::class,
            Yii::$container,
            'Configuration must win over the default of a subclass.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testRequestScopedSingletonIsBuiltOncePerRequest(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'container' => [
                    'singletons' => [
                        'scoped.color' => Color::class,
                        'worker.color' => Color::class,
                    ],
                ],
                'requestScopedSingletons' => ['scoped.color'],
            ],
        );

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $scoped = Yii::$container->get('scoped.color');
        $worker = Yii::$container->get('worker.color');

        self::assertInstanceOf(
            Container::class,
            Yii::$container,
            'Bridge container must be in use.',
        );
        self::assertSame(
            $scoped,
            Yii::$container->get('scoped.color'),
            'Singleton must be shared within a request.',
        );

        $app->finalize();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertNotSame(
            $scoped,
            Yii::$container->get('scoped.color'),
            'Request-scoped singleton must be created again.',
        );
        self::assertSame(
            $worker,
            Yii::$container->get('worker.color'),
            'Any other singleton must live as long as the worker.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[DataProviderExternal(ContainerProvider::class, 'lazyServiceContainers')]
    public function testRequestScopedSingletonWithLazyServiceUsesOnlyTheCurrentRequest(
        bool $replaceContainer,
        bool $proxy,
    ): void {
        $calls = 0;

        $configuration = static function () use (&$calls): array {
            ++$calls;

            $request = Yii::$app->request->getPsr7Request();

            // Retain the request itself to catch a singleton that outlives its visitor.
            return [
                'name' => $request->getHeaderLine('X-Color'),
                'shade' => $request,
            ];
        };

        $service = $proxy
            ? LazyService::proxy(Color::class, static fn(): Color => new Color($configuration()))
            : LazyService::ghost(Color::class, static fn(): array => [$configuration()]);

        $app = ApplicationFactory::stateless(
            [
                'container' => ['singletons' => [Color::class => $service]],
                'gcInterval' => 1,
                'replaceContainer' => $replaceContainer,
                'requestScopedSingletons' => [Color::class],
            ],
        );

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        $unused = WeakReference::create(Yii::$container->get(Color::class));

        $app->finalize(false);
        $app->clean();

        self::assertSame(
            0,
            $calls,
            'Cleanup must not initialize an unused singleton.',
        );

        $red = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'part/index',
                ['X-Color' => 'red'],
            ),
        );

        self::assertNull(
            $unused->get(),
            'Re-registration must release the unused service.',
        );
        self::assertSame(
            '{"color":"red"}',
            (string) $red->getBody(),
            'The action must receive the first color.',
        );
        self::assertSame(
            'red',
            Yii::$container->get(Color::class)->name,
            'Other callers must see the same state.',
        );
        self::assertSame(
            1,
            $calls,
            'A request must share one initialization.',
        );

        $previous = WeakReference::create(Yii::$container->get(Color::class));
        $previousRequest = WeakReference::create($app->request->getPsr7Request());

        $app->finalize();
        $app->clean();

        $blue = $app->handle(
            HelperFactory::createRequest(
                'GET',
                'part/index',
                ['X-Color' => 'blue'],
            ),
        );

        self::assertNull(
            $previous->get(),
            'The container must release the initialized singleton.',
        );
        self::assertSame(
            '{"color":"blue"}',
            (string) $blue->getBody(),
            'The next action must see its own color.',
        );
        self::assertSame(
            2,
            $calls,
            'The next visitor must get a fresh instance.',
        );

        $app->finalize();
        $app->clean();

        self::assertNull(
            $previousRequest->get(),
            'The previous PSR-7 request must be collectible.',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Yii::$container;

        Yii::$container = new \yii\di\Container();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            Yii::$container = $this->previousContainer ?? new \yii\di\Container();
        }
    }
}
