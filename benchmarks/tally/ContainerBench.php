<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\benchmarks\tally;

use LogicException;
use Tally\Attribute\{Before, DataProvider};
use yii\base\InvalidConfigException;
use yii\di\{Container, NotInstantiableException};
use yii2\extensions\psrbridge\benchmarks\ContainerWorkload;

require_once dirname(__DIR__).'/bootstrap.php';

/**
 * Counts instructions, simulated cycles and PHP heap usage for each {@see ContainerWorkload} batch.
 *
 * Tally passes the same data set to {@see prepare()} and {@see benchResolution()}. Only the latter runs inside
 * the measured region, so constructing inputs and checking expected values do not affect the counts.
 */
final class ContainerBench
{
    /**
     * Validated batch for the current data set, or `null` before Tally runs the setup hook.
     */
    private ?ContainerWorkload $workload = null;

    /**
     * Executes one batch using the workload prepared for the current data set.
     *
     * @param class-string<Container>                $container Implementation selected by the data provider.
     * @param key-of<ContainerWorkload::REPETITIONS> $scenario  Operation selected for this count.
     *
     * @throws InvalidConfigException   when response conversion fails.
     * @throws LogicException           when Tally skipped setup.
     * @throws NotInstantiableException when a required service cannot be resolved.
     */
    #[DataProvider('cases')]
    public function benchResolution(string $container, string $scenario): void
    {
        ($this->workload ?? throw new LogicException('Missing benchmark setup.'))->run();
    }

    /**
     * Converts the shared named inputs into positional arguments for Tally.
     *
     * @return iterable<string, array{class-string<Container>, key-of<ContainerWorkload::REPETITIONS>}>
     *                                                                                                  Data sets keyed by the same report labels as PHPBench.
     */
    public static function cases(): iterable
    {
        foreach (ContainerWorkload::cases() as $id => $case) {
            yield $id => [
                $case['container'],
                $case['scenario'],
            ];
        }
    }

    /**
     * Prepares the registry and verifies the expected result before counting starts.
     *
     * @param class-string<Container>                $container Implementation to instantiate.
     * @param key-of<ContainerWorkload::REPETITIONS> $scenario  Operation to validate and measure.
     *
     * @throws InvalidConfigException   when a service definition or component configuration is invalid.
     * @throws LogicException           when the setup check fails.
     * @throws NotInstantiableException when the container cannot build a required dependency.
     */
    #[Before]
    public function prepare(string $container, string $scenario): void
    {
        $this->workload = new ContainerWorkload($container, $scenario);
    }
}
