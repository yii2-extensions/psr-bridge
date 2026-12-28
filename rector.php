<?php

declare(strict_types=1);

use PHPForge\CodingStandard\Linter;
use Rector\CodingStyle\Rector\ArrowFunction\ArrowFunctionDelegatingCallToFirstClassCallableRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\Php84\Rector\Foreach_\{ForeachToArrayAllRector, ForeachToArrayAnyRector};
use Rector\TypeDeclaration\Rector\ClassLike\AddVoidReturnTypeWhereNoReturnRector;

return Linter::AUTO->rector(__DIR__)
    ->withImportNames(importDocBlockNames: false)
    ->withSkip(
        [
            // Applications override these methods without a return type; the scenario tests that case.
            AddVoidReturnTypeWhereNoReturnRector::class => [
                __DIR__ . '/src/http',
                __DIR__ . '/tests/support/WorkerScenarios.php',
            ],
            // Error handlers are compared and mocked as array callables.
            ArrayToFirstClassCallableRector::class,
            ArrowFunctionDelegatingCallToFirstClassCallableRector::class => [
                __DIR__ . '/tests/support/MockerExtension.php',
            ],
            ClassPropertyAssignToConstructorPromotionRector::class => [
                __DIR__ . '/src/adapter/RangeStream.php',
            ],
            // A plain loop is faster than a callback per element.
            ForeachToArrayAllRector::class,
            ForeachToArrayAnyRector::class,
        ],
    );
