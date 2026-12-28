<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\creator\CreatorBoundaryTest} test cases.
 */
final class CreatorBoundaryProvider
{
    /**
     * @return array<string, array{string, string, array{}|null}>
     */
    public static function emptyRequestBodies(): array
    {
        return [
            'POST form' => [
                'POST',
                'application/x-www-form-urlencoded',
                [],
            ],
            'lowercase post with mixed case form and parameters' => [
                'post',
                'Application/X-WWW-Form-Urlencoded; charset=UTF-8; x=y',
                [],
            ],
            'POST multipart form' => [
                'POST',
                'multipart/form-data; boundary=abc',
                [],
            ],
            'POST JSON' => [
                'POST',
                'application/json',
                null,
            ],
            'POST missing media type before separator' => [
                'POST',
                ';application/x-www-form-urlencoded',
                null,
            ],
            'POST without content type' => [
                'POST',
                '',
                null,
            ],
            'PUT form' => [
                'PUT',
                'application/x-www-form-urlencoded',
                null,
            ],
            'GET JSON' => [
                'GET',
                'application/json',
                null,
            ],
        ];
    }
}
