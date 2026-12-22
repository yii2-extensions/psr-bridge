<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\adapter;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use RuntimeException;
use yii2\extensions\psrbridge\adapter\ContentStream;
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\tests\provider\ContentStreamProvider;
use yii2\extensions\psrbridge\tests\support\TestCase;

use const SEEK_END;

/**
 * Unit tests for the {@see ContentStream} PSR-7 stream that keeps its contents in a `string`.
 *
 * {@see ContentStreamProvider} for test case data providers.
 */
#[Group('adapter')]
final class ContentStreamTest extends TestCase
{
    public function testCloseReleasesContents(): void
    {
        $stream = new ContentStream('content');

        $stream->close();

        self::assertSame(
            '',
            (string) $stream,
            'Closed stream must cast to an empty string.',
        );
        self::assertNull(
            $stream->getSize(),
            "Closed stream size must be 'null'.",
        );
        self::assertTrue(
            $stream->eof(),
            'Closed stream must report the end.',
        );
        self::assertFalse(
            $stream->isReadable(),
            'Closed stream must not be readable.',
        );
        self::assertFalse(
            $stream->isSeekable(),
            'Closed stream must not be seekable.',
        );
        self::assertFalse(
            $stream->isWritable(),
            'Closed stream must not be writable.',
        );
    }

    public function testDetachReturnsNullAndReleasesContents(): void
    {
        $stream = new ContentStream('content');

        self::assertNull(
            $stream->detach(),
            'No resource can be detached.',
        );
        self::assertNull(
            $stream->getSize(),
            "Detached stream size must be 'null'.",
        );
        self::assertFalse(
            $stream->isReadable(),
            'Detached stream must not be readable.',
        );
    }

    public function testEmptyStreamByDefault(): void
    {
        $stream = new ContentStream();

        self::assertSame(
            0,
            $stream->getSize(),
            'Default size must be zero.',
        );
        self::assertTrue(
            $stream->eof(),
            'Empty stream must start at the end.',
        );
        self::assertSame(
            '',
            $stream->read(10),
            'Empty stream must read nothing.',
        );
    }

    public function testGetContentsReturnsRemainingBytesAndMovesToEnd(): void
    {
        $stream = new ContentStream('0123456789');

        $stream->seek(4);

        self::assertSame(
            '456789',
            $stream->getContents(),
            'Only the bytes after the position are returned.',
        );
        self::assertSame(
            10,
            $stream->tell(),
            'Position must be at the end.',
        );
        self::assertSame(
            '',
            $stream->getContents(),
            'Nothing remains at the end.',
        );
    }

    public function testGetMetadataReportsNothing(): void
    {
        $stream = new ContentStream('content');

        self::assertSame(
            [],
            $stream->getMetadata(),
            'Whole metadata must be an empty array.',
        );
        self::assertNull(
            $stream->getMetadata('uri'),
            "Metadata key must be 'null'.",
        );
    }

    public function testOpenStreamIsReadableSeekableAndWritable(): void
    {
        $stream = new ContentStream('content');

        self::assertTrue(
            $stream->isReadable(),
            'Open stream must be readable.',
        );
        self::assertTrue(
            $stream->isSeekable(),
            'Open stream must be seekable.',
        );
        self::assertTrue(
            $stream->isWritable(),
            'Open stream must be writable.',
        );
        self::assertSame(
            7,
            $stream->getSize(),
            'Size must be the content length in bytes.',
        );
    }

    public function testReadAdvancesPositionUntilEnd(): void
    {
        $stream = new ContentStream('0123456789');

        self::assertFalse(
            $stream->eof(),
            'Unread stream must not report the end.',
        );
        self::assertSame(
            '0123',
            $stream->read(4),
            'First chunk must start at the beginning.',
        );
        self::assertSame(
            4,
            $stream->tell(),
            'Position must follow the bytes read.',
        );
        self::assertSame(
            '',
            $stream->read(0),
            'Zero length must read nothing.',
        );
        self::assertSame(
            '456789',
            $stream->read(100),
            'Last chunk must stop at the end.',
        );
        self::assertSame(
            10,
            $stream->tell(),
            'Position must stop at the size.',
        );
        self::assertTrue(
            $stream->eof(),
            'Fully read stream must report the end.',
        );
    }

    public function testRewindMovesPositionToBeginning(): void
    {
        $stream = new ContentStream('content');

        $stream->read(4);
        $stream->rewind();

        self::assertSame(
            0,
            $stream->tell(),
            'Position must be zero.',
        );
        self::assertSame(
            'content',
            $stream->getContents(),
            'Whole contents must be readable again.',
        );
    }

    #[DataProviderExternal(ContentStreamProvider::class, 'seekWithinContents')]
    public function testSeekMovesPositionForEachMode(int $offset, int $whence, int $expected): void
    {
        $stream = new ContentStream('0123456789');

        $stream->seek(4);
        $stream->seek($offset, $whence);

        self::assertSame(
            $expected,
            $stream->tell(),
            'Position must match the seek target.',
        );
    }

    public function testThrowRuntimeExceptionForNegativeReadLength(): void
    {
        $stream = new ContentStream('content');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            Message::STREAM_READ_LENGTH_INVALID->getMessage(),
        );

        $stream->read(-1);
    }

    #[DataProviderExternal(ContentStreamProvider::class, 'seekOutsideContents')]
    public function testThrowRuntimeExceptionForSeekOutsideContents(int $offset, int $whence): void
    {
        $stream = new ContentStream('content');

        $stream->seek(4);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            Message::CONTENT_STREAM_SEEK_POSITION_INVALID->getMessage(),
        );

        $stream->seek($offset, $whence);
    }

    public function testThrowRuntimeExceptionForUnknownSeekMode(): void
    {
        $stream = new ContentStream('content');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            Message::STREAM_SEEK_MODE_INVALID->getMessage(),
        );

        $stream->seek(0, 99);
    }

    #[DataProviderExternal(ContentStreamProvider::class, 'closedStreamOperations')]
    public function testThrowRuntimeExceptionWhenClosedStreamIsUsed(string $operation): void
    {
        $stream = new ContentStream('content');

        $stream->close();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            Message::STREAM_UNAVAILABLE->getMessage(),
        );

        match ($operation) {
            'getContents' => $stream->getContents(),
            'read' => $stream->read(1),
            'rewind' => $stream->rewind(),
            'seek' => $stream->seek(0),
            'tell' => $stream->tell(),
            default => $stream->write('x'),
        };
    }

    public function testToStringReturnsWholeContentsAndMovesToEnd(): void
    {
        $stream = new ContentStream('content');

        $stream->read(3);

        self::assertSame(
            'content',
            (string) $stream,
            'Cast must ignore the current position.',
        );
        self::assertSame(
            7,
            $stream->tell(),
            'Position must be at the end.',
        );
    }

    public function testWriteAppendsAtEnd(): void
    {
        $stream = new ContentStream('abc');

        $stream->seek(0, SEEK_END);

        self::assertSame(
            3,
            $stream->write('def'),
            'Written byte count must be returned.',
        );
        self::assertSame(
            'abcdef',
            (string) $stream,
            'Bytes must be appended.',
        );
        self::assertSame(
            6,
            $stream->getSize(),
            'Size must grow with the write.',
        );
    }

    public function testWriteReplacesBytesAtPositionAndExtendsContents(): void
    {
        $stream = new ContentStream('0123456789');

        $stream->seek(8);

        self::assertSame(
            4,
            $stream->write('abcd'),
            'Written byte count must be returned.',
        );
        self::assertSame(
            12,
            $stream->tell(),
            'Position must follow the bytes written.',
        );
        self::assertSame(
            '01234567abcd',
            (string) $stream,
            'Existing bytes are replaced and the rest appended.',
        );

        $stream->seek(2);
        $stream->write('XY');

        self::assertSame(
            '01XY4567abcd',
            (string) $stream,
            'Write inside the contents must not change the size.',
        );
    }
}
