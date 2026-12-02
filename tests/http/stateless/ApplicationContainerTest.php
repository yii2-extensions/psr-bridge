<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use PHPUnit\Framework\Attributes\Group;
use stdClass;
use Yii;
use yii\base\InvalidConfigException;
use yii\di\NotInstantiableException;
use yii2\extensions\psrbridge\http\Application;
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
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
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
}
