<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\http\stateless\ApplicationCookieTest} test cases.
 */
final class CookieValidationProvider
{
    /**
     * @return array<string, array{string}>
     */
    public static function responseCookieRoutes(): array
    {
        return [
            'response component' => ['site/add-cookies-to-response'],
            'response returned by the action' => ['site/replacementcookie'],
        ];
    }
}
