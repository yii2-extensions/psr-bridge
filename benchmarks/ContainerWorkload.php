<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\benchmarks;

use Closure;
use HttpSoft\Message\{ResponseFactory, StreamFactory};
use LogicException;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, StreamFactoryInterface, StreamInterface};
use stdClass;
use yii\base\{InvalidConfigException, Module, Security};
use yii\di\{Container as YiiContainer, Instance, NotInstantiableException};
use yii\web\{Controller, Cookie, JsonResponseFormatter};
use yii2\extensions\psrbridge\adapter\ResponseAdapter;
use yii2\extensions\psrbridge\di\Container;
use yii2\extensions\psrbridge\http\{Request, Response};

use function count;

/**
 * Exercises Yii's DI container and the bridge with the same registrations, lookup order and HTTP responses.
 *
 * Both runners construct a workload before measuring it. This warms the selected route and checks its result.
 * Only the startup case builds a new container during each operation. The adapter and response cases separate
 * dependency resolution from conversion of the same order to a PSR-7 response.
 */
final class ContainerWorkload
{
    /**
     * Operations per measured batch. A lookup operation reads 128 shared services, while a `has` operation checks
     * two registered IDs, an unregistered concrete class and a missing ID.
     *
     * @var array<string, positive-int>
     */
    public const array REPETITIONS = [
        'startup' => 16,
        'has' => 256,
        'sequential' => 8,
        'permuted' => 8,
        'factory' => 128,
        'created' => 32,
        'psr17' => 128,
        'cookie' => 64,
        'properties' => 64,
        'nested' => 32,
        'controller' => 32,
        'adapter' => 32,
        'response' => 16,
        'missing' => 32,
    ];
    /**
     * Registers transient PSR-17 factories, an order response and a language cookie alongside two shared services.
     */
    private const array CONFIG = [
        'definitions' => [
            ResponseFactoryInterface::class => ResponseFactory::class,
            StreamFactoryInterface::class => StreamFactory::class,
            Response::class => [
                'class' => Response::class,
                'charset' => 'UTF-8',
                'content' => '{"order":42}',
            ],
            'shop.locale' => [
                'class' => Cookie::class,
                'name' => 'language',
            ],
        ],
        'singletons' => [
            Security::class => Security::class,
            JsonResponseFormatter::class => JsonResponseFormatter::class,
        ],
    ];

    /**
     * @var Closure(): mixed One operation with prebuilt inputs.
     */
    private readonly Closure $operation;
    /**
     * @var positive-int Number of calls to the prepared operation per batch.
     */
    private readonly int $repetitions;

    /**
     * Prepares and checks one case before the timer or instruction counter starts.
     *
     * @param class-string<YiiContainer> $container Container implementation.
     * @param key-of<self::REPETITIONS>  $scenario  Operation to measure.
     *
     * @throws InvalidConfigException   when a service definition or component configuration is invalid.
     * @throws LogicException           when the selected operation produces an unexpected result.
     * @throws NotInstantiableException when a required dependency cannot be built.
     */
    public function __construct(string $container, string $scenario)
    {
        $di = new $container(self::CONFIG);

        $this->repetitions = self::REPETITIONS[$scenario];

        $this->operation = match ($scenario) {
            'startup' => static fn(): YiiContainer => new $container(self::CONFIG),
            'has' => static fn(): array => [
                $di->has(ResponseFactoryInterface::class),
                $di->has('shop.locale'),
                $di->has(Cookie::class),
                $di->has('shop.missing'),
            ],
            'sequential', 'permuted' => self::lookups($di, $scenario === 'permuted'),
            'factory' => self::factory($di),
            'created' => self::created($di),
            'psr17' => static fn(): StreamFactoryInterface => $di->get(StreamFactoryInterface::class),
            'cookie' => static fn(): object => $di->get(
                'shop.locale',
                [],
                ['value' => 'es'],
            ),
            'properties' => static fn(): stdClass => $di->get(
                stdClass::class,
                [],
                [
                    'order' => 42,
                    'locale' => 'es',
                ],
            ),
            'nested' => self::nested($di),
            'controller' => self::controller($di),
            'adapter' => static fn(): ResponseAdapter => $di->get(ResponseAdapter::class),
            'response' => static fn(): ResponseInterface => $di
                ->get(ResponseAdapter::class)
                ->toPsr7(true, 'fixture'),
            'missing' => self::missing($di),
        };

        $result = ($this->operation)();

        $valid = match ($scenario) {
            'startup' => $result instanceof YiiContainer && count($result->getDefinitions()) === 6,
            'has' => $result === [true, true, false, false],
            'sequential', 'permuted' => $result instanceof Cookie
                && $result->value === ($scenario === 'permuted' ? '91' : '127'),
            'factory', 'psr17' => $result instanceof StreamFactory && $result !== ($this->operation)(),
            'created' => $result instanceof ResponseInterface
                && $result->getStatusCode() === 201
                && $result !== ($this->operation)(),
            'cookie' => $result instanceof Cookie && $result->name === 'language' && $result->value === 'es',
            'properties' => $result instanceof stdClass && (array) $result === ['order' => 42, 'locale' => 'es'],
            'nested' => $result instanceof Response
                && ($result->formatters['json'] ?? null) === $di->get(JsonResponseFormatter::class),
            'controller' => $result instanceof Controller && $result->id === 'orders' && $result->layout === 'shop',
            'adapter' => $result instanceof ResponseAdapter,
            'response' => $result instanceof ResponseInterface
                && $result->getStatusCode() === 200
                && (string) $result->getBody() === '{"order":42}',
            'missing' => $result === true,
        };

        if (!$valid) {
            throw new LogicException(
                "Unexpected result for $container in $scenario.",
            );
        }
    }

    /**
     * Pairs each scenario with the two container implementations in a fixed order.
     *
     * @return iterable<string, array{container: class-string<YiiContainer>, scenario: key-of<self::REPETITIONS>}>
     *                                                                                                             Runner arguments keyed by a stable name shared across both tools.
     */
    public static function cases(): iterable
    {
        foreach (self::REPETITIONS as $scenario => $_) {
            foreach (['bridge' => Container::class, 'yii' => YiiContainer::class] as $label => $class) {
                yield "$label-$scenario" => [
                    'container' => $class,
                    'scenario' => $scenario,
                ];
            }
        }
    }

    /**
     * Runs a batch without creating inputs or repeating assertions between calls.
     *
     * @throws InvalidConfigException   when the response cannot be converted.
     * @throws NotInstantiableException when a required service cannot be resolved.
     */
    public function run(): void
    {
        for ($i = 0; $i < $this->repetitions; $i++) {
            ($this->operation)();
        }
    }

    /**
     * Supplies the route and module by position and the request, response and layout through Yii configuration.
     *
     * @param YiiContainer $di Container that constructs each order controller.
     *
     * @throws NotInstantiableException when the response dependency cannot be built.
     *
     * @return Closure(): Controller Operation that resolves a fresh configured controller.
     */
    private static function controller(YiiContainer $di): Closure
    {
        $params = [
            'orders',
            new Module('shop'),
        ];
        $config = [
            'layout' => 'shop',
            'request' => new Request(),
            'response' => $di->get(Response::class),
        ];

        return static fn(): Controller => $di->get(
            Controller::class,
            $params,
            $config,
        );
    }

    /**
     * Registers a factory that needs both a shared PSR-17 factory reference and an HTTP status code.
     *
     * @param YiiContainer $di Container that resolves the factory arguments before invoking the callback.
     *
     * @throws InvalidConfigException when registration fails.
     *
     * @return Closure(): object Operation that creates an HTTP 201 response for a new order.
     */
    private static function created(YiiContainer $di): Closure
    {
        $di->setSingleton(
            ResponseFactoryInterface::class,
            ResponseFactory::class,
        );
        $di->set(
            'shop.created',
            static function (YiiContainer $container, array $params): ResponseInterface {
                /** @var array{ResponseFactoryInterface, int} $params */
                return $params[0]->createResponse($params[1]);
            },
            [
                Instance::of(ResponseFactoryInterface::class),
                201,
            ],
        );

        return static fn(): object => $di->get('shop.created');
    }

    /**
     * Registers a callable alternative to the PSR-17 class definition.
     *
     * @param YiiContainer $di Container that invokes the stream factory definition.
     *
     * @throws InvalidConfigException when registration fails.
     *
     * @return Closure(): object Operation that creates a transient stream factory.
     */
    private static function factory(YiiContainer $di): Closure
    {
        $di->set(
            'shop.streams',
            static fn(): StreamFactory => new StreamFactory(),
        );

        return static fn(): object => $di->get('shop.streams');
    }

    /**
     * Populates the registry and verifies the identity of every tenant's cookie before measurement.
     *
     * @param YiiContainer $di       Container that holds the shared tenant services.
     * @param bool         $permuted Whether to visit the same IDs with a fixed stride of 37 instead of in insertion order.
     *
     * @throws InvalidConfigException when registration fails.
     * @throws LogicException         when a lookup returns the wrong tenant or a different object.
     *
     * @return Closure(): object Operation that reads all 128 singletons and returns the final cookie.
     */
    private static function lookups(YiiContainer $di, bool $permuted): Closure
    {
        $ids = [];

        for ($i = 0; $i < 128; $i++) {
            $di->setSingleton(
                "shop.tenant.$i",
                new Cookie(
                    [
                        'name' => 'tenant',
                        'value' => (string) $i,
                    ],
                ),
            );

            $ids[] = 'shop.tenant.'.($permuted ? ($i * 37) % 128 : $i);
        }

        foreach ($ids as $id) {
            $cookie = $di->get($id);

            if (!$cookie instanceof Cookie || $di->get($id) !== $cookie || 'shop.tenant.'.$cookie->value !== $id) {
                throw new LogicException(
                    "Invalid tenant registration for $id.",
                );
            }
        }

        return static function () use ($di, $ids): object {
            foreach ($ids as $id) {
                $last = $di->get($id);
            }

            return $last ?? throw new LogicException(
                'The service registry must be populated.',
            );
        };
    }

    /**
     * Checks the registered interface on a separate container before exercising the missing entry.
     *
     * @param YiiContainer $di Container without a stream definition.
     *
     * @throws InvalidConfigException   when registration fails.
     * @throws LogicException           when a registered stream cannot be retrieved by identity.
     * @throws NotInstantiableException when the control lookup fails.
     *
     * @return Closure(): bool Operation that reports whether resolving the missing interface failed.
     */
    private static function missing(YiiContainer $di): Closure
    {
        $registered = clone $di;

        $stream = new StreamFactory()->createStream();

        $registered->set(StreamInterface::class, $stream);

        if ($registered->get(StreamInterface::class) !== $stream) {
            throw new LogicException(
                'The control lookup must return the registered stream.',
            );
        }

        return static function () use ($di): bool {
            try {
                $di->get(StreamInterface::class);
            } catch (NotInstantiableException) {
                return true;
            }

            return false;
        };
    }

    /**
     * Enables resolution of a JSON formatter reference nested inside a response configuration array.
     *
     * @param YiiContainer $di Container that resolves the response and its shared formatter.
     *
     * @return Closure(): Response Operation that constructs a response with the registered formatter.
     */
    private static function nested(YiiContainer $di): Closure
    {
        $di->setResolveArrays(true);

        $config = ['formatters' => ['json' => Instance::of(JsonResponseFormatter::class)]];

        return static fn(): Response => $di->get(
            Response::class,
            [],
            $config,
        );
    }
}
