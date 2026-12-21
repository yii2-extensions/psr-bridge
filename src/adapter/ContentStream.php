<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\adapter;

use Psr\Http\Message\StreamInterface;
use RuntimeException;
use yii2\extensions\psrbridge\exception\Message;

use function strlen;
use function substr;
use function substr_replace;

use const SEEK_CUR;
use const SEEK_END;
use const SEEK_SET;

/**
 * PSR-7 stream that keeps its contents in a PHP `string`.
 *
 * Carries response content that Yii already holds as a `string`, without copying it into a `php://temp` resource. The
 * stream is readable, writable and seekable until {@see close()} or {@see detach()}; it has no underlying resource and
 * reports no metadata.
 */
final class ContentStream implements StreamInterface
{
    /**
     * Stream contents, or `null` after {@see close()} or {@see detach()}.
     */
    private string|null $content;
    /**
     * Current read and write position, in bytes.
     */
    private int $position = 0;

    /**
     * Creates a new instance of the {@see ContentStream} class.
     *
     * @param string $content Initial contents.
     */
    public function __construct(string $content = '')
    {
        $this->content = $content;
    }

    /**
     * Returns the whole contents and moves the position to the end, or an empty `string` when closed or detached.
     *
     * @return string Stream contents.
     */
    public function __toString(): string
    {
        if ($this->content === null) {
            return '';
        }

        $this->position = strlen($this->content);

        return $this->content;
    }

    /**
     * Releases the contents; later reads, writes and seeks throw.
     */
    public function close(): void
    {
        $this->content = null;
    }

    /**
     * Releases the contents; later reads, writes and seeks throw.
     *
     * @return resource|null Always `null`; the stream has no underlying resource.
     */
    public function detach()
    {
        $this->content = null;

        return null;
    }

    /**
     * Indicates whether the position reached the end of the contents.
     *
     * @return bool `true` at the end of the contents, or when closed or detached.
     */
    public function eof(): bool
    {
        return $this->content === null || $this->position >= strlen($this->content);
    }

    /**
     * Returns the bytes from the current position to the end and moves the position there.
     *
     * @throws RuntimeException when the stream is closed or detached.
     *
     * @return string Remaining contents.
     */
    public function getContents(): string
    {
        $contents = substr($this->content(), $this->position);

        $this->position += strlen($contents);

        return $contents;
    }

    /**
     * Reports no metadata, because the stream has no underlying resource.
     *
     * @param string|null $key Metadata key, or `null` for the whole metadata array.
     *
     * @return mixed Empty array when `$key` is `null`; `null` otherwise.
     */
    public function getMetadata(string|null $key = null): mixed
    {
        return $key === null ? [] : null;
    }

    /**
     * Returns the size of the contents.
     *
     * @return int|null Size in bytes, or `null` when closed or detached.
     */
    public function getSize(): int|null
    {
        return $this->content === null ? null : strlen($this->content);
    }

    /**
     * Indicates whether the stream can be read.
     *
     * @return bool `false` when closed or detached.
     */
    public function isReadable(): bool
    {
        return $this->content !== null;
    }

    /**
     * Indicates whether the stream can be repositioned.
     *
     * @return bool `false` when closed or detached.
     */
    public function isSeekable(): bool
    {
        return $this->content !== null;
    }

    /**
     * Indicates whether the stream can be written.
     *
     * @return bool `false` when closed or detached.
     */
    public function isWritable(): bool
    {
        return $this->content !== null;
    }

    /**
     * Reads up to `$length` bytes from the current position and advances it.
     *
     * @param int $length Maximum number of bytes to read.
     *
     * @throws RuntimeException when `$length` is negative or the stream is closed or detached.
     *
     * @return string Bytes read, or an empty `string` at the end of the contents.
     */
    public function read(int $length): string
    {
        if ($length < 0) {
            throw new RuntimeException(
                Message::RANGE_STREAM_READ_LENGTH_INVALID->getMessage(),
            );
        }

        $chunk = substr($this->content(), $this->position, $length);

        $this->position += strlen($chunk);

        return $chunk;
    }

    /**
     * Moves the position to the beginning of the contents.
     *
     * @throws RuntimeException when the stream is closed or detached.
     */
    public function rewind(): void
    {
        $this->seek(0);
    }

    /**
     * Moves the position to an offset within the contents.
     *
     * @param int $offset Byte offset, interpreted according to `$whence`.
     * @param int $whence One of `SEEK_SET` (absolute), `SEEK_CUR` (relative to current), `SEEK_END` (relative to end).
     *
     * @throws RuntimeException when the mode is invalid, the target lies outside the contents, or the stream is closed
     * or detached.
     */
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $size = strlen($this->content());

        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $size + $offset,
            default => throw new RuntimeException(
                Message::RANGE_STREAM_SEEK_MODE_INVALID->getMessage(),
            ),
        };

        if ($target < 0 || $target > $size) {
            throw new RuntimeException(
                Message::CONTENT_STREAM_SEEK_POSITION_INVALID->getMessage(),
            );
        }

        $this->position = $target;
    }

    /**
     * Returns the current position.
     *
     * @throws RuntimeException when the stream is closed or detached.
     *
     * @return int Position in bytes from the beginning of the contents.
     */
    public function tell(): int
    {
        $this->content();

        return $this->position;
    }

    /**
     * Writes `$string` at the current position, replacing existing bytes and extending the contents as needed.
     *
     * @param string $string Bytes to write.
     *
     * @throws RuntimeException when the stream is closed or detached.
     *
     * @return int Number of bytes written.
     */
    public function write(string $string): int
    {
        $length = strlen($string);

        if ($this->position === strlen($this->content())) {
            // appending in place avoids copying the accumulated contents on every write.
            $this->content .= $string;
        } else {
            $this->content = substr_replace($this->content(), $string, $this->position, $length);
        }

        $this->position += $length;

        return $length;
    }

    /**
     * Returns the contents, or throws when the stream has been closed or detached.
     *
     * @throws RuntimeException when no contents are available.
     *
     * @return string Stream contents.
     */
    private function content(): string
    {
        if ($this->content === null) {
            throw new RuntimeException(
                Message::RANGE_STREAM_UNAVAILABLE->getMessage(),
            );
        }

        return $this->content;
    }
}
