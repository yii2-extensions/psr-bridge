<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\tests\provider;

use Closure;
use yii2\extensions\psrbridge\http\UploadedFile;
use yii2\extensions\psrbridge\tests\support\stub\UploadedFileModel;

/**
 * Data provider for {@see \yii2\extensions\psrbridge\tests\http\UploadedFileTest} test cases.
 */
final class UploadedFileProvider
{
    /**
     * @return array<string, array{Closure(): mixed}>
     */
    public static function lookups(): array
    {
        return [
            'getInstance' => [static fn(): mixed => UploadedFile::getInstance(new UploadedFileModel(), 'file')],
            'getInstanceByName' => [static fn(): mixed => UploadedFile::getInstanceByName('avatar')],
            'getInstances' => [static fn(): mixed => UploadedFile::getInstances(new UploadedFileModel(), 'file')],
            'getInstancesByName' => [static fn(): mixed => UploadedFile::getInstancesByName('avatar')],
        ];
    }
}
