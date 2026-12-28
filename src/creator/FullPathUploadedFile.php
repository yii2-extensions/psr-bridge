<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\creator;

use Psr\Http\Message\{StreamInterface, UploadedFileInterface};

/**
 * Carries the `full_path` PHP reports for an upload together with its PSR-7 uploaded file.
 *
 * PSR-7 has no accessor for the path a browser submits for a file, for example for each file of a directory upload.
 * {@see UploadedFileCreator} wraps the file its factory creates in this class when the file specification has a
 * `full_path`, and the bridge copies it to `yii\web\UploadedFile::$fullPath`. Every PSR-7 method delegates to the
 * wrapped file.
 */
final class FullPathUploadedFile implements UploadedFileInterface
{
    /**
     * Wraps an uploaded file and preserves the path reported by PHP.
     *
     * @param UploadedFileInterface $file     Uploaded file to delegate to.
     * @param string                $fullPath Path submitted by the browser, as PHP reports it in `full_path`.
     */
    public function __construct(
        private readonly UploadedFileInterface $file,
        private readonly string $fullPath,
    ) {
    }

    /**
     * Returns the client-provided filename of the wrapped upload.
     */
    public function getClientFilename(): ?string
    {
        return $this->file->getClientFilename();
    }

    /**
     * Returns the client-provided media type of the wrapped upload.
     */
    public function getClientMediaType(): ?string
    {
        return $this->file->getClientMediaType();
    }

    /**
     * Returns the PHP upload error code of the wrapped file.
     */
    public function getError(): int
    {
        return $this->file->getError();
    }

    /**
     * Returns the path submitted by the browser, as PHP reports it in `full_path`.
     */
    public function getFullPath(): string
    {
        return $this->fullPath;
    }

    /**
     * Returns the size of the wrapped file in bytes, or `null` if unknown.
     */
    public function getSize(): ?int
    {
        return $this->file->getSize();
    }

    /**
     * Returns the stream of the wrapped file.
     */
    public function getStream(): StreamInterface
    {
        return $this->file->getStream();
    }

    /**
     * Moves the wrapped file to the target path.
     */
    public function moveTo(string $targetPath): void
    {
        $this->file->moveTo($targetPath);
    }
}
