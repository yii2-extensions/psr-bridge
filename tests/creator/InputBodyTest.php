<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\creator;

use PHPUnit\Framework\Attributes\Group;
use yii2\extensions\psrbridge\creator\InputBody;
use yii2\extensions\psrbridge\tests\support\{HelperFactory, TestCase};
use yii2\extensions\psrbridge\tests\support\stub\ThrowingStreamFactory;

/**
 * Unit tests for {@see InputBody} opening `php://input` on demand.
 */
#[Group('creator')]
final class InputBodyTest extends TestCase
{
    public function testStreamIsEmptyWhenFactoryFails(): void
    {
        $body = new InputBody(new ThrowingStreamFactory());

        self::assertSame(
            '',
            (string) $body->open(),
            'Failure must leave an empty body.',
        );
        self::assertSame(
            $body->open(),
            $body->open(),
            'Failure must not be retried.',
        );
    }

    public function testStreamReadsInputAndIsOpenedOnce(): void
    {
        $body = new InputBody(HelperFactory::createStreamFactory());

        $stream = $body->open();

        self::assertSame(
            $stream,
            $body->open(),
            'Every call must return the same stream.',
        );
        self::assertSame(
            'php://input',
            $stream->getMetadata('uri'),
            'Stream must read the request body.',
        );
        self::assertSame(
            'rb',
            $stream->getMetadata('mode'),
            'Stream must be read-only and binary.',
        );
    }
}
