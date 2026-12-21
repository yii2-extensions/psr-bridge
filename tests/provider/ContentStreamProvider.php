<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use const SEEK_CUR;
use const SEEK_END;
use const SEEK_SET;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\adapter\ContentStreamTest} test cases.
 *
 * Provides representative input/output pairs for seeking in, and using a closed, content stream.
 */
final class ContentStreamProvider
{
    /**
     * @return array<string, array{string}>
     */
    public static function closedStreamOperations(): array
    {
        return [
            'getContents' => ['getContents'],
            'read' => ['read'],
            'rewind' => ['rewind'],
            'seek' => ['seek'],
            'tell' => ['tell'],
            'write' => ['write'],
        ];
    }

    /**
     * Targets outside a stream of `7` bytes positioned at byte `4`.
     *
     * @return array<string, array{int, int}>
     */
    public static function seekOutsideContents(): array
    {
        return [
            'absolute before the beginning' => [-1, SEEK_SET],
            'absolute past the end' => [8, SEEK_SET],
            'from the end before the beginning' => [-8, SEEK_END],
            'from the end past the end' => [1, SEEK_END],
            'relative before the beginning' => [-5, SEEK_CUR],
            'relative past the end' => [4, SEEK_CUR],
        ];
    }

    /**
     * Targets inside a stream of `10` bytes positioned at byte `4`, with the resulting position.
     *
     * @return array<string, array{int, int, int}>
     */
    public static function seekWithinContents(): array
    {
        return [
            'absolute' => [3, SEEK_SET, 3],
            'absolute to the end' => [10, SEEK_SET, 10],
            'from the end' => [-3, SEEK_END, 7],
            'from the end without offset' => [0, SEEK_END, 10],
            'relative backward to the beginning' => [-4, SEEK_CUR, 0],
            'relative forward' => [2, SEEK_CUR, 6],
        ];
    }
}
