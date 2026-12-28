<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\adapter;

use PHPUnit\Framework\Attributes\{DataProviderExternal, Group};
use yii\web\UploadedFile;
use yii2\extensions\psrbridge\creator\FullPathUploadedFile;
use yii2\extensions\psrbridge\http\Request;
use yii2\extensions\psrbridge\tests\provider\FullPathProvider;
use yii2\extensions\psrbridge\tests\support\{HelperFactory, TestCase};

/**
 * Unit tests for {@see Request} uploaded-file handling with the PSR-7 adapter.
 *
 * {@see FullPathProvider} for test case data providers.
 */
#[Group('adapter')]
#[Group('uploaded-files')]
final class UploadedFilesPsr7Test extends TestCase
{
    public function testReturnMultipleUploadedFilesWithDifferentStructures(): void
    {
        $tmpPathFile1 = $this->createTmpFile();
        $tmpFileSize1 = filesize($tmpPathFile1);

        self::assertIsInt(
            $tmpFileSize1,
            "'filesize' for 'test1.txt' should be an integer.",
        );

        $tmpPathFile2 = $this->createTmpFile();
        $tmpFileSize2 = filesize($tmpPathFile2);

        self::assertIsInt(
            $tmpFileSize2,
            "'filesize' for 'test2.php' should be an integer.",
        );

        $uploadedFiles = [
            'simple1' => HelperFactory::createUploadedFile(
                'simple1.txt',
                'text/plain',
                $tmpPathFile1,
                size: $tmpFileSize1,
            ),
            'simple2' => HelperFactory::createUploadedFile(
                'simple2.php',
                'application/x-php',
                $tmpPathFile2,
                size: $tmpFileSize2,
            ),
            'nested' => [
                'level1' => HelperFactory::createUploadedFile(
                    'nested1.txt',
                    'text/plain',
                    $tmpPathFile1,
                    size: $tmpFileSize1,
                ),
                'level2' => HelperFactory::createUploadedFile(
                    'nested2.php',
                    'application/x-php',
                    $tmpPathFile2,
                    size: $tmpFileSize2,
                ),
            ],
            'array_files' => [
                HelperFactory::createUploadedFile(
                    'array1.txt',
                    'text/plain',
                    $tmpPathFile1,
                    size: $tmpFileSize1,
                ),
                HelperFactory::createUploadedFile(
                    'array2.php',
                    'application/x-php',
                    $tmpPathFile2,
                    size: $tmpFileSize2,
                ),
            ],
        ];

        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest('POST', '/upload')->withUploadedFiles($uploadedFiles),
        );

        $convertedFiles = $request->getUploadedFiles();

        self::assertCount(
            4,
            $convertedFiles,
            "Should return all '4' top-level items in the 'UploadedFiles' array, matching the original structure.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $convertedFiles['simple1'] ?? null,
            "'simple1' should be an instance of 'UploadedFile', representing a single uploaded file.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $convertedFiles['simple2'] ?? null,
            "'simple2' should be an instance of 'UploadedFile', representing a single uploaded file.",
        );
        self::assertIsArray(
            $convertedFiles['nested'] ?? null,
            "'nested' should be an array, representing a nested structure of uploaded files.",
        );
        self::assertCount(
            2,
            $convertedFiles['nested'],
            "'nested' array should contain exactly '2' items: 'level1' and 'level2'.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $convertedFiles['nested']['level1'] ?? null,
            "'nested['level1']' should be an instance of 'UploadedFile', representing a nested uploaded file.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $convertedFiles['nested']['level2'] ?? null,
            "'nested['level2']' should be an instance of 'UploadedFile', representing a nested uploaded file.",
        );
        self::assertIsArray(
            $convertedFiles['array_files'] ?? null,
            "'array_files' should be an array, representing a list of uploaded files.",
        );
        self::assertCount(
            2,
            $convertedFiles['array_files'],
            "'array_files' should contain exactly '2' items, each representing an uploaded file.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $convertedFiles['array_files'][0] ?? null,
            "'array_files[0]' should be an instance of 'UploadedFile', representing the first file in the array.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $convertedFiles['array_files'][1] ?? null,
            "'array_files[1]' should be an instance of 'UploadedFile', representing the second file in the array.",
        );
    }

    public function testReturnUploadedFileForFailedUploadWithoutAccessingStream(): void
    {
        $uploadedFileFactory = HelperFactory::createUploadedFileFactory();
        $streamFactory = HelperFactory::createStreamFactory();

        $failedUpload = $uploadedFileFactory->createUploadedFile(
            $streamFactory->createStream(),
            0,
            UPLOAD_ERR_NO_FILE,
            '',
            '',
        );

        $psr7Request = HelperFactory::createRequest('POST', '/upload')
            ->withUploadedFiles(['avatar' => $failedUpload]);
        $request = new Request();

        $request->setPsr7Request($psr7Request);
        $files = $request->getUploadedFiles();

        $avatar = $files['avatar'] ?? null;

        self::assertInstanceOf(
            UploadedFile::class,
            $avatar,
            "Failed upload must still yield an 'UploadedFile'.",
        );
        self::assertSame(
            UPLOAD_ERR_NO_FILE,
            $avatar->error,
            'Error code must be preserved.',
        );
        self::assertSame(
            '',
            $avatar->tempName,
            'Temp name must be empty for failed uploads.',
        );
        self::assertSame(
            0,
            $avatar->size,
            'Size must be preserved as `int`.',
        );
    }

    public function testReturnUploadedFilesRecursivelyConvertsNestedArrays(): void
    {
        $file1 = dirname(__DIR__) . '/support/stub/files/test1.txt';
        $size1 = filesize($file1);

        self::assertIsInt(
            $size1,
            "'filesize' for 'test1.txt' should be an integer.",
        );

        $file2 = dirname(__DIR__) . '/support/stub/files/test2.php';
        $size2 = filesize($file2);

        self::assertIsInt(
            $size2,
            "'filesize' for 'test2.php' should be an integer.",
        );

        $uploadedFile1 = HelperFactory::createUploadedFile('test1.txt', 'text/plain', $file1, size: $size1);
        $uploadedFile2 = HelperFactory::createUploadedFile('test2.php', 'application/x-php', $file2, size: $size2);

        $deepNestedFiles = [
            'docs' => [
                'sub' => [
                    'file1' => $uploadedFile1,
                    'file2' => $uploadedFile2,
                ],
            ],
        ];

        $psr7Request = HelperFactory::createRequest('POST', '/upload')->withUploadedFiles($deepNestedFiles);

        $request = new Request();

        $request->setPsr7Request($psr7Request);

        $deepNestedUploadedFiles = $request->getUploadedFiles();

        $expectedUploadedFiles = [
            'file1' => [
                'name' => 'test1.txt',
                'type' => 'text/plain',
                'tempName' => $file1,
                'error' => UPLOAD_ERR_OK,
                'size' => $size1,
            ],
            'file2' => [
                'name' => 'test2.php',
                'type' => 'application/x-php',
                'tempName' => $file2,
                'error' => UPLOAD_ERR_OK,
                'size' => $size2,
            ],
        ];

        foreach ($deepNestedUploadedFiles as $nestedUploadFiles) {
            if (is_array($nestedUploadFiles)) {
                foreach ($nestedUploadFiles as $uploadedFiles) {
                    if (is_array($uploadedFiles)) {
                        foreach ($uploadedFiles as $name => $uploadedFile) {
                            self::assertInstanceOf(
                                UploadedFile::class,
                                $uploadedFile,
                                "Uploaded file '{$name}' should be an instance of '" . UploadedFile::class . "'.",
                            );

                            if (isset($expectedUploadedFiles[$name]) === false) {
                                self::fail("Expected uploaded files should contain the key '{$name}'.");
                            }

                            $this->assertUploadedFileProps($uploadedFile, $expectedUploadedFiles[$name]);
                        }
                    }
                }
            }
        }
    }

    public function testReturnUploadedFilesWhenAdapterIsSet(): void
    {
        $file1 = dirname(__DIR__) . '/support/stub/files/test1.txt';
        $size1 = filesize($file1);

        self::assertIsInt(
            $size1,
            "'filesize' for 'test1.txt' should be an integer.",
        );

        $file2 = dirname(__DIR__) . '/support/stub/files/test2.php';
        $size2 = filesize($file2);

        self::assertIsInt(
            $size2,
            "'filesize' for 'test2.php' should be an integer.",
        );

        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest('POST', '/upload')
                ->withUploadedFiles(
                    [
                        'file1' => HelperFactory::createUploadedFile(
                            'test1.txt',
                            'text/plain',
                            $file1,
                            size: $size1,
                        ),
                        'file2' => HelperFactory::createUploadedFile(
                            'test2.php',
                            'application/x-php',
                            $file2,
                            size: $size2,
                        ),
                    ],
                ),
        );

        $uploadedFiles = $request->getUploadedFiles();

        $expectedUploadedFiles = [
            'file1' => [
                'name' => 'test1.txt',
                'type' => 'text/plain',
                'tempName' => $file1,
                'error' => UPLOAD_ERR_OK,
                'size' => $size1,
            ],
            'file2' => [
                'name' => 'test2.php',
                'type' => 'application/x-php',
                'tempName' => $file2,
                'error' => UPLOAD_ERR_OK,
                'size' => $size2,
            ],
        ];

        foreach ($uploadedFiles as $name => $uploadedFile) {
            self::assertInstanceOf(
                UploadedFile::class,
                $uploadedFile,
                "Value for {$name} should be an instance of UploadedFile.",
            );

            if (isset($expectedUploadedFiles[$name]) === false) {
                self::fail("Expected uploaded files should contain the key '{$name}'.");
            }

            $this->assertUploadedFileProps($uploadedFile, $expectedUploadedFiles[$name]);
        }
    }

    #[DataProviderExternal(FullPathProvider::class, 'errors')]
    public function testReturnUploadedFilesWithFullPathOnlyWhenPsr7FileCarriesIt(int $error): void
    {
        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest('POST', '/upload')->withUploadedFiles(
                [
                    'decorated' => new FullPathUploadedFile(
                        HelperFactory::createUploadedFile(
                            'a.jpg',
                            'image/jpeg',
                            HelperFactory::createStream($this->createTmpFile()),
                            $error,
                            7,
                        ),
                        'album/2026/a.jpg',
                    ),
                    'plain' => HelperFactory::createUploadedFile(
                        'b.jpg',
                        'image/jpeg',
                        HelperFactory::createStream($this->createTmpFile()),
                        $error,
                        7,
                    ),
                ],
            ),
        );

        $uploadedFiles = $request->getUploadedFiles();

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFiles['decorated'] ?? null,
            'Decorated upload must be converted.',
        );
        self::assertSame(
            'album/2026/a.jpg',
            $uploadedFiles['decorated']->fullPath,
            'Full path must be carried by the PSR-7 file.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFiles['plain'] ?? null,
            'Plain upload must be converted.',
        );
        self::assertNull(
            $uploadedFiles['plain']->fullPath,
            "A PSR-7 file without a full path must yield 'null'.",
        );
    }

    public function testReturnUploadedFileWithFullPathFromGlobals(): void
    {
        $_FILES = [
            'avatar' => [
                'name' => 'me.png',
                'type' => 'image/png',
                'tmp_name' => $this->createTmpFile(),
                'error' => UPLOAD_ERR_OK,
                'size' => 0,
                'full_path' => 'pictures/me.png',
            ],
        ];
        $_SERVER = [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/upload',
        ];

        $request = new Request();

        $request->setPsr7Request(HelperFactory::createRequestFromGlobals());

        $uploadedFiles = $request->getUploadedFiles();

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFiles['avatar'] ?? null,
            'Upload from globals must be converted.',
        );
        self::assertSame(
            'pictures/me.png',
            $uploadedFiles['avatar']->fullPath,
            "Full path must come from 'full_path' of the globals.",
        );
    }

    public function testReturnUploadedFileWithZeroSizeWhenPsr7FileSizeIsNull(): void
    {
        $file1 = dirname(__DIR__) . '/support/stub/files/test1.txt';

        $request = new Request();

        $request->setPsr7Request(
            HelperFactory::createRequest('POST', '/upload')
                ->withUploadedFiles(
                    [
                        'test_file' => HelperFactory::createUploadedFile(
                            'test1.txt',
                            'text/plain',
                            $file1,
                        ),
                    ],
                ),
        );

        $uploadedFiles = $request->getUploadedFiles();

        self::assertArrayHasKey(
            'test_file',
            $uploadedFiles,
            "Uploaded files array should contain the 'test_file' key.",
        );

        $uploadedFile = $uploadedFiles['test_file'] ?? null;

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFile,
            "Value for 'test_file' should be an instance of UploadedFile.",
        );
        $this->assertUploadedFileProps(
            $uploadedFile,
            [
                'error' => UPLOAD_ERR_OK,
                'name' => 'test1.txt',
                'size' => 0,
                'tempName' => $file1,
                'type' => 'text/plain',
            ],
        );
    }

    /**
     * @param array{error: int, name: string, size: int, tempName: string, type: string} $expected
     */
    private function assertUploadedFileProps(UploadedFile $uploadedFile, array $expected): void
    {
        self::assertSame(
            $expected['error'],
            $uploadedFile->error,
            "UploadedFile 'error' property should be as expected, got '" . $expected['error'] . "'.",
        );
        self::assertSame(
            $expected['name'],
            $uploadedFile->name,
            "UploadedFile 'name' property should be as expected, got '" . $expected['name'] . "'.",
        );
        self::assertSame(
            $expected['size'],
            $uploadedFile->size,
            "UploadedFile 'size' property should be as expected, got '" . $expected['size'] . "'.",
        );
        self::assertSame(
            $expected['type'],
            $uploadedFile->type,
            "UploadedFile 'type' property should be as expected, got '" . $expected['type'] . "'.",
        );
        self::assertSame(
            $expected['tempName'],
            $uploadedFile->tempName,
            "UploadedFile 'tempName' property should be as expected, got '" . $expected['tempName'] . "'.",
        );

        $runtimePath = dirname(__DIR__, 2) . '/runtime';

        self::assertTrue(
            $uploadedFile->saveAs("{$runtimePath}/{$uploadedFile->name}", false),
            "UploadedFile '{$uploadedFile->name}' should be saved to the runtime directory successfully.",
        );
        self::assertFileExists(
            "{$runtimePath}/{$uploadedFile->name}",
            "UploadedFile '{$uploadedFile->name}' should exist in the runtime directory after saving.",
        );

        unlink("{$runtimePath}/{$uploadedFile->name}");
    }
}
