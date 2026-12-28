<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\adapter\AdapterBoundaryTest} test cases.
 */
final class AdapterBoundaryProvider
{
    /**
     * @return array<string, array{array{}|bool|int|string}>
     */
    public static function invalidCookieValues(): array
    {
        return [
            'empty string' => [''],
            'boolean' => [false],
            'integer' => [42],
            'array' => [[]],
        ];
    }

    /**
     * @return array<string, array{array<int, string>}>
     */
    public static function invalidSignedCookiePayloads(): array
    {
        return [
            'empty payload' => [[]],
            'missing cookie name' => [[1 => 'value']],
            'missing cookie value' => [[0 => 'token']],
            'mismatched cookie name' => [[0 => 'wrong-name', 1 => 'value']],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedFileTuples(): array
    {
        return [
            'bare resource' => ['resource'],
            'plain string' => ['string'],
            'extra element' => ['extra'],
            'null resource' => ['missing-zero'],
            'null start' => ['missing-one'],
            'null end' => ['missing-two'],
            'missing resource index' => ['sparse-zero'],
            'missing start index' => ['sparse-one'],
            'missing end index' => ['sparse-two'],
        ];
    }
}
