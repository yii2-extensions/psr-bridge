<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use ArrayObject;
use PHPUnit\Framework\Attributes\Group;
use stdClass;
use Yii;
use yii\base\InvalidConfigException;
use yii\di\{Container, NotInstantiableException};
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\support\stub\ErrorHandlerWithContext;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

use function html_entity_decode;

/**
 * Unit tests for the container singletons that {@see Application} registers again before each request in stateless
 * mode.
 */
#[Group('http')]
final class ApplicationContainerTest extends TestCase
{
    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a service cannot be instantiated.
     */
    public function testErrorHandlerReceivesRequestScopedSingletonOfCurrentRequest(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'container' => ['singletons' => [stdClass::class => null]],
                'requestScopedSingletons' => [stdClass::class],
                'components' => ['errorHandler' => ['class' => ErrorHandlerWithContext::class]],
            ],
        );

        // resolved by the worker script before the loop starts.
        $startup = Yii::$container->get(stdClass::class);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $previous = Yii::$container->get(stdClass::class);
        $errorHandler = $app->errorHandler;

        self::assertInstanceOf(
            ErrorHandlerWithContext::class,
            $errorHandler,
            'Configured error handler class must be used.',
        );
        self::assertNotSame(
            $startup,
            $errorHandler->context,
            'Error handler of the first request must not receive the startup instance.',
        );
        self::assertSame(
            $previous,
            $errorHandler->context,
            'Error handler and later callers must share one instance on the first request.',
        );

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $errorHandler = $app->errorHandler;

        self::assertInstanceOf(
            ErrorHandlerWithContext::class,
            $errorHandler,
            'Configured error handler class must be used.',
        );
        self::assertNotSame(
            $previous,
            $errorHandler->context,
            'Error handler must not receive the previous instance.',
        );
        self::assertSame(
            Yii::$container->get(stdClass::class),
            $errorHandler->context,
            'Error handler and later callers must share one instance.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testHandleAnswersWithServerErrorWhenRequestScopedSingletonIsNotInConfig(): void
    {
        $app = ApplicationFactory::stateless(['requestScopedSingletons' => ['missingService']]);

        $response = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Unknown singleton ID must fail the request.',
        );
        self::assertStringContainsString(
            "Request-scoped singleton 'missingService' must be defined in 'container.singletons'",
            html_entity_decode($response->getBody()->getContents(), ENT_QUOTES | ENT_HTML5),
            'Error must name the missing singleton ID.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testHandleAnswersWithServerErrorWhenRequestScopedSingletonIsPrebuiltInstance(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'container' => ['singletons' => ['visitorContext' => new stdClass()]],
                'requestScopedSingletons' => ['visitorContext'],
            ],
        );

        $response = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Prebuilt instance must fail the request.',
        );
        self::assertStringContainsString(
            "'visitorContext' must be defined in 'container.singletons' as a class, a configuration array or a closure",
            html_entity_decode($response->getBody()->getContents(), ENT_QUOTES | ENT_HTML5),
            'Error must state the accepted definitions.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testHandleAnswersWithServerErrorWhenRequestScopedSingletonWrapsPrebuiltInstance(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'container' => ['singletons' => ['visitorContext' => [new stdClass(), []]]],
                'requestScopedSingletons' => ['visitorContext'],
            ],
        );

        $response = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            500,
            $response->getStatusCode(),
            'Prebuilt instance with constructor parameters must fail the request.',
        );
    }

    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a service cannot be instantiated.
     */
    public function testRequestScopedSingletonAcceptsNullAndClosureDefinitions(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'container' => [
                    'singletons' => [
                        stdClass::class => null,
                        'visitorContext' => static fn(): stdClass => new stdClass(),
                    ],
                ],
                'requestScopedSingletons' => [stdClass::class, 'visitorContext'],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $byClass = Yii::$container->get(stdClass::class);
        $byClosure = Yii::$container->get('visitorContext');

        $app->finalize();

        $response = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            200,
            $response->getStatusCode(),
            "A 'null' or closure definition must be accepted.",
        );
        self::assertNotSame(
            $byClass,
            Yii::$container->get(stdClass::class),
            "Singleton with a 'null' definition must be created again.",
        );
        self::assertNotSame(
            $byClosure,
            Yii::$container->get('visitorContext'),
            'Singleton with a closure definition must be created again.',
        );
    }

    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a service cannot be instantiated.
     */
    public function testRequestScopedSingletonIsCreatedAgainForEachRequest(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'container' => [
                    'singletons' => [
                        'visitorContext' => stdClass::class,
                        'workerRegistry' => stdClass::class,
                    ],
                ],
                'requestScopedSingletons' => ['visitorContext'],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $visitorContext = Yii::$container->get('visitorContext');
        $workerRegistry = Yii::$container->get('workerRegistry');

        self::assertSame(
            $visitorContext,
            Yii::$container->get('visitorContext'),
            'Instance must be shared within one request.',
        );

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertNotSame(
            $visitorContext,
            Yii::$container->get('visitorContext'),
            'Listed singleton must not survive the request.',
        );
        self::assertSame(
            $workerRegistry,
            Yii::$container->get('workerRegistry'),
            'Unlisted singleton must stay worker-lifetime.',
        );
    }

    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a service cannot be instantiated.
     */
    public function testRequestScopedSingletonKeepsConstructorParametersFromConfig(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'container' => [
                    'singletons' => [
                        'visitorContext' => [['class' => stdClass::class, 'tenant' => 'configured'], []],
                    ],
                ],
                'requestScopedSingletons' => ['visitorContext'],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $visitorContext = Yii::$container->get('visitorContext');

        self::assertInstanceOf(
            stdClass::class,
            $visitorContext,
            'Singleton must resolve to the configured class.',
        );

        $visitorContext->tenant = 'visitor';

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $visitorContext = Yii::$container->get('visitorContext');

        self::assertInstanceOf(
            stdClass::class,
            $visitorContext,
            'Singleton must resolve to the configured class.',
        );
        self::assertSame(
            'configured',
            $visitorContext->tenant,
            'Definition from the config must be applied again.',
        );
    }

    /**
     * @throws InvalidConfigException   if the configuration is invalid or incomplete.
     * @throws NotInstantiableException if a service cannot be instantiated.
     */
    public function testRequestScopedSingletonResolvedDuringWorkerStartupIsNotReusedByRequests(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'container' => [
                    'singletons' => [
                        'visitorContext' => ArrayObject::class,
                        'workerRegistry' => ArrayObject::class,
                    ],
                ],
                'requestScopedSingletons' => ['visitorContext'],
            ],
        );

        // resolved by the worker script before the loop starts.
        $startupContext = Yii::$container->get('visitorContext');
        $startupRegistry = Yii::$container->get('workerRegistry');

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $firstContext = Yii::$container->get('visitorContext');
        $firstRegistry = Yii::$container->get('workerRegistry');

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $secondContext = Yii::$container->get('visitorContext');
        $secondRegistry = Yii::$container->get('workerRegistry');

        $app->finalize();

        self::assertNotSame(
            $startupContext,
            $firstContext,
            'First request must not reuse the startup instance.',
        );
        self::assertNotSame(
            $firstContext,
            $secondContext,
            'Second request must not reuse the first request instance.',
        );
        self::assertNotSame(
            $startupContext,
            $secondContext,
            'Second request must not reuse the startup instance.',
        );
        self::assertSame(
            [$startupRegistry, $startupRegistry],
            [$firstRegistry, $secondRegistry],
            'Unlisted singleton must keep its identity.',
        );
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        // singletons registered by these tests would otherwise resolve for the tests that run afterwards.
        Yii::$container = new Container();
    }
}
