<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use yii2\extensions\psrbridge\http\Session;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\http\WorkerBoundaryTest} test cases.
 */
final class WorkerBoundaryProvider
{
    /**
     * @return array<string, array{array{lifetime?: int|null}, bool}>
     */
    public static function sessionCookieLifetimes(): array
    {
        return [
            'missing lifetime' => [[], false],
            'null lifetime' => [['lifetime' => null], false],
            'zero lifetime' => [['lifetime' => 0], false],
            'positive lifetime' => [['lifetime' => 120], true],
        ];
    }

    /**
     * @return array<string, array{bool, class-string<\yii\web\Session>}>
     */
    public static function sessionIdentityRotation(): array
    {
        return [
            'bridge with explicit close' => [true, Session::class],
            'bridge without explicit close' => [false, Session::class],
            'Yii with explicit close' => [true, \yii\web\Session::class],
            'Yii without explicit close' => [false, \yii\web\Session::class],
        ];
    }
}
