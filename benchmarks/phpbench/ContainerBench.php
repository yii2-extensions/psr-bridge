<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\benchmarks\phpbench;

use LogicException;
use PhpBench\Attributes\{BeforeMethods, ParamProviders};
use yii\base\InvalidConfigException;
use yii\di\{Container, NotInstantiableException};
use yii2\extensions\psrbridge\benchmarks\ContainerWorkload;

/**
 * Measures elapsed time for the DI workloads defined by {@see ContainerWorkload}.
 *
 * PHPBench calls {@see prepare()} before warmup. Each timed revolution then runs one batch using the selected
 * container. Compare wall time for the same variant and batch size across runs.
 */
#[BeforeMethods('prepare')]
#[ParamProviders('cases')]
final class ContainerBench
{
    /**
     * Validated batch for the current variant, or `null` before PHPBench calls the setup method.
     */
    private ?ContainerWorkload $workload = null;

    /**
     * Runs one timed batch without preparing the registry again.
     *
     * @throws InvalidConfigException   when response conversion fails.
     * @throws LogicException           when PHPBench skipped setup.
     * @throws NotInstantiableException when a required service cannot be resolved.
     */
    public function benchResolution(): void
    {
        ($this->workload ?? throw new LogicException('Missing benchmark setup.'))->run();
    }

    /**
     * Provides the same named variants that Tally counts.
     *
     * @return iterable<string, array{
     *     container: class-string<Container>,
     *     scenario: key-of<ContainerWorkload::REPETITIONS>,
     * }> Container and scenario keyed by the report label.
     */
    public static function cases(): iterable
    {
        return ContainerWorkload::cases();
    }

    /**
     * Builds the inputs and validates one operation before the timer starts.
     *
     * @param array{container: class-string<Container>, scenario: key-of<ContainerWorkload::REPETITIONS>} $params
     *                                                                                                            Current variant from {@see cases()}.
     *
     * @throws InvalidConfigException   when a service definition or component configuration is invalid.
     * @throws LogicException           when the setup check fails.
     * @throws NotInstantiableException when the container cannot build a required dependency.
     */
    public function prepare(array $params): void
    {
        $this->workload = new ContainerWorkload($params['container'], $params['scenario']);
    }
}
