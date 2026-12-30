# Benchmark

On 30 December 2026 we compared version `0.7.0` of the DI container of the bridge with version `0.6.2` on one desktop.
The results describe these inputs on this machine. They are not a comparison with other libraries.

## Results

All 28 cases of the suite ran in both versions and passed the same check of their result. In the 14 `bridge-*` cases,
`0.7.0` executes between 11.1% fewer and 0.4% more instructions than `0.6.2`. No case is more than 2% above `0.6.2`, the
limit that the `tally` job enforces on every pull request. The 14 `yii-*` cases run Yii's own container, whose code is
the same on both sides; their instruction counts do not change, and their times show the noise of the machine.

Instructions are counted by [Tally](https://github.com/phpstan/tally) under Valgrind. The same code gives the same count
in every run, so a difference of a fraction of one percent is real. Time is the mode of ten iterations in
[PHPBench](https://github.com/phpbench/phpbench), in **microseconds** for the whole batch. Its relative standard
deviation was below 9% in all but four results of `0.6.2`, where slow iterations raised it to between 10.5% and 19.4%:
`bridge-nested`, `bridge-adapter`, `yii-sequential` and `bridge-response`. The times of the `yii-*` cases differ by up
to 3.0% between two runs of the same code, so a time difference below about 3% is noise. Memory is the peak heap that
Tally reports; `n/a` marks the cases that allocate none.

| Case                | Inputs | Instr. before | Instr. after | Instr. | µs before | µs after |   Time | Memory |
| ------------------- | -----: | ------------: | -----------: | -----: | --------: | -------: | -----: | -----: |
| `bridge-adapter`    |     32 |       645.6 K |      621.6 K |  -3.7% |      61.6 |     59.7 |  -3.2% |  +0.0% |
| `bridge-controller` |     32 |       328.1 K |      327.8 K |  -0.1% |      33.9 |     33.6 |  -0.8% |  +0.0% |
| `bridge-cookie`     |     64 |       332.2 K |      332.5 K |  +0.1% |      28.6 |     28.5 |  -0.3% |  +0.0% |
| `bridge-created`    |     32 |       269.6 K |      270.6 K |  +0.4% |      23.9 |     24.2 |  +1.3% |  +0.0% |
| `bridge-factory`    |    128 |       372.7 K |      342.1 K |  -8.2% |      29.3 |     27.7 |  -5.3% |  +0.0% |
| `bridge-has`        |   1024 |       494.9 K |      494.9 K |  +0.0% |      37.8 |     37.6 |  -0.7% |  +0.0% |
| `bridge-missing`    |     32 |       515.7 K |      509.3 K |  -1.2% |      34.8 |     34.0 |  -2.3% |  +0.0% |
| `bridge-nested`     |     32 |       297.3 K |      297.4 K |  +0.0% |      28.7 |     28.3 |  -1.3% |  +0.0% |
| `bridge-permuted`   |   1024 |       739.3 K |      739.2 K |  -0.0% |      60.1 |     60.2 |  +0.1% |    n/a |
| `bridge-properties` |     64 |       274.1 K |      246.6 K | -10.0% |      23.9 |     21.2 | -11.4% |  +0.0% |
| `bridge-psr17`      |    128 |       497.3 K |      442.1 K | -11.1% |      42.4 |     36.8 | -13.1% |  +0.0% |
| `bridge-response`   |     16 |       506.5 K |      494.5 K |  -2.4% |      54.3 |     52.5 |  -3.2% |  +0.0% |
| `bridge-sequential` |   1024 |       739.4 K |      739.4 K |  +0.0% |      57.1 |     58.1 |  +1.6% |    n/a |
| `bridge-startup`    |     16 |       422.5 K |      422.4 K |  -0.0% |      43.8 |     42.4 |  -3.3% |  +0.0% |
| `yii-adapter`       |     32 |       1.019 M |      1.019 M |  +0.0% |     100.5 |     99.0 |  -1.5% |  +0.0% |
| `yii-controller`    |     32 |       413.9 K |      413.9 K |  +0.0% |      42.5 |     42.2 |  -0.8% |  +0.0% |
| `yii-cookie`        |     64 |       644.1 K |      644.1 K |  +0.0% |      64.2 |     64.1 |  -0.2% |  +0.0% |
| `yii-created`       |     32 |       272.5 K |      272.5 K |  +0.0% |      26.0 |     25.4 |  -2.2% |  +0.0% |
| `yii-factory`       |    128 |       438.5 K |      438.5 K |  +0.0% |      37.3 |     36.2 |  -3.0% |  +0.0% |
| `yii-has`           |   1024 |       494.9 K |      494.9 K |  +0.0% |      37.7 |     37.9 |  +0.5% |  +0.0% |
| `yii-missing`       |     32 |       501.6 K |      501.6 K |  +0.0% |      32.4 |     32.0 |  -1.1% |  +0.0% |
| `yii-nested`        |     32 |       478.9 K |      478.9 K |  +0.0% |      48.8 |     48.5 |  -0.5% |  +0.0% |
| `yii-permuted`      |   1024 |       757.7 K |      757.7 K |  +0.0% |      62.2 |     62.1 |  -0.1% |    n/a |
| `yii-properties`    |     64 |       358.9 K |      358.9 K |  +0.0% |      32.0 |     31.8 |  -0.7% |  +0.0% |
| `yii-psr17`         |    128 |       836.1 K |      836.1 K |  +0.0% |      72.2 |     72.8 |  +0.8% |  +0.0% |
| `yii-response`      |     16 |       693.1 K |      693.1 K |  +0.0% |      75.3 |     75.4 |  +0.1% |  +0.0% |
| `yii-sequential`    |   1024 |       757.5 K |      757.5 K |  +0.0% |      58.1 |     58.3 |  +0.4% |    n/a |
| `yii-startup`       |     16 |       272.4 K |      272.4 K |  +0.0% |      26.2 |     26.7 |  +2.0% |  +0.0% |

The cases that changed most resolve a callable or a class without constructor arguments: `0.7.0` no longer resolves an
empty argument list and creates such an object without reflection.

## What the cases do

Every case is a batch of calls to a container with fixed definitions, without randomness or the clock. The "Inputs"
column is the number of inputs in the batch: IDs to check or read, objects to build, or responses to convert. One input
can make several calls; a converted response also resolves its adapter. Each scenario runs twice: `bridge-*` uses the
container of this package and `yii-*` uses `yii\di\Container`.

- `*-startup` builds containers with four definitions and two singletons each.
- `*-has` checks registered and unregistered IDs.
- `*-sequential` and `*-permuted` read 128 initialized singletons eight times, in registration order or in a fixed
  permutation.
- `*-factory`, `*-created` and `*-psr17` resolve callable factories and PSR-17 factories.
- `*-cookie`, `*-properties`, `*-nested` and `*-controller` build objects from configuration arrays.
- `*-adapter` and `*-response` autowire the response adapter; `*-response` also converts an order response to PSR-7.
- `*-missing` catches the exception of an interface that is not registered.

The [testing guide](testing.md#di-container-benchmarks) describes the suite and how to run it.

## Software

| Component | Version                                                            |
| --------- | ------------------------------------------------------------------ |
| PHP       | `8.6.0` (CLI, NTS), OPcache enabled in shared memory, JIT disabled |
| Yii       | `22.0.x-dev`, commit `98fc4c6`                                     |
| Tally     | `1.0.2`                                                            |
| PHPBench  | `1.7.1`                                                            |
| Kernel    | Linux `7.3`                                                        |
| CPU       | AMD Ryzen 5 5600X, 6 cores                                         |

Both tools use the configuration of the repository (`tally.php`, `phpbench.json`).

## How the versions were compared

The `0.7.0` numbers come from a copy of the repository checkout, whose `src/` is the one of the tag. For `0.6.2` we took
the `src/` directory of the tag and ran the same benchmark files beside it, with a copy of the same dependencies.
Nothing was adapted. The suite checks the result of every case before it measures, in both versions.

Both versions ran with these commands, one after the other:

```bash
vendor/bin/tally run --jobs=1
vendor/bin/phpbench run --report=aggregate --iterations=10
```

`--jobs=1` is the option of `composer tally`. `phpbench.json` sets five iterations and we ran ten; the 50 revolutions
and the three warm-up revolutions are its defaults. Tally ran once for each version: its counts do not vary between
runs.

Both copies are in directories whose paths have the same length, because the location of the code alone can change the
time of a case by several percent.

## Measurement limits

- One machine, one PHP version and one Yii development line. The CI jobs use PHP `8.4` and also run Yii `2.0.x-dev`.
  Instruction counts depend on the PHP build, so other builds give other absolute numbers; the differences between the
  two versions are what carries over.
- Only the DI container and one response conversion are measured. Reading a request, the worker lifecycle, sessions,
  uploads and emission are not, so the table says nothing about the time of a whole request.
- JIT was disabled, as in the CI jobs. With JIT enabled the numbers would differ.
- Instruction counts do not see cache misses or branch prediction. Tally's cycle estimate does in part, and it is in the
  job summary of every pull request, not in this table.

[Back to documentation](../README.md#documentation)
