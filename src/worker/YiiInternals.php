<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\worker;

use ReflectionClass;
use ReflectionProperty;
use WeakMap;
use yii\base\{Component, Widget};
use yii\data\BaseDataProvider;
use yii\di\Container;
use yii\web\UrlManager;
use yii\widgets\Pjax;

/**
 * Reads and writes the private state of Yii classes that a worker has to reset between requests.
 *
 * Yii keeps this state in private or internal properties and offers no way to list, replace or reset it, hence the
 * reflection. Every property name the bridge depends on is written here once; a Yii release that renames one breaks
 * the method that names it.
 */
final class YiiInternals
{
    /**
     * Properties of `yii\web\UrlManager` that a request changes: the URL parts Yii reads from the request on first use,
     * the rules, and the cache of the rules that created a URL.
     */
    private const URL_MANAGER_STATE = [
        '_baseUrl',
        '_hostInfo',
        '_ruleCache',
        '_scriptUrl',
        'rules',
    ];

    /**
     * Reads what an application registered in a container, which has getters for the definitions only.
     *
     * @return array{array<string, mixed>, array<string, array<mixed>>, array<string, object|null>, bool} Definitions,
     * constructor arguments and singletons indexed by entry ID, then whether references inside arrays are resolved.
     */
    public static function containerState(Container $container): array
    {
        /** @var array<string, mixed> $definitions */
        $definitions = $container->getDefinitions();

        /** @var array<string, array<mixed>> $params */
        $params = (new ReflectionProperty(Container::class, '_params'))->getValue($container);
        /** @var array<string, object|null> $singletons */
        $singletons = (new ReflectionProperty(Container::class, '_singletons'))->getValue($container);
        /** @var bool $resolveArrays */
        $resolveArrays = (new ReflectionProperty(Container::class, '_resolveArrays'))->getValue($container);

        return [
            $definitions,
            $params,
            $singletons,
            $resolveArrays,
        ];
    }

    /**
     * Reads the event handler tables of a component.
     *
     * @return array{array<mixed>, array<mixed>} Handlers by event name, then handlers by wildcard pattern.
     */
    public static function eventTables(Component $component): array
    {
        /** @var array<mixed> $events */
        $events = (new ReflectionProperty(Component::class, '_events'))->getValue($component);
        /** @var array<mixed> $wildcards */
        $wildcards = (new ReflectionProperty(Component::class, '_eventWildcards'))->getValue($component);

        return [
            $events,
            $wildcards,
        ];
    }

    /**
     * Resets the static counters that derive automatic IDs, and the stack of widgets left open.
     *
     * Yii never resets them, so in a worker the first data provider of a later request would read `dp-1-page` instead
     * of `page`, automatic widget IDs would drift from `w0`, and a widget left open by a failed render would stay on
     * the stack.
     */
    public static function resetStaticCounters(): void
    {
        (new ReflectionClass(BaseDataProvider::class))->setStaticPropertyValue('counter', 0);
        (new ReflectionClass(Pjax::class))->setStaticPropertyValue('counter', 0);

        $widget = new ReflectionClass(Widget::class);

        $widget->setStaticPropertyValue('counter', 0);
        $widget->setStaticPropertyValue('stack', []);
    }

    /**
     * Replaces the event handler tables of each component and drops the behaviors of the application.
     *
     * The behaviors are dropped without running their `detach()`; Yii attaches the declared ones again on first use.
     *
     * @param WeakMap<Component, array{array<mixed>, array<mixed>}> $tables Handlers by event name and by wildcard
     * pattern, indexed by component.
     * @param Component $application Application, which starts every request without behaviors.
     */
    public static function restoreEvents(WeakMap $tables, Component $application): void
    {
        foreach ($tables as $component => [$events, $wildcards]) {
            (new ReflectionProperty(Component::class, '_events'))->setValue($component, $events);
            (new ReflectionProperty(Component::class, '_eventWildcards'))->setValue($component, $wildcards);
        }

        (new ReflectionProperty(Component::class, '_behaviors'))->setValue($application, null);
    }

    /**
     * Writes back the values {@see urlManagerState()} read.
     *
     * @param array<string, mixed> $state Values indexed by property name.
     */
    public static function restoreUrlManagerState(UrlManager $urlManager, array $state): void
    {
        foreach ($state as $name => $value) {
            (new ReflectionProperty(UrlManager::class, $name))->setValue($urlManager, $value);
        }
    }

    /**
     * Reads the URL state of a URL manager: its getters would fill an unset value from the current request.
     *
     * @return array<string, mixed> Values indexed by property name.
     */
    public static function urlManagerState(UrlManager $urlManager): array
    {
        $state = [];

        foreach (self::URL_MANAGER_STATE as $name) {
            $state[$name] = (new ReflectionProperty(UrlManager::class, $name))->getValue($urlManager);
        }

        return $state;
    }
}
