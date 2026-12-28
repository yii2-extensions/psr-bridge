<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\runtime;

use PHPUnit\Framework\Attributes\Group;
use stdClass;
use yii\base\InvalidConfigException;
use yii2\extensions\psrbridge\runtime\AbstractRuntime;
use yii2\extensions\psrbridge\tests\support\stub\runtime\ServerRuntime;
use yii2\extensions\psrbridge\tests\support\{ApplicationFactory, HelperFactory, TestCase};

/**
 * Unit tests for the {@see AbstractRuntime} base of the server descriptions.
 */
#[Group('runtime')]
final class AbstractRuntimeTest extends TestCase
{
    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testConfiguredComponentReplacesRuntime(): void
    {
        $app = ApplicationFactory::stateless(['components' => ['runtime' => ['class' => stdClass::class]]]);

        new ServerRuntime($app)->register();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertInstanceOf(
            stdClass::class,
            $app->get('runtime'),
            'Component of the application must win.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testRegisteredRuntimeStaysForEveryRequest(): void
    {
        $app = ApplicationFactory::stateless();

        $runtime = new ServerRuntime($app);

        $runtime->register();

        $requestCounts = [1, 2];

        foreach ($requestCounts as $requests) {
            $app->handle(
                HelperFactory::createRequest(
                    'GET',
                    'site/index',
                ),
            );

            $app->finalize();

            self::assertSame(
                $runtime,
                $app->get('runtime', false),
                'Runtime must not be replaced between requests.',
            );
            self::assertSame(
                $requests,
                $runtime->getWorkerStats()['requests'] ?? null,
                'Statistics must be those of the application.',
            );
        }

        self::assertSame(
            [],
            $runtime->getDetails(),
            'A server without details must need no code.',
        );
    }

    /**
     * @throws InvalidConfigException if the configuration is invalid or incomplete.
     */
    public function testServerThatIsNotWorkerHasNoStatistics(): void
    {
        $app = ApplicationFactory::stateless();

        $app->handle(
            HelperFactory::createRequest(
                'GET',
                'site/index',
            ),
        );

        self::assertSame(
            [],
            new ServerRuntime($app, worker: false)->getWorkerStats(),
            'One application per request has no history.',
        );
    }
}
