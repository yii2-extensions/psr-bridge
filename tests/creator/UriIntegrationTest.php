<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\creator;

use PHPUnit\Framework\Attributes\Group;
use yii2\extensions\psrbridge\creator\Uri;

/**
 * Runs the PSR-7 integration tests of `php-http/psr7-integration-tests` for {@see Uri}.
 */
#[Group('creator')]
final class UriIntegrationTest extends \Http\Psr7Test\UriIntegrationTest
{
    /**
     * @param string $uri URI reference to parse.
     *
     * @return Uri Parsed URI.
     */
    public function createUri($uri): Uri
    {
        return new Uri($uri);
    }
}
