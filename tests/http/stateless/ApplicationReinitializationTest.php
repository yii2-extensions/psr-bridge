<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use stdClass;
use Yii;
use yii\base\{Component, InvalidConfigException, Widget};
use yii\data\{ArrayDataProvider, Pagination, Sort};
use yii\widgets\Pjax;
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};
use yii2\extensions\psrbridge\tests\support\stub\ErrorHandlerSpy;

use function date_default_timezone_get;
use function date_default_timezone_set;

/**
 * Unit tests for the {@see Application} class reinitialization behavior in stateless mode.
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
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            Application::STATE_END,
            $app->state,
            'Application state should be STATE_END after first request.',
        );

        // Second request - reinitialization should properly transition states
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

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

        $app->set('workerService', $service);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));
        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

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

        $app = ApplicationFactory::stateless(['persistentComponents' => ['db', 'cache', 'pool*']]);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));
        $app->set('poolPrimary', $service);
        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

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

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        // registered by an action or a bootstrap component for the current visitor only.
        $app->set('requestService', new stdClass());
        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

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
            $response = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            $this->assertSiteIndexJsonResponse(
                $response,
            );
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
    public function testPersistentComponentsArePreservedAcrossReinitialization(): void
    {
        $app = ApplicationFactory::stateless();

        $response1 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response1,
        );

        $cache1 = $app->cache;

        // Second request
        $response2 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response2,
        );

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
    public function testPersistentCoreComponentKeepsInstanceAndConfigurationAcrossReinitialization(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => ['formatter' => ['nullDisplay' => 'not set']],
                'persistentComponents' => ['db', 'cache', 'formatter'],
            ],
        );

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $formatter = $app->formatter;

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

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
        $app = ApplicationFactory::stateless(['persistentComponents' => ['db', 'cache', 'errorHandler']]);

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));
        $app->finalize();

        // Yii calls `exit(1)` during reinitialization when the error handler definition is missing.
        $response = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        self::assertSame(
            200,
            $response->getStatusCode(),
            'Later request must be answered.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationHandlesErrorsCorrectly(): void
    {
        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'errorHandler' => ['errorAction' => null],
                ],
            ],
        );

        // First request - success
        $response1 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response1,
        );

        // Second request - error
        $response2 = $app->handle(HelperFactory::createRequest('GET', 'site/trigger-exception'));

        self::assertSame(
            500,
            $response2->getStatusCode(),
            "Expected HTTP '500' for route 'site/trigger-exception'.",
        );

        // Third request - success again (verify recovery)
        $response3 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response3,
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationPreservesAliases(): void
    {
        $app = ApplicationFactory::stateless();

        // First request
        $response1 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response1,
        );

        $webAlias1 = Yii::getAlias('@web');
        $webrootAlias1 = Yii::getAlias('@webroot');

        // Second request
        $response2 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response2,
        );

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

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $app->language = 'es-ES';

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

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

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        // data providers an action creates without an explicit ID for the current visitor.
        new ArrayDataProvider();
        new ArrayDataProvider();

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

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
            (new ArrayDataProvider())->id,
            "Second data provider of a request must be 'dp-1'.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationResetsWidgetCountersAndStack(): void
    {
        $app = ApplicationFactory::stateless();

        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        // widgets rendered for the current visitor, the last one left open by a failed render.
        (new Widget())->getId();
        Widget::begin();

        $pjax = new ReflectionClass(Pjax::class);
        $widget = new ReflectionClass(Widget::class);

        $pjax->setStaticPropertyValue('counter', 2);

        $app->finalize();
        $app->handle(HelperFactory::createRequest('GET', 'site/index'));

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
            (new Widget())->getId(),
            "First automatic widget ID must be 'w0'.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testReinitializationRestoresLocaleStateChangedDuringRequest(): void
    {
        $timeZone = date_default_timezone_get();

        $app = ApplicationFactory::stateless();

        try {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            // state an action or a locale component changes for the current visitor only.
            $app->language = 'es-ES';
            $app->sourceLanguage = 'es-ES';

            $app->setTimeZone($timeZone === 'America/Caracas' ? 'Europe/Madrid' : 'America/Caracas');
            $app->finalize();
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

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
    public function testReinitializationUnregistersPreviousErrorHandler(): void
    {
        ErrorHandlerSpy::reset();

        $app = ApplicationFactory::stateless(
            [
                'components' => [
                    'errorHandler' => [
                        'class' => ErrorHandlerSpy::class,
                    ],
                ],
            ],
        );

        $response1 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response1,
        );
        self::assertSame(
            0,
            ErrorHandlerSpy::$unregisterCalls,
            'The first request should not unregister an error handler on a fresh application instance.',
        );

        $response2 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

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
                'components' => [
                    'customPersistent' => [
                        'class' => Component::class,
                    ],
                ],
            ],
        );

        // First request
        $response1 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response1,
        );

        $customComponent1 = $app->get('customPersistent');

        // Second request
        $response2 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response2,
        );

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

        $response1 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response1,
        );

        $request1 = $app->request;
        $response1Component = $app->response;

        $response2 = $app->handle(HelperFactory::createRequest('GET', 'site/statuscode'));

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

        $response1 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response1,
        );
        self::assertSame(
            $app,
            Yii::$app,
            'Yii::$app should reference the same Application instance after first request.',
        );

        $response2 = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response2,
        );
        self::assertSame(
            $app,
            Yii::$app,
            'Yii::$app should reference the same Application instance after subsequent requests.',
        );
    }
}
