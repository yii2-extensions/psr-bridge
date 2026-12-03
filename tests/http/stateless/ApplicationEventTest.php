<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http\stateless;

use PHPUnit\Framework\Attributes\{Group, TestWith};
use yii\base\{Component, Event, InvalidConfigException};
use yii2\extensions\psrbridge\http\Application;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};
use yii2\extensions\psrbridge\tests\support\stub\EventComponent;

/**
 * Unit tests for {@see Application} event handling in stateless mode.
 */
#[Group('http')]
final class ApplicationEventTest extends TestCase
{
    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testEventRegistrationAndCleanupBetweenRequests(): void
    {
        $app = ApplicationFactory::stateless();

        $eventsCaptured = [];
        $trackedCounts = [];

        $app->on(
            Application::EVENT_BEFORE_REQUEST,
            static function (Event $event) use (&$eventsCaptured): void {
                $version = $event->sender instanceof Application ? $event->sender->version : 'unknown';
                $eventsCaptured[] = "before_request_{$version}";
            },
        );
        $app->on(
            Application::EVENT_AFTER_REQUEST,
            function (Event $event) use (&$eventsCaptured, &$trackedCounts): void {
                $version = $event->sender instanceof Application ? $event->sender->version : 'unknown';
                $eventsCaptured[] = "after_request_{$version}";

                $trackedCounts[] = $event->name;
            },
        );

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/index'));

        $this->assertSiteIndexJsonResponse(
            $response,
        );

        $app->finalize();

        self::assertCount(
            2,
            $eventsCaptured,
            'Expected both events to be triggered.',
        );
        self::assertContains(
            "before_request_{$app->version}",
            $eventsCaptured,
            "Expected new before event 'before_request_{$app->version}' to be triggered.",
        );
        self::assertContains(
            "after_request_{$app->version}",
            $eventsCaptured,
            "Expected new after event 'after_request_{$app->version}' to be triggered.",
        );

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/statuscode'));

        self::assertSame(
            201,
            $response->getStatusCode(),
            "Expected HTTP '201' for route 'site/statuscode'.",
        );
        self::assertSame(
            'text/html; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'text/html; charset=UTF-8' for route 'site/statuscode'.",
        );
        self::assertEmpty(
            $response->getBody()->getContents(),
            'Expected Response body should be empty.',
        );

        $app->finalize();

        self::assertCount(
            2,
            $eventsCaptured,
            'No additional BEFORE/AFTER events should be captured on the second request after cleanup.',
        );
        self::assertCount(
            1,
            $trackedCounts,
            'AFTER_REQUEST probe must not run again on the second request (handlers were cleaned).',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testGlobalEventCleanupWithoutSystemInterference(): void
    {
        $app = ApplicationFactory::stateless();

        $eventsTriggered = [];

        $app->on(
            Application::EVENT_BEFORE_REQUEST,
            static function () use (&$eventsTriggered): void {
                $eventsTriggered[] = 'app_before';
            },
        );
        $app->on(
            Application::EVENT_AFTER_REQUEST,
            static function () use (&$eventsTriggered): void {
                $eventsTriggered[] = 'app_after';
            },
        );

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/index'));

        $this->assertSiteIndexJsonResponse(
            $response,
        );

        $app->finalize();

        self::assertCount(
            2,
            $eventsTriggered,
            'Expected both events to be triggered.',
        );
        self::assertContains(
            'app_before',
            $eventsTriggered,
            "Expected new before event 'app_before' to be triggered.",
        );
        self::assertContains(
            'app_after',
            $eventsTriggered,
            "Expected new after event 'app_after' to be triggered.",
        );

        $eventsTriggered = [];

        $app->on(
            Application::EVENT_BEFORE_REQUEST,
            static function () use (&$eventsTriggered): void {
                $eventsTriggered[] = 'app_before_2';
            },
        );

        $response = $app->handle(HelperFactory::createRequest('GET', 'site/statuscode'));

        self::assertSame(
            201,
            $response->getStatusCode(),
            "Expected HTTP '201' for route 'site/statuscode'.",
        );
        self::assertSame(
            'text/html; charset=UTF-8',
            $response->getHeaderLine('Content-Type'),
            "Expected Content-Type 'text/html; charset=UTF-8' for route 'site/statuscode'.",
        );
        self::assertEmpty(
            $response->getBody()->getContents(),
            'Expected Response body should be empty.',
        );

        $app->finalize();

        self::assertCount(
            1,
            $eventsTriggered,
            'Expected only one event to be triggered.',
        );
        self::assertContains(
            'app_before_2',
            $eventsTriggered,
            "Expected new before event 'app_before_2' to be triggered.",
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testGlobalEventHandlersAreCleanedAfterRequest(): void
    {
        $globalEventCaptured = [];

        Event::on(
            '*',
            '*',
            static function (Event $event) use (&$globalEventCaptured): void {
                if ($event->name === 'test.global.event') {
                    $globalEventCaptured[] = $event->name;
                }
            },
        );

        $app = ApplicationFactory::stateless();

        $response = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response,
        );

        $app->finalize();

        Event::trigger('', 'test.global.event');

        self::assertEmpty(
            $globalEventCaptured,
            'Global event handlers should be cleaned up after request processing.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testInternalComponentEventListenerFiresOutsideRequest(): void
    {
        $internalEventCaptured = false;

        $app = ApplicationFactory::stateless();


        $eventComponent = new EventComponent();

        $app->set('eventComponent', $eventComponent);

        $eventComponent->on(
            EventComponent::EVENT_TEST_INTERNAL,
            static function () use (&$internalEventCaptured): void {
                $internalEventCaptured = true;
            },
        );

        $response = $app->handle(HelperFactory::createRequest('GET', '/site/index'));

        $this->assertSiteIndexJsonResponse(
            $response,
        );

        $component = $app->get('eventComponent');

        self::assertInstanceOf(
            EventComponent::class,
            $component,
            'Event component should be an instance of EventComponent.',
        );

        // detaches the global tracker so the post-request manual trigger is not recorded.
        $app->finalize();

        $component->triggerTestEvent();

        self::assertTrue(
            $internalEventCaptured,
            'Internal event should be captured.',
        );
    }

    public function testRemovesClassLevelHandlersWhenHandleFailsBeforeErrorHandlerExists(): void
    {
        Event::on(
            Component::class,
            'custom',
            static function (): void {},
        );

        // a config without `id` fails while Yii validates it, before the error handler is registered.
        $app = new Application([]);

        try {
            $app->handle(HelperFactory::createRequest('GET', 'site/index'));

            self::fail(
                'Invalid configuration must propagate.',
            );
        } catch (InvalidConfigException) {
            self::assertFalse(
                Event::hasHandlers(Component::class, 'custom'),
                'Class-level handlers must be removed.',
            );
        }
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    #[TestWith([Application::EVENT_AFTER_REQUEST])]
    #[TestWith([Application::EVENT_BEFORE_REQUEST])]
    public function testTriggerEventDuringHandle(string $eventName): void
    {
        $invocations = 0;
        $sender = null;
        $sequence = [];

        $app = ApplicationFactory::stateless();

        $app->on(
            $eventName,
            static function (Event $event) use (&$invocations, &$sequence, &$sender): void {
                $invocations++;
                $sender = $event->sender;
                $sequence[] = $event->name;
            },
        );

        $response = $app->handle(HelperFactory::createRequest('GET', 'site/index'));

        $this->assertSiteIndexJsonResponse(
            $response,
        );
        self::assertSame(
            1,
            $invocations,
            'Expected only one event to be triggered.',
        );
        self::assertContains(
            $eventName,
            $sequence,
            "Expected new event '{$eventName}' to be triggered.",
        );
        self::assertSame(
            $app,
            $sender,
            'Expected event sender to be the application instance.',
        );
    }
}
