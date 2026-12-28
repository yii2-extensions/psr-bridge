<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\worker;

use WeakMap;
use yii\base\{Component, Event};
use yii\web\UrlManager;

/**
 * Records the state persistent components have when they are created and restores it for each request.
 *
 * Keeps the event handlers of every recorded component, and the URL state of a URL manager. The application is
 * recorded without handlers: its behaviors and configured handlers are attached again for each request. Components
 * are held weakly, so a recorded component that is released drops its baseline.
 */
final class ComponentBaselines
{
    /**
     * Event handler tables indexed by component.
     *
     * @var WeakMap<Component, array{array<mixed>, array<mixed>}>
     */
    private WeakMap $events;
    /**
     * URL state indexed by URL manager; `null` until one is recorded.
     *
     * @var WeakMap<UrlManager, array<string, mixed>>|null
     */
    private WeakMap|null $urlManagers = null;

    /**
     * Initializes the application's empty event-handler baseline.
     *
     * @param Component $application Application, which starts every request without event handlers.
     */
    public function __construct(Component $application)
    {
        $this->events = new WeakMap();

        // the config replay attaches the configured handlers again.
        $this->events[$application] = [[], []];
    }

    /**
     * Records the event handlers of a component the first time it is seen, and its URL state when it is a URL manager.
     *
     * Attaches the behaviors the component declares first, which Yii otherwise does on first use, so their handlers
     * are part of the baseline.
     *
     * @param Component $component Persistent component being returned.
     */
    public function capture(Component $component): void
    {
        if (isset($this->events[$component])) {
            return;
        }

        $component->ensureBehaviors();

        $this->events[$component] = YiiInternals::eventTables($component);

        if ($component instanceof UrlManager) {
            $this->urlManagers ??= new WeakMap();
            $this->urlManagers[$component] = YiiInternals::urlManagerState($component);
        }
    }

    /**
     * Restores the event handlers every recorded component had, and removes every class-level handler.
     *
     * Removes handlers attached during the request even when their event never fired, and brings back the handlers
     * of behaviors and of the `on eventName` configuration. The application also drops its behaviors, as it does when
     * a classic request ends; Yii attaches the declared ones again on first use, with the config of that request.
     *
     * @param Component $application Application the baselines belong to.
     */
    public function restoreEvents(Component $application): void
    {
        YiiInternals::restoreEvents($this->events, $application);

        Event::offAll();
    }

    /**
     * Restores the URL state every recorded URL manager had when it was created.
     */
    public function restoreUrlManagers(): void
    {
        foreach ($this->urlManagers ?? [] as $urlManager => $state) {
            YiiInternals::restoreUrlManagerState($urlManager, $state);
        }
    }
}
