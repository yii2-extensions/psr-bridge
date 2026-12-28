# Testing

This package provides a consistent set of [Composer](https://getcomposer.org/) scripts for local validation. Install the
development dependencies from the chosen package revision, then run the scripts from the package root.

Tool references:

- [Actionlint](https://github.com/rhysd/actionlint) for GitHub Actions workflow linting.
- [Codespell](https://github.com/codespell-project/codespell) for spelling checks.
- [Composer Require Checker](https://github.com/maglnet/ComposerRequireChecker) for dependency definition checks.
- [Easy Coding Standard (ECS)](https://github.com/easy-coding-standard/easy-coding-standard) for coding standards.
- [EditorConfig Checker](https://github.com/editorconfig-checker/editorconfig-checker) for EditorConfig compliance.
- [Gitleaks](https://github.com/gitleaks/gitleaks) for secret scanning.
- [Infection](https://infection.github.io/) for mutation testing.
- [Markdownlint-cli2](https://github.com/DavidAnson/markdownlint-cli2) for Markdown linting.
- [PHPBench](https://github.com/phpbench/phpbench) for elapsed time per workload.
- [PHPStan](https://phpstan.org/) for static analysis.
- [PHPUnit](https://phpunit.de/) for unit tests.
- [Prettier](https://prettier.io/) for Markdown and YAML formatting checks.
- [Rector](https://github.com/rectorphp/rector) for automated refactoring.
- [Tally](https://github.com/phpstan/tally) for instruction counts, simulated cycles and PHP heap usage.
- [Yamllint](https://github.com/adrienverge/yamllint) for YAML linting.
- [Zizmor](https://github.com/zizmorcore/zizmor) for GitHub Actions security audits.

## Automated refactoring (Rector)

Run Rector to apply automated code refactoring. This command modifies files.

```bash
composer rector
```

Preview the refactoring without modifying files.

```bash
composer rector-check
```

## CI matrix and Yii resolution

CI runs PHPUnit on PHP 8.4, 8.5 and 8.6 with Yii `2.0.56` (the minimum supported release) and `22.0.x-dev`. The PHP 8.6
jobs ignore Composer platform requirements, so a passing job alone does not establish installability on PHP 8.6. Use
separate disposable checkouts to repeat each resolution locally without sharing dependencies or lock files.

```bash
composer update --with yiisoft/yii2:2.0.56 --with-all-dependencies
composer tests
composer audit
```

Repeat in the other checkout with `--with yiisoft/yii2:22.0.x-dev`. Keep advisory blocking enabled for both runs.

## Coding standards (ECS)

ECS uses PER Coding Style and the PHP 8.4 rules from `php-forge/coding-standard`. StyleCI uses the `recommended` preset
with project overrides.

Check coding standards without modifying files.

```bash
composer ecs-check
```

Apply coding standard fixes. Review the changes before keeping them.

```bash
composer ecs
```

## DI container benchmarks

Run the same workloads with the bridge container (`bridge-`) and Yii's container (`yii-`). PHPBench measures elapsed
time. Tally runs one process at a time and needs Linux on x86_64 or aarch64 with the POSIX extension.

```bash
composer benchmark
composer tally
```

To investigate the cost of converting an order response to PSR-7, select the same case in both runners.

```bash
composer benchmark -- --variant=bridge-response
composer tally -- --filter=bridge-response
```

If timings vary when you repeat the same revision, try longer samples on both revisions.

```bash
composer benchmark -- --variant=bridge-response --warmup=150 --iterations=7 --revs=600
```

Each runner checks the result before measuring a batch. The 14 scenarios give 28 variants across both containers.

| Scenario                 | Work per batch                                                                                   |
| ------------------------ | ------------------------------------------------------------------------------------------------ |
| `startup`                | Build 16 containers with four definitions and two singletons each.                               |
| `has`                    | Perform 256 sets of four checks for registered and unregistered IDs.                             |
| `sequential`, `permuted` | Read 128 initialized tenant singletons eight times in registration order or a fixed permutation. |
| `factory`, `psr17`       | Resolve 128 callable factories or transient PSR-17 stream factories.                             |
| `created`                | Invoke 32 factories with a shared PSR-17 factory reference and an HTTP 201 status code.          |
| `cookie`                 | Create 64 language cookies with configuration overrides.                                         |
| `properties`             | Assign an order ID and a locale to 64 plain objects without constructors.                        |
| `nested`                 | Build 32 responses with a shared JSON formatter referenced inside an array.                      |
| `controller`             | Construct 32 order controllers with a module, request, response and layout.                      |
| `adapter`                | Autowire 32 response adapters with their dependencies.                                           |
| `response`               | Resolve 16 adapters and convert order responses to PSR-7.                                        |
| `missing`                | Catch 32 attempts to instantiate an unregistered interface.                                      |

Compare each variant with itself across revisions. Keep PHP, extensions, Yii and other dependencies fixed. Both runners
enable CLI OPcache and disable JIT. Repeat an unchanged revision to estimate variation before interpreting small
differences. Counts and timings apply to the entire batch. Use the worker lifecycle tests to check whether request
objects remain reachable after cleanup.

Both benchmark workflows compare the base and head revisions on PHP 8.4 for each Yii development line, `22.0.x-dev` and
`2.0.x-dev`. Each job resolves dependencies once and uploads results under a separate artifact name. Record the resolved
Yii commit when reproducing a result locally, since both branches move.

## Dependency definition check

Verify that runtime dependencies are correctly declared in `composer.json`.

CI installs Composer Require Checker as a separate tool. Install it once to run the check locally.

```bash
composer global require maglnet/composer-require-checker
composer check-dependencies
```

## Mutation testing (Infection)

Mutation testing is a separate, slower check that needs a supported coverage driver. Run mutation testing.

```bash
composer mutation
```

Run mutation testing with PHPStan static analysis enabled.

```bash
composer mutation-static
```

Thresholds, thread count and memory options live in `infection.json5`. CI enforces the same thresholds.

## Repository quality checks

CI runs actionlint, codespell, EditorConfig Checker, markdownlint-cli2, Prettier and yamllint through the shared
[yii2-framework/actions](https://github.com/yii2-framework/actions) quality workflow pinned in
`.github/workflows/quality.yml`. Each tool uses the default configuration stored beside its action.

`.editorconfig` sets the charset, line endings, indentation and trailing whitespace rules. The shared
[Prettier configuration](https://github.com/yii2-framework/actions/blob/main/actions/prettier/quality.json) wraps
Markdown prose at 120 columns and preserves line breaks in `CHANGELOG.md`. Pass a copy of that file to Prettier.

```bash
prettier --check --config /path/to/quality.json '**/*.md' '**/*.{yml,yaml}'
```

Make actionlint and ShellCheck available on `PATH` to lint workflows locally.

```bash
composer actionlint
```

## Static analysis (PHPStan)

Run static analysis. PHPStan analyzes source and tests at the configured maximum level.

```bash
composer static
```

## Unit tests (PHPUnit)

Run the full test suite. PHPUnit fails on risky tests and warnings. The error handler tests use isolated PHP processes
to exercise different Yii debug and test settings.

```bash
composer tests
```

## Worker integration validation

Validate the application's worker integration. Alternate two visitors, omit cookies on the next request, send malformed
session cookie values, exercise an upload followed by no upload, and force emission failure. Confirm after-send runs
only after successful emission.

Report the PHP version, resolved dependencies and passed checks. List skipped tests and unavailable coverage or runtime
checks separately.

See [agent validation stages](agents.md#verify-each-stage) for skill installation and native discovery checks.

## Worker session and response lifecycle tests

Run these checks for session isolation, response finalization and lazy service initialization across requests.

```bash
composer tests -- tests/http/stateless/ApplicationSessionTest.php
composer tests -- tests/http/stateless/ApplicationFinalizeTest.php
composer tests -- --filter LazyService
```

## Workflow security checks

CI runs zizmor and Gitleaks through the shared security workflow. Gitleaks uses its default rules and requires
`GITLEAKS_LICENSE` in the workflow.

Make zizmor available on `PATH` to audit the workflows locally with the same pedantic persona.

```bash
composer zizmor
```

Zizmor needs GitHub API access for its online audits. Use the offline flag to run without API access.

```bash
composer zizmor -- --offline
```

Report hosted CI execution and its PHP/OS matrix separately from these local commands. Keep generated reports in ignored
`internal/`.

## Passing extra arguments

Composer scripts support forwarding additional arguments using `--`.

If the CLI memory limit is too low for the full suite, set a limit for this PHPUnit run.

```bash
composer tests -- -d memory_limit=1G
```

Run PHPUnit with code coverage report generation.

```bash
composer tests -- --coverage-html internal/coverage
```

Run PHPStan with a different memory limit.

```bash
composer static -- --memory-limit=512M
```

[Back to documentation](../README.md#documentation)
