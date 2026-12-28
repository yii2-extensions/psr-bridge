<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use const SEEK_CUR;
use const SEEK_END;
use const SEEK_SET;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\adapter\RangeResponseTest} and
 * {@see \yii2\extensions\psrbridge\tests\adapter\RangeStreamTest} test cases.
 */
final class RangeProvider
{
    /**
     * @return array<string, array{array{int}|bool|float|int|string|null, bool|int|string}>
     */
    public static function invalidOffsets(): array
    {
        return [
            'boolean start' => [false, 8],
            'floating point start' => [3.0, 8],
            'boolean end' => [3, true],
            'decimal string' => ['3.0', 8],
            'scientific notation' => ['3e0', 8],
            'leading space' => [' 3', 8],
            'plus sign' => ['+3', 8],
            'negative start' => ['-1', 8],
            'empty start' => ['', 8],
            'trailing letter' => ['3x', 8],
            'array start' => [[3], 8],
            'start overflow' => ['18446744073709551616', 8],
            'end overflow' => [3, '18446744073709551616'],
            'null start' => [null, 8],
        ];
    }

    /**
     * @return array<string, array{string, string|null, string, int, string}>
     */
    public static function preparedDownloads(): array
    {
        return [
            'GET without a range' => ['GET', null, '0123456789abcdef', 200, ''],
            'GET bounded range' => ['GET', 'bytes=3-8', '345678', 206, 'bytes 3-8/16'],
            'GET open range' => ['GET', 'bytes=3-', '3456789abcdef', 206, 'bytes 3-15/16'],
            'GET suffix range' => ['GET', 'bytes=-6', 'abcdef', 206, 'bytes 10-15/16'],
            'GET complete range' => ['GET', 'bytes=0-15', '0123456789abcdef', 200, ''],
            'GET padded offsets' => ['GET', 'bytes=003-008', '345678', 206, 'bytes 003-008/16'],
            'GET padded zero' => ['GET', 'bytes=000-008', '012345678', 206, 'bytes 000-008/16'],
            'GET end beyond file' => ['GET', 'bytes=3-999999999999999999999999', '3456789abcdef', 206, 'bytes 3-15/16'],
            'HEAD without a range' => ['HEAD', null, '0123456789abcdef', 200, ''],
            'HEAD bounded range' => ['HEAD', 'bytes=3-8', '345678', 206, 'bytes 3-8/16'],
        ];
    }

    /**
     * @return array<string, array{bool, int}>
     */
    public static function unavailableStreamSeeks(): array
    {
        return [
            'closed from start' => [false, SEEK_SET],
            'closed from current position' => [false, SEEK_CUR],
            'closed from end' => [false, SEEK_END],
            'detached from start' => [true, SEEK_SET],
            'detached from current position' => [true, SEEK_CUR],
            'detached from end' => [true, SEEK_END],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsatisfiableRanges(): array
    {
        return [
            'start at file size' => ['bytes=16-'],
            'reversed offsets' => ['bytes=8-3'],
            'start overflow' => ['bytes=999999999999999999999999-'],
            'decimal start' => ['bytes=3.0-8'],
            'scientific notation' => ['bytes=3e0-8'],
        ];
    }
}
