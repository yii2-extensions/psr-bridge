<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\creator;

use PHPUnit\Framework\Attributes\Group;
use yii2\extensions\psrbridge\creator\ServerRequest;
use yii2\extensions\psrbridge\tests\support\HelperFactory;

/**
 * Runs the PSR-7 integration tests of `php-http/psr7-integration-tests` for {@see ServerRequest}.
 */
#[Group('creator')]
final class ServerRequestIntegrationTest extends \Http\Psr7Test\ServerRequestIntegrationTest
{
    /**
     * @return ServerRequest Request created from the globals of the test process.
     */
    public function createSubject(): ServerRequest
    {
        return ServerRequest::fromGlobals(
            HelperFactory::createStreamFactory(),
            HelperFactory::createUploadedFileFactory(),
        );
    }
}
