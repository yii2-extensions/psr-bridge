<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use Closure;
use yii\base\Application;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\http\stateless\ApplicationReinitializationTest} test cases.
 */
final class PathRestorationProvider
{
    /**
     * @return array<string, array{string}>
     */
    public static function aliases(): array
    {
        return [
            'app' => ['@app'],
            'bower' => ['@bower'],
            'npm' => ['@npm'],
            'runtime' => ['@runtime'],
            'vendor' => ['@vendor'],
        ];
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function configuredPaths(): array
    {
        return [
            'runtime path only' => [['runtimePath']],
            'vendor and runtime paths' => [
                [
                    'vendorPath',
                    'runtimePath',
                ],
            ],
            'vendor path only' => [['vendorPath']],
        ];
    }

    /**
     * @return array<string, array{Closure(Application): string, Closure(Application, string): void}>
     */
    public static function paths(): array
    {
        return [
            'base path' => [
                static fn(Application $app): string => $app->getBasePath(),
                static function (Application $app, string $path): void {
                    $app->setBasePath($path);
                },
            ],
            'runtime path' => [
                static fn(Application $app): string => $app->getRuntimePath(),
                static function (Application $app, string $path): void {
                    $app->setRuntimePath($path);
                },
            ],
            'vendor path' => [
                static fn(Application $app): string => $app->getVendorPath(),
                static function (Application $app, string $path): void {
                    $app->setVendorPath($path);
                },
            ],
        ];
    }
}
