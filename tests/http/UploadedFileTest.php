<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\http;

use Closure;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use yii\base\InvalidConfigException;
use yii2\extensions\psrbridge\adapter\ServerRequestAdapter;
use yii2\extensions\psrbridge\creator\{FullPathUploadedFile, UploadedFileCreator};
use yii2\extensions\psrbridge\exception\Message;
use yii2\extensions\psrbridge\http\UploadedFile;
use yii2\extensions\psrbridge\tests\provider\{FullPathProvider, UploadedFileProvider};
use yii2\extensions\psrbridge\tests\support\{HelperFactory, TestCase};
use yii2\extensions\psrbridge\tests\support\stub\{ComplexUploadedFileModel, UploadedFileModel};

use function file_get_contents;
use function is_file;
use function unlink;

use const UPLOAD_ERR_CANT_WRITE;
use const UPLOAD_ERR_OK;

/**
 * Unit tests for {@see UploadedFile} upload conversion and retrieval behavior.
 *
 * {@see FullPathProvider} and {@see UploadedFileProvider} for test case data providers.
 */
final class UploadedFileTest extends TestCase
{
    public function testConvertPsr7FileWithErrorShouldNotThrowException(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/post')
                ->withUploadedFiles(
                    [
                        'error-file' => HelperFactory::createUploadedFile(
                            'error-file.txt',
                            'text/plain',
                            HelperFactory::createStream($this->createTmpFile()),
                            UPLOAD_ERR_CANT_WRITE,
                            100,
                        ),
                    ],
                ),
            ),
        );

        $uploadedFile = UploadedFile::getInstanceByName('error-file');

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFile,
            'Should return an instance of UploadedFile even when there is an upload error.',
        );
        self::assertSame(
            'error-file.txt',
            $uploadedFile->name,
            "Should preserve the original file 'name' even when there is an upload error.",
        );
        self::assertSame(
            'text/plain',
            $uploadedFile->type,
            "Should preserve the original file 'type' even when there is an upload error.",
        );
        self::assertSame(
            '',
            $uploadedFile->tempName,
            "Should have an empty 'tempName' when there is an upload error.",
        );
        self::assertSame(
            UPLOAD_ERR_CANT_WRITE,
            $uploadedFile->error,
            "Should preserve the upload 'error' code from PSR-7 UploadedFile.",
        );
        self::assertSame(
            100,
            $uploadedFile->size,
            "Should preserve the original file 'size' even when there is an upload error.",
        );
    }

    public function testConvertPsr7FileWithNullSizeShouldDefaultToZero(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/post')
                ->withUploadedFiles(
                    [
                        'null-size-file' => HelperFactory::createUploadedFileFactory()->createUploadedFile(
                            HelperFactory::createStream($this->createTmpFile()),
                            null,
                            UPLOAD_ERR_CANT_WRITE,
                            'null-size-file.txt',
                            'text/plain',
                        ),
                    ],
                ),
            ),
        );

        $uploadedFile = UploadedFile::getInstanceByName('null-size-file');

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFile,
            "Should return an instance of UploadedFile with 'null' size.",
        );
        self::assertSame(
            0,
            $uploadedFile->size,
            "Should default to exactly '0' when PSR-7 'getSize()' method returns 'null' in error condition.",
        );
    }

    #[DataProviderExternal(FullPathProvider::class, 'errors')]
    public function testFullPathIsNullForPlainPsr7UploadedFile(int $error): void
    {
        $this->attachUploadedFiles(
            [
                'upload' => [
                    'name' => 'first.txt',
                    'type' => 'text/plain',
                    'error' => $error,
                    'size' => 7,
                ],
            ],
        );

        $file = UploadedFile::getInstanceByName('upload');

        self::assertInstanceOf(
            UploadedFile::class,
            $file,
            'Upload must be found by its input name.',
        );
        self::assertNull(
            $file->fullPath,
            "A PSR-7 file without a full path must yield 'null'.",
        );
    }

    #[DataProviderExternal(FullPathProvider::class, 'errors')]
    public function testFullPathIsReadFromDecoratedPsr7UploadedFile(int $error): void
    {
        $stream = HelperFactory::createStream($this->createTempFileWithContent('payload'), 'rb');

        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')->withUploadedFiles(
                    [
                        'upload' => new FullPathUploadedFile(
                            HelperFactory::createUploadedFile('first.txt', 'text/plain', $stream, $error, 7),
                            'folder/first.txt',
                        ),
                    ],
                ),
            ),
        );

        $file = UploadedFile::getInstanceByName('upload');

        self::assertInstanceOf(
            UploadedFile::class,
            $file,
            'Upload must be found by its input name.',
        );
        self::assertSame(
            'folder/first.txt',
            $file->fullPath,
            'Full path must be carried by the PSR-7 file.',
        );
    }

    /**
     * @param array<string, array<string, mixed>> $files
     */
    #[DataProviderExternal(FullPathProvider::class, 'specifications')]
    public function testFullPathReachesUploadedFileFromFileSpecification(
        array $files,
        string $name,
        string|null $expected,
    ): void {
        $creator = new UploadedFileCreator(
            HelperFactory::createUploadedFileFactory(),
            HelperFactory::createStreamFactory(),
        );

        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')
                    ->withUploadedFiles($creator->createFromGlobals($files)),
            ),
        );

        $file = UploadedFile::getInstanceByName($name);

        self::assertInstanceOf(
            UploadedFile::class,
            $file,
            'Upload must be found by its input name.',
        );
        self::assertSame(
            $expected,
            $file->fullPath,
            'Full path must match the file specification.',
        );
    }

    public function testGetInstancesWithComplexUploadedFileModelAndPsr7AdapterForMultipleFiles(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')
                ->withUploadedFiles(
                    [
                        'Complex_Model-Name[file_attribute]' => [
                            HelperFactory::createUploadedFile(
                                'psr7-complex-array-1.txt',
                                'text/plain',
                                HelperFactory::createStream($this->createTmpFile()),
                                UPLOAD_ERR_OK,
                                38,
                            ),
                            HelperFactory::createUploadedFile(
                                'psr7-complex-array-2.txt',
                                'text/plain',
                                HelperFactory::createStream($this->createTmpFile()),
                                UPLOAD_ERR_OK,
                                38,
                            ),
                        ],
                    ],
                ),
            ),
        );

        $files = UploadedFile::getInstances(new ComplexUploadedFileModel(), 'file_attribute');

        self::assertCount(
            2,
            $files,
            'Should return an array with two files when using PSR-7 with ComplexUploadedFileModel for multiple files.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[0] ?? null,
            'Should return an instance of UploadedFile for first PSR-7 file with ComplexUploadedFileModel.',
        );
        self::assertSame(
            'psr7-complex-array-1.txt',
            $files[0]->name,
            "Should preserve 'name' from first PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertSame(
            'text/plain',
            $files[0]->type,
            "Should preserve 'type' from first PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertSame(
            UPLOAD_ERR_OK,
            $files[0]->error,
            "Should preserve 'error' from first PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertSame(
            38,
            $files[0]->size,
            "Should preserve 'size' from first PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertNotEmpty(
            $files[0]->tempName,
            "Should have a valid 'tempName' from first PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[1] ?? null,
            'Should return an instance of UploadedFile for second PSR-7 file with ComplexUploadedFileModel.',
        );
        self::assertSame(
            'psr7-complex-array-2.txt',
            $files[1]->name,
            "Should preserve 'name' from second PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertSame(
            'text/plain',
            $files[1]->type,
            "Should preserve 'type' from second PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertSame(
            UPLOAD_ERR_OK,
            $files[1]->error,
            "Should preserve 'error' from second PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertSame(
            38,
            $files[1]->size,
            "Should preserve 'size' from second PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertNotEmpty(
            $files[1]->tempName,
            "Should have a valid 'tempName' from second PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
    }

    public function testGetInstancesWithComplexUploadedFileModelAndPsr7AdapterWithMixedErrorFiles(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')
                ->withUploadedFiles(
                    [
                        'Complex_Model-Name[file_attribute]' => [
                            HelperFactory::createUploadedFile(
                                'psr7-complex-success-file.txt',
                                'text/plain',
                                HelperFactory::createStream($this->createTmpFile()),
                                UPLOAD_ERR_OK,
                                36,
                            ),
                            HelperFactory::createUploadedFile(
                                'psr7-complex-error-file.txt',
                                'text/plain',
                                HelperFactory::createStream($this->createTmpFile()),
                                UPLOAD_ERR_CANT_WRITE,
                                120,
                            ),
                        ],
                    ],
                ),
            ),
        );

        $files = UploadedFile::getInstances(new ComplexUploadedFileModel(), 'file_attribute');

        self::assertCount(
            2,
            $files,
            'Should return an array with two files when mixing successful and error files using PSR-7 with ComplexUploadedFileModel.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[0] ?? null,
            'Should return an instance of UploadedFile for successful file in mixed scenario using PSR-7 with ComplexUploadedFileModel.',
        );
        self::assertSame(
            'psr7-complex-success-file.txt',
            $files[0]->name,
            "Should preserve 'name' for successful file in mixed scenario using PSR-7 with ComplexUploadedFileModel.",
        );
        self::assertNotEmpty(
            $files[0]->tempName,
            "Should have a 'tempName' for successful file in mixed scenario using PSR-7 with ComplexUploadedFileModel.",
        );
        self::assertSame(
            UPLOAD_ERR_OK,
            $files[0]->error,
            "Should have no 'error' for successful file in mixed scenario using PSR-7 with ComplexUploadedFileModel.",
        );
        self::assertSame(
            36,
            $files[0]->size,
            "Should preserve 'size' for successful file in mixed scenario using PSR-7 with ComplexUploadedFileModel.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[1] ?? null,
            'Should return an instance of UploadedFile for error file in mixed scenario using PSR-7 with ComplexUploadedFileModel.',
        );
        self::assertSame(
            'psr7-complex-error-file.txt',
            $files[1]->name,
            "Should preserve 'name' for error file in mixed scenario using PSR-7 with ComplexUploadedFileModel.",
        );
        self::assertSame(
            '',
            $files[1]->tempName,
            "Should have empty 'tempName' for error file in mixed scenario using PSR-7 with ComplexUploadedFileModel.",
        );
        self::assertSame(
            UPLOAD_ERR_CANT_WRITE,
            $files[1]->error,
            "Should preserve 'error' code for error file in mixed scenario using PSR-7 with ComplexUploadedFileModel.",
        );
        self::assertSame(
            120,
            $files[1]->size,
            "Should preserve 'size' for error file in mixed scenario using PSR-7 with ComplexUploadedFileModel.",
        );
    }

    public function testGetInstancesWithModelAndArrayAttributeReturnsArrayForArrayIndexedUpload(): void
    {
        $this->attachUploadedFiles(
            [
                'UploadedFileModel[files][0]' => [
                    'name' => 'array-indexed-1.txt',
                    'type' => 'text/plain',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 180,
                ],
                'UploadedFileModel[files][1]' => [
                    'name' => 'array-indexed-2.txt',
                    'type' => 'text/plain',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 220,
                ],
            ],
        );

        $files = UploadedFile::getInstances(new UploadedFileModel(), 'files');

        self::assertCount(
            2,
            $files,
            'Should return an array with two files for array-indexed attribute upload.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[0] ?? null,
            'Should return an instance of UploadedFile for first file in array-indexed upload.',
        );
        self::assertSame(
            'array-indexed-1.txt',
            $files[0]->name,
            'Should preserve \'name\' from the upload for first file in array-indexed upload.',
        );
        self::assertSame(
            180,
            $files[0]->size,
            'Should preserve \'size\' from the upload for first file in array-indexed upload.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[1] ?? null,
            'Should return an instance of UploadedFile for second file in array-indexed upload.',
        );
        self::assertSame(
            'array-indexed-2.txt',
            $files[1]->name,
            'Should preserve \'name\' from the upload for second file in array-indexed upload.',
        );
        self::assertSame(
            220,
            $files[1]->size,
            'Should preserve \'size\' from the upload for second file in array-indexed upload.',
        );
    }

    public function testGetInstancesWithModelAndAttributeHandlesComplexModelNameArray(): void
    {
        $this->attachUploadedFiles(
            [
                'Complex_Model-Name[file_attribute][0]' => [
                    'name' => 'complex-array-1.txt',
                    'type' => 'text/plain',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 300,
                ],
                'Complex_Model-Name[file_attribute][1]' => [
                    'name' => 'complex-array-2.txt',
                    'type' => 'text/plain',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 350,
                ],
            ],
        );

        $files = UploadedFile::getInstances(new ComplexUploadedFileModel(), 'file_attribute');

        self::assertCount(
            2,
            $files,
            'Should return an array with two files for complex model name with array upload.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[0] ?? null,
            'Should return an instance of UploadedFile for first file in complex model array upload.',
        );
        self::assertSame(
            'complex-array-1.txt',
            $files[0]->name,
            'Should preserve \'name\' from the upload for first file in complex model array upload.',
        );
        self::assertSame(
            300,
            $files[0]->size,
            'Should preserve \'size\' from the upload for first file in complex model array upload.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[1] ?? null,
            'Should return an instance of UploadedFile for second file in complex model array upload.',
        );
        self::assertSame(
            'complex-array-2.txt',
            $files[1]->name,
            'Should preserve \'name\' from the upload for second file in complex model array upload.',
        );
        self::assertSame(
            350,
            $files[1]->size,
            'Should preserve \'size\' from the upload for second file in complex model array upload.',
        );
    }

    public function testGetInstancesWithModelAndAttributeHandlesErrorFilesArray(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')
                ->withUploadedFiles(
                    [
                        'UploadedFileModel[file]' => [
                            HelperFactory::createUploadedFile(
                                'error-array-1.txt',
                                'text/plain',
                                HelperFactory::createStream($this->createTmpFile()),
                                UPLOAD_ERR_CANT_WRITE,
                                75,
                            ),
                            HelperFactory::createUploadedFile(
                                'error-array-2.txt',
                                'text/plain',
                                HelperFactory::createStream($this->createTmpFile()),
                                UPLOAD_ERR_CANT_WRITE,
                                85,
                            ),
                        ],
                    ],
                ),
            ),
        );

        $files = UploadedFile::getInstances(new UploadedFileModel(), 'file');

        self::assertCount(
            2,
            $files,
            'Should return an array with two files even when there are upload errors.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[0] ?? null,
            'Should return an instance of UploadedFile for first file even when there is an upload error.',
        );
        self::assertSame(
            'error-array-1.txt',
            $files[0]->name,
            "Should preserve the original file 'name' for first file even when there is an upload error.",
        );
        self::assertSame(
            '',
            $files[0]->tempName,
            "Should have an empty 'tempName' for first file when there is an upload error.",
        );
        self::assertSame(
            UPLOAD_ERR_CANT_WRITE,
            $files[0]->error,
            "Should preserve the upload 'error' code for first file from PSR-7 UploadedFile.",
        );
        self::assertSame(
            75,
            $files[0]->size,
            "Should preserve the original file 'size' for first file even when there is an upload error.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[1] ?? null,
            'Should return an instance of UploadedFile for second file even when there is an upload error.',
        );
        self::assertSame(
            'error-array-2.txt',
            $files[1]->name,
            "Should preserve the original file 'name' for second file even when there is an upload error.",
        );
        self::assertSame(
            '',
            $files[1]->tempName,
            "Should have an empty 'tempName' for second file when there is an upload error.",
        );
        self::assertSame(
            UPLOAD_ERR_CANT_WRITE,
            $files[1]->error,
            "Should preserve the upload 'error' code for second file from PSR-7 UploadedFile.",
        );
        self::assertSame(
            85,
            $files[1]->size,
            "Should preserve the original file 'size' for second file even when there is an upload error.",
        );
    }

    public function testGetInstancesWithModelAndAttributeHandlesMixedSuccessAndErrorFiles(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')
                ->withUploadedFiles(
                    [
                        'UploadedFileModel[file]' => [
                            HelperFactory::createUploadedFile(
                                'success-file.txt',
                                'text/plain',
                                HelperFactory::createStream($this->createTmpFile()),
                                UPLOAD_ERR_OK,
                                20,
                            ),
                            HelperFactory::createUploadedFile(
                                'error-file.txt',
                                'text/plain',
                                HelperFactory::createStream($this->createTmpFile()),
                                UPLOAD_ERR_CANT_WRITE,
                                100,
                            ),
                        ],
                    ],
                ),
            ),
        );

        $files = UploadedFile::getInstances(new UploadedFileModel(), 'file');

        self::assertCount(
            2,
            $files,
            'Should return an array with two files when mixing successful and error files.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[0] ?? null,
            'Should return an instance of UploadedFile for successful file in mixed scenario.',
        );
        self::assertSame(
            'success-file.txt',
            $files[0]->name,
            "Should preserve 'name' for successful file in mixed scenario.",
        );
        self::assertNotEmpty(
            $files[0]->tempName,
            "Should have a 'tempName' for successful file in mixed scenario.",
        );
        self::assertSame(
            UPLOAD_ERR_OK,
            $files[0]->error,
            "Should have no 'error' for successful file in mixed scenario.",
        );
        self::assertSame(
            20,
            $files[0]->size,
            "Should preserve 'size' for successful file in mixed scenario.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[1] ?? null,
            'Should return an instance of UploadedFile for error file in mixed scenario.',
        );
        self::assertSame(
            'error-file.txt',
            $files[1]->name,
            "Should preserve 'name' for error file in mixed scenario.",
        );
        self::assertSame(
            '',
            $files[1]->tempName,
            "Should have empty 'tempName' for error file in mixed scenario.",
        );
        self::assertSame(
            UPLOAD_ERR_CANT_WRITE,
            $files[1]->error,
            "Should preserve 'error' code for error file in mixed scenario.",
        );
        self::assertSame(
            100,
            $files[1]->size,
            "Should preserve 'size' for error file in mixed scenario.",
        );
    }

    public function testGetInstancesWithModelAndAttributeReturnsArrayForPsr7MultipleFiles(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')
                ->withUploadedFiles(
                    [
                        'UploadedFileModel[file]' => [
                            HelperFactory::createUploadedFile(
                                'psr7-array-1.txt',
                                'text/plain',
                                HelperFactory::createStream($this->createTmpFile()),
                                UPLOAD_ERR_OK,
                                28,
                            ),
                            HelperFactory::createUploadedFile(
                                'psr7-array-2.txt',
                                'text/plain',
                                HelperFactory::createStream($this->createTmpFile()),
                                UPLOAD_ERR_OK,
                                28,
                            ),
                        ],
                    ],
                ),
            ),
        );

        $files = UploadedFile::getInstances(new UploadedFileModel(), 'file');

        self::assertCount(
            2,
            $files,
            'Should return an array with two files when using PSR-7 with multiple files and model attribute.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[0] ?? null,
            'Should return an instance of UploadedFile for first PSR-7 file with model and attribute.',
        );
        self::assertSame(
            'psr7-array-1.txt',
            $files[0]->name,
            "Should preserve 'name' from first PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertSame(
            'text/plain',
            $files[0]->type,
            "Should preserve 'type' from first PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertSame(
            UPLOAD_ERR_OK,
            $files[0]->error,
            "Should preserve 'error' from first PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertSame(
            28,
            $files[0]->size,
            "Should preserve 'size' from first PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[1] ?? null,
            'Should return an instance of UploadedFile for second PSR-7 file with model and attribute.',
        );
        self::assertSame(
            'psr7-array-2.txt',
            $files[1]->name,
            "Should preserve 'name' from second PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertSame(
            'text/plain',
            $files[1]->type,
            "Should preserve 'type' from second PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertSame(
            UPLOAD_ERR_OK,
            $files[1]->error,
            "Should preserve 'error' from second PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertSame(
            28,
            $files[1]->size,
            "Should preserve 'size' from second PSR-7 UploadedFile when using model and attribute.",
        );
    }

    public function testGetInstancesWithModelAndAttributeReturnsArrayForSingleFileUpload(): void
    {
        $tmpNames = $this->attachUploadedFiles(
            [
                'UploadedFileModel[file]' => [
                    'name' => 'single-file.txt',
                    'type' => 'text/plain',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 128,
                ],
            ],
        );

        $files = UploadedFile::getInstances(new UploadedFileModel(), 'file');

        self::assertCount(
            1,
            $files,
            'Should return an array with one file for single file upload.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[0] ?? null,
            'Should return an instance of UploadedFile for single file upload.',
        );
        self::assertSame(
            'single-file.txt',
            $files[0]->name,
            'Should preserve \'name\' from the upload for single file upload.',
        );
        self::assertSame(
            'text/plain',
            $files[0]->type,
            'Should preserve \'type\' from the upload for single file upload.',
        );
        self::assertSame(
            $tmpNames['UploadedFileModel[file]'] ?? null,
            $files[0]->tempName,
            'Should expose the temporary file of the upload for single file upload.',
        );
        self::assertSame(
            UPLOAD_ERR_OK,
            $files[0]->error,
            'Should preserve \'error\' from the upload for single file upload.',
        );
        self::assertSame(
            128,
            $files[0]->size,
            'Should preserve \'size\' from the upload for single file upload.',
        );
    }

    public function testGetInstancesWithModelAndAttributeReturnsEmptyArrayWhenNoFilesUploaded(): void
    {
        $this->attachUploadedFiles([]);

        $files = UploadedFile::getInstances(new UploadedFileModel(), 'file');

        self::assertEmpty(
            $files,
            'Should return an empty array when no files are uploaded for the specified model attribute.',
        );
    }

    public function testGetInstancesWithModelAndTabularAttributeReturnsArrayForTabularUpload(): void
    {
        $this->attachUploadedFiles(
            [
                'UploadedFileModel[1][file]' => [
                    'name' => 'tabular-array-1.txt',
                    'type' => 'application/json',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 400,
                ],
                'UploadedFileModel[2][file]' => [
                    'name' => 'tabular-array-2.txt',
                    'type' => 'application/json',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 450,
                ],
            ],
        );

        $files = UploadedFile::getInstances(new UploadedFileModel(), '[1]file');

        self::assertCount(
            1,
            $files,
            'Should return an array with one file for specific tabular index.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $files[0] ?? null,
            'Should return an instance of UploadedFile for tabular-style attribute upload.',
        );
        self::assertSame(
            'tabular-array-1.txt',
            $files[0]->name,
            'Should preserve \'name\' from the upload for tabular-style attribute upload.',
        );
        self::assertSame(
            'application/json',
            $files[0]->type,
            'Should preserve \'type\' from the upload for tabular-style attribute upload.',
        );
        self::assertSame(
            400,
            $files[0]->size,
            'Should preserve \'size\' from the upload for tabular-style attribute upload.',
        );
    }

    public function testGetInstanceWithComplexUploadedFileModelAndPsr7Adapter(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')
                ->withUploadedFiles(
                    [
                        'Complex_Model-Name[file_attribute]' => HelperFactory::createUploadedFile(
                            'psr7-complex-model-test.txt',
                            'text/plain',
                            HelperFactory::createStream($this->createTmpFile()),
                            UPLOAD_ERR_OK,
                            30,
                        ),
                    ],
                ),
            ),
        );

        $uploadedFile = UploadedFile::getInstance(new ComplexUploadedFileModel(), 'file_attribute');

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFile,
            'Should return an instance of UploadedFile when using PSR-7 with ComplexUploadedFileModel.',
        );
        self::assertSame(
            'psr7-complex-model-test.txt',
            $uploadedFile->name,
            "Should preserve 'name' from PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertSame(
            'text/plain',
            $uploadedFile->type,
            "Should preserve 'type' from PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertSame(
            UPLOAD_ERR_OK,
            $uploadedFile->error,
            "Should preserve 'error' from PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertSame(
            30,
            $uploadedFile->size,
            "Should preserve 'size' from PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertNotEmpty(
            $uploadedFile->tempName,
            "Should have a valid 'tempName' from PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
    }

    public function testGetInstanceWithComplexUploadedFileModelAndPsr7AdapterWithError(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')
                ->withUploadedFiles(
                    [
                        'Complex_Model-Name[file_attribute]' => HelperFactory::createUploadedFile(
                            'psr7-complex-error-test.txt',
                            'text/plain',
                            HelperFactory::createStream($this->createTmpFile()),
                            UPLOAD_ERR_CANT_WRITE,
                            75,
                        ),
                    ],
                ),
            ),
        );

        $uploadedFile = UploadedFile::getInstance(new ComplexUploadedFileModel(), 'file_attribute');

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFile,
            'Should return an instance of UploadedFile even when there is an upload error using PSR-7 with ComplexUploadedFileModel.',
        );
        self::assertSame(
            'psr7-complex-error-test.txt',
            $uploadedFile->name,
            "Should preserve the original file 'name' even when there is an upload error using PSR-7 with ComplexUploadedFileModel.",
        );
        self::assertSame(
            'text/plain',
            $uploadedFile->type,
            "Should preserve the original file 'type' even when there is an upload error using PSR-7 with ComplexUploadedFileModel.",
        );
        self::assertSame(
            '',
            $uploadedFile->tempName,
            "Should have an empty 'tempName' when there is an upload error using PSR-7 with ComplexUploadedFileModel.",
        );
        self::assertSame(
            UPLOAD_ERR_CANT_WRITE,
            $uploadedFile->error,
            "Should preserve the upload 'error' code from PSR-7 UploadedFile when using ComplexUploadedFileModel.",
        );
        self::assertSame(
            75,
            $uploadedFile->size,
            "Should preserve the original file 'size' even when there is an upload error using PSR-7 with ComplexUploadedFileModel.",
        );
    }

    public function testGetInstanceWithModelAndArrayAttributeReturnsUploadedFile(): void
    {
        $this->attachUploadedFiles(
            [
                'UploadedFileModel[files][0]' => [
                    'name' => 'array-test.txt',
                    'type' => 'text/plain',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 150,
                ],
            ],
        );

        $uploadedFile = UploadedFile::getInstance(new UploadedFileModel(), 'files[0]');

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFile,
            'Should return an instance of UploadedFile when using array-indexed attribute.',
        );
        self::assertSame(
            'array-test.txt',
            $uploadedFile->name,
            'Should preserve \'name\' from the upload when using array-indexed attribute.',
        );
        self::assertSame(
            150,
            $uploadedFile->size,
            'Should preserve \'size\' from the upload when using array-indexed attribute.',
        );
    }

    public function testGetInstanceWithModelAndAttributeHandlesComplexModelName(): void
    {
        $this->attachUploadedFiles(
            [
                'Complex_Model-Name[file_attribute]' => [
                    'name' => 'complex-name-test.txt',
                    'type' => 'text/plain',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 250,
                ],
            ],
        );

        $uploadedFile = UploadedFile::getInstance(new ComplexUploadedFileModel(), 'file_attribute');

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFile,
            'Should return an instance of UploadedFile when using complex model name.',
        );
        self::assertSame(
            'complex-name-test.txt',
            $uploadedFile->name,
            'Should preserve \'name\' from the upload when using complex model name.',
        );
        self::assertSame(
            250,
            $uploadedFile->size,
            'Should preserve \'size\' from the upload when using complex model name.',
        );
    }

    public function testGetInstanceWithModelAndAttributeHandlesErrorFiles(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')
                ->withUploadedFiles(
                    [
                        'UploadedFileModel[file]' => HelperFactory::createUploadedFile(
                            'error-model-test.txt',
                            'text/plain',
                            HelperFactory::createStream($this->createTmpFile()),
                            UPLOAD_ERR_CANT_WRITE,
                            50,
                        ),
                    ],
                ),
            ),
        );

        $uploadedFile = UploadedFile::getInstance(new UploadedFileModel(), 'file');

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFile,
            'Should return an instance of UploadedFile even when there is an upload error using model and attribute.',
        );
        self::assertSame(
            'error-model-test.txt',
            $uploadedFile->name,
            "Should preserve the original file 'name' even when there is an upload error using model and attribute.",
        );
        self::assertSame(
            '',
            $uploadedFile->tempName,
            "Should have an empty 'tempName' when there is an upload error using model and attribute.",
        );
        self::assertSame(
            UPLOAD_ERR_CANT_WRITE,
            $uploadedFile->error,
            "Should preserve the upload 'error' code from PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertSame(
            50,
            $uploadedFile->size,
            "Should preserve the original file 'size' even when there is an upload error using model and attribute.",
        );
    }

    public function testGetInstanceWithModelAndAttributeReturnsNullWhenNoFileUploaded(): void
    {
        $this->attachUploadedFiles([]);

        $uploadedFile = UploadedFile::getInstance(new UploadedFileModel(), 'file');

        self::assertNull(
            $uploadedFile,
            'Should return null when no file was uploaded for the specified model attribute.',
        );
    }

    public function testGetInstanceWithModelAndAttributeReturnsUploadedFileForPsr7Files(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')
                ->withUploadedFiles(
                    [
                        'UploadedFileModel[file]' => HelperFactory::createUploadedFile(
                            'psr7-model-test.txt',
                            'text/plain',
                            HelperFactory::createStream($this->createTmpFile()),
                            UPLOAD_ERR_OK,
                            24,
                        ),
                    ],
                ),
            ),
        );

        $retrievedFile = UploadedFile::getInstance(new UploadedFileModel(), 'file');

        self::assertInstanceOf(
            UploadedFile::class,
            $retrievedFile,
            'Should return an instance of UploadedFile when using PSR-7 with model and attribute.',
        );
        self::assertSame(
            'psr7-model-test.txt',
            $retrievedFile->name,
            "Should preserve 'name' from PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertSame(
            'text/plain',
            $retrievedFile->type,
            "Should preserve 'type' from PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertSame(
            UPLOAD_ERR_OK,
            $retrievedFile->error,
            "Should preserve 'error' from PSR-7 UploadedFile when using model and attribute.",
        );
        self::assertSame(
            24,
            $retrievedFile->size,
            "Should preserve 'size' from PSR-7 UploadedFile when using model and attribute.",
        );
    }

    public function testGetInstanceWithModelAndTabularAttributeReturnsUploadedFile(): void
    {
        $this->attachUploadedFiles(
            [
                'UploadedFileModel[1][file]' => [
                    'name' => 'tabular-test.txt',
                    'type' => 'application/json',
                    'error' => UPLOAD_ERR_OK,
                    'size' => 300,
                ],
            ],
        );

        $uploadedFile = UploadedFile::getInstance(new UploadedFileModel(), '[1]file');

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadedFile,
            'Should return an instance of UploadedFile when using tabular-style attribute.',
        );
        self::assertSame(
            'tabular-test.txt',
            $uploadedFile->name,
            'Should preserve \'name\' from the upload when using tabular-style attribute.',
        );
        self::assertSame(
            'application/json',
            $uploadedFile->type,
            'Should preserve \'type\' from the upload when using tabular-style attribute.',
        );
        self::assertSame(
            300,
            $uploadedFile->size,
            'Should preserve \'size\' from the upload when using tabular-style attribute.',
        );
    }

    public function testResetMethodShouldCloseDetachedResources(): void
    {
        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/post')
                ->withUploadedFiles(
                    [
                        'reset-test' => HelperFactory::createUploadedFile(
                            'reset-test.txt',
                            'text/plain',
                            HelperFactory::createStream($this->createTmpFile()),
                            UPLOAD_ERR_OK,
                            32,
                        ),
                    ],
                ),
            ),
        );

        $uploadedFile = UploadedFile::getInstanceByName('reset-test');

        self::assertNotNull(
            $uploadedFile,
            'Should retrieve uploaded file for reset test.',
        );

        $resourcesBeforeReset = [];

        foreach (UploadedFile::$_files as $fileData) {
            if (isset($fileData['tempResource']) && is_resource($fileData['tempResource'])) {
                $resourcesBeforeReset[] = $fileData['tempResource'];
            }
        }

        self::assertNotEmpty(
            $resourcesBeforeReset,
            'Should have detached resources before reset.',
        );

        UploadedFile::reset();

        $stillOpenAfterReset = 0;

        foreach ($resourcesBeforeReset as $resource) {
            if (is_resource($resource)) {
                $stillOpenAfterReset++;
            }
        }

        self::assertSame(
            0,
            $stillOpenAfterReset,
            "All resources should be closed after 'reset()' method.",
        );
    }

    public function testResetShouldClearLegacyYiiUploadedFileCache(): void
    {
        $_FILES = [
            'avatar' => [
                'name' => 'alice-secret.txt',
                'type' => 'text/plain',
                'tmp_name' => '/tmp/php-avatar',
                'error' => UPLOAD_ERR_OK,
                'size' => 16,
            ],
        ];

        self::assertInstanceOf(
            \yii\web\UploadedFile::class,
            \yii\web\UploadedFile::getInstanceByName('avatar'),
            'Precondition failed: legacy Yii cache should contain an uploaded file before reset.',
        );

        $_FILES = [];

        UploadedFile::reset();

        self::assertNull(
            \yii\web\UploadedFile::getInstanceByName('avatar'),
            "Legacy Yii cache should be cleared when bridge 'UploadedFile::reset()' is called.",
        );
    }

    public function testReturnUploadedFileInstanceWhenMultipleFilesAreUploadedViaPsr7(): void
    {
        $adapter = new ServerRequestAdapter(
            HelperFactory::createRequest('POST', 'http://example.com')
            ->withUploadedFiles(
                [
                    'files' => [
                        HelperFactory::createUploadedFile(
                            'file1.txt',
                            'text/plain',
                            HelperFactory::createStream($this->createTmpFile()),
                            UPLOAD_ERR_OK,
                            8,
                        ),
                        HelperFactory::createUploadedFile(
                            'file2.txt',
                            'text/plain',
                            HelperFactory::createStream($this->createTmpFile()),
                            UPLOAD_ERR_OK,
                            8,
                        ),
                    ],
                ],
            ),
        );

        UploadedFile::setPsr7Adapter($adapter);

        $allFiles = UploadedFile::getInstancesByName('files');

        self::assertCount(
            2,
            $allFiles,
            'Should return both files when querying by base name.',
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $allFiles[0] ?? null,
            'Should return an instance of UploadedFile when a single file is uploaded.',
        );
        self::assertSame(
            'file1.txt',
            $allFiles[0]->name,
            "Should preserve 'name' from PSR-7 UploadedFile.",
        );
        self::assertInstanceOf(
            UploadedFile::class,
            $allFiles[1] ?? null,
            'Should return an instance of UploadedFile when a single file is uploaded.',
        );
        self::assertSame(
            'file2.txt',
            $allFiles[1]->name,
            "Should preserve 'name' from PSR-7 UploadedFile.",
        );

        $filesWithBrackets = UploadedFile::getInstancesByName('files[]');

        self::assertCount(
            2,
            $filesWithBrackets,
            "Should handle trailing '[]' notation.",
        );

        $uploadFile1 = UploadedFile::getInstanceByName('files[0]');

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadFile1,
            'Should return an instance of UploadedFile when a single file is uploaded.',
        );
        self::assertSame(
            'file1.txt',
            $uploadFile1->name,
            "Should preserve 'name' from PSR-7 UploadedFile.",
        );

        $uploadFile2 = UploadedFile::getInstanceByName('files[1]');

        self::assertInstanceOf(
            UploadedFile::class,
            $uploadFile2,
            'Should return an instance of UploadedFile when a single file is uploaded.',
        );
        self::assertSame(
            'file2.txt',
            $uploadFile2->name,
            "Should preserve 'name' from PSR-7 UploadedFile.",
        );
        self::assertNotSame(
            $uploadFile1,
            $uploadFile2,
            'Should return different instances for different files.',
        );
    }

    /**
     * @param Closure(): mixed $lookup
     */
    #[DataProviderExternal(UploadedFileProvider::class, 'lookups')]
    public function testThrowInvalidConfigExceptionWhenRequestIsNotAttached(Closure $lookup): void
    {
        $_FILES = [
            'avatar' => [
                'name' => 'classic.txt',
                'type' => 'text/plain',
                'tmp_name' => '/tmp/php-classic',
                'error' => UPLOAD_ERR_OK,
                'size' => 16,
            ],
        ];

        UploadedFile::reset();

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage(Message::PSR7_REQUEST_ADAPTER_NOT_SET->getMessage());

        $lookup();
    }

    public function testUploadWithFullPathSavesItsContent(): void
    {
        $source = $this->createTempFileWithContent('payload');
        $destination = "{$source}.saved";

        $creator = new UploadedFileCreator(
            HelperFactory::createUploadedFileFactory(),
            HelperFactory::createStreamFactory(),
        );

        UploadedFile::setPsr7Adapter(
            new ServerRequestAdapter(
                HelperFactory::createRequest('POST', 'site/upload')->withUploadedFiles(
                    $creator->createFromGlobals(
                        [
                            'upload' => [
                                'name' => 'first.txt',
                                'type' => 'text/plain',
                                'tmp_name' => $source,
                                'error' => UPLOAD_ERR_OK,
                                'size' => 7,
                                'full_path' => 'folder/first.txt',
                            ],
                        ],
                    ),
                ),
            ),
        );

        $file = UploadedFile::getInstanceByName('upload');

        self::assertInstanceOf(
            UploadedFile::class,
            $file,
            'Native upload must convert to a Yii uploaded file.',
        );
        self::assertSame(
            'folder/first.txt',
            $file->fullPath,
            'Upload full path must be preserved.',
        );

        try {
            self::assertTrue(
                $file->saveAs($destination, false),
                'Upload resource must save successfully.',
            );
            self::assertSame(
                'payload',
                file_get_contents($destination),
                'Saved file must contain the upload payload.',
            );
        } finally {
            if (is_file($destination)) {
                unlink($destination);
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        UploadedFile::reset();
    }
}
