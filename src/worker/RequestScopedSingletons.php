<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\worker;

use Yii;
use yii\base\InvalidConfigException;
use yii\helpers\ArrayHelper;
use yii2\extensions\psrbridge\exception\Message;

use function array_key_exists;
use function is_array;
use function is_callable;
use function is_object;
use function is_string;

/**
 * Registers `Yii::$container` singletons again for each request and checks that they can be.
 *
 * A request-scoped singleton must not outlive a request, for example because it captures a request-scoped component.
 * Registering it again from its `container.singletons` definition drops the instance built for the previous request.
 */
final class RequestScopedSingletons
{
    /**
     * `container.singletons` definitions of the application config, indexed by singleton ID.
     *
     * @var array<mixed>
     */
    private readonly array $definitions;

    /**
     * Records singleton definitions from the application configuration.
     *
     * @param array<mixed> $config Application configuration, read for its `container.singletons` definitions.
     */
    public function __construct(array $config)
    {
        $definitions = ArrayHelper::getValue($config, 'container.singletons', []);

        $this->definitions = is_array($definitions) ? $definitions : [];
    }

    /**
     * Registers each listed singleton again, which drops the instance built for the previous request.
     *
     * Skips entries that are not a `string` or have no definition; {@see validate()} reports them.
     *
     * @param mixed $ids Singleton IDs to register again; anything but an `array` registers nothing.
     */
    public function reset(mixed $ids): void
    {
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_string($id) && array_key_exists($id, $this->definitions)) {
                Yii::$container->setSingletons([$id => $this->definitions[$id]]);
            }
        }
    }

    /**
     * Checks that every listed singleton can be created again for each request.
     *
     * @param array<int, string> $ids Singleton IDs to check.
     *
     * @throws InvalidConfigException when a listed ID is missing from the definitions or is defined there as a prebuilt
     *                                instance.
     */
    public function validate(array $ids): void
    {
        $registered = Yii::$container->getDefinitions();

        foreach ($ids as $id) {
            // the container holds the definition as Yii registered it, whichever form the config used.
            $definition = $registered[$id] ?? null;

            // a prebuilt instance is returned as the same object on every request, so it cannot be request-scoped.
            if (!array_key_exists($id, $this->definitions) || (is_object($definition) && !is_callable($definition))) {
                throw new InvalidConfigException(
                    Message::REQUEST_SCOPED_SINGLETON_NOT_CONFIGURED->getMessage($id),
                );
            }
        }
    }
}
