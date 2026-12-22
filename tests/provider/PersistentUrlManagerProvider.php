<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use Closure;
use yii\web\UrlManager;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\http\stateless\ApplicationPersistentUrlManagerTest} test
 * cases.
 */
final class PersistentUrlManagerProvider
{
    /**
     * @return array<
     *     string,
     *     array{array<string, string>, Closure(UrlManager): string, Closure(UrlManager): void, string}
     * >
     */
    public static function configuredUrlParts(): array
    {
        return [
            'base URL' => [
                ['baseUrl' => '/configured'],
                static fn(UrlManager $urlManager): string => $urlManager->getBaseUrl(),
                static function (UrlManager $urlManager): void {
                    $urlManager->setBaseUrl('/changed');
                },
                '/configured',
            ],
            'host info' => [
                ['hostInfo' => 'https://configured.example'],
                static fn(UrlManager $urlManager): string => $urlManager->getHostInfo(),
                static function (UrlManager $urlManager): void {
                    $urlManager->setHostInfo('https://changed.example');
                },
                'https://configured.example',
            ],
            'script URL' => [
                ['scriptUrl' => '/configured/index.php'],
                static fn(UrlManager $urlManager): string => $urlManager->getScriptUrl(),
                static function (UrlManager $urlManager): void {
                    $urlManager->setScriptUrl('/changed/index.php');
                },
                '/configured/index.php',
            ],
        ];
    }

    /**
     * @return array<string, array{bool, Closure(UrlManager): string, string, string}>
     */
    public static function requestUrlParts(): array
    {
        return [
            'absolute URL with script name' => [
                true,
                static fn(UrlManager $urlManager): string => $urlManager->createAbsoluteUrl(['site/index']),
                'http://first.example/first/index.php/site/index',
                'http://second.example/second/index.php/site/index',
            ],
            'absolute URL without script name' => [
                false,
                static fn(UrlManager $urlManager): string => $urlManager->createAbsoluteUrl(['site/index']),
                'http://first.example/first/site/index',
                'http://second.example/second/site/index',
            ],
            'base URL' => [
                false,
                static fn(UrlManager $urlManager): string => $urlManager->getBaseUrl(),
                '/first',
                '/second',
            ],
            'host info' => [
                false,
                static fn(UrlManager $urlManager): string => $urlManager->getHostInfo(),
                'http://first.example',
                'http://second.example',
            ],
            'script URL' => [
                false,
                static fn(UrlManager $urlManager): string => $urlManager->getScriptUrl(),
                '/first/index.php',
                '/second/index.php',
            ],
        ];
    }
}
