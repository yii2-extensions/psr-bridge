<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\creator;

use PHPUnit\Framework\Attributes\Group;
use yii2\extensions\psrbridge\creator\FullPathUploadedFile;
use yii2\extensions\psrbridge\tests\support\{HelperFactory, TestCase};

use function file_get_contents;
use function is_file;
use function unlink;

use const UPLOAD_ERR_OK;

/**
 * Unit tests for {@see FullPathUploadedFile} delegation to the wrapped PSR-7 uploaded file.
 */
#[Group('http')]
#[Group('creator')]
final class FullPathUploadedFileTest extends TestCase
{
    public function testDelegatesMetadataAndStreamToWrappedFile(): void
    {
        $stream = HelperFactory::createStream($this->createTempFileWithContent('payload'), 'rb');
        $wrapped = HelperFactory::createUploadedFile('a.jpg', 'image/jpeg', $stream, UPLOAD_ERR_OK, 7);

        $file = new FullPathUploadedFile($wrapped, 'album/2026/a.jpg');

        self::assertSame(
            'album/2026/a.jpg',
            $file->getFullPath(),
            'Full path must be the one given.',
        );
        self::assertSame(
            'a.jpg',
            $file->getClientFilename(),
            'Client filename must come from the wrapped file.',
        );
        self::assertSame(
            'image/jpeg',
            $file->getClientMediaType(),
            'Client media type must come from the wrapped file.',
        );
        self::assertSame(
            UPLOAD_ERR_OK,
            $file->getError(),
            'Error code must come from the wrapped file.',
        );
        self::assertSame(
            7,
            $file->getSize(),
            'Size must come from the wrapped file.',
        );
        self::assertSame(
            $stream,
            $file->getStream(),
            'Stream must be the one of the wrapped file.',
        );
    }

    public function testMovesWrappedFileToTarget(): void
    {
        $source = $this->createTempFileWithContent('payload');

        $target = "{$source}.moved";

        $file = new FullPathUploadedFile(
            HelperFactory::createUploadedFile('a.jpg', 'image/jpeg', $source, UPLOAD_ERR_OK, 7),
            'album/2026/a.jpg',
        );

        try {
            $file->moveTo($target);

            self::assertSame(
                'payload',
                file_get_contents($target),
                'Target must hold the uploaded content.',
            );
        } finally {
            if (is_file($target)) {
                unlink($target);
            }
        }
    }
}
