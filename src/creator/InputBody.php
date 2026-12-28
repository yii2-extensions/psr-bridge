<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\creator;

use Psr\Http\Message\{StreamFactoryInterface, StreamInterface};
use Throwable;
use yii2\extensions\psrbridge\adapter\ContentStream;

use function fopen;

/**
 * Opens `php://input` as a PSR-7 stream the first time the request body is read.
 *
 * A request and the copies its `with*()` methods return share one instance, so they also share one stream and its
 * position, as they would with a stream opened up front.
 *
 * Read the body while the request is being handled: in a worker, `php://input` always belongs to the current request.
 */
final class InputBody
{
    /**
     * Stream opened by {@see open()}, or `null` until the first call.
     */
    private ?StreamInterface $stream = null;

    /**
     * Creates a new instance of the {@see InputBody} class.
     *
     * @param StreamFactoryInterface $streamFactory Factory to create the stream.
     */
    public function __construct(private readonly StreamFactoryInterface $streamFactory)
    {
    }

    /**
     * Returns the stream of the request body, opened in read-only binary mode by the first call.
     *
     * @return StreamInterface Body stream, or an empty stream when `php://input` cannot be opened or wrapped.
     */
    public function open(): StreamInterface
    {
        return $this->stream ??= $this->createStream();
    }

    /**
     * Wraps `php://input` with the configured factory.
     *
     * @return StreamInterface Body stream, or an empty stream when `php://input` cannot be opened or wrapped.
     */
    private function createStream(): StreamInterface
    {
        try {
            $handle = fopen('php://input', 'rb');

            if ($handle !== false) {
                return $this->streamFactory->createStreamFromResource($handle);
            }
        } catch (Throwable) {
            // the request stays usable with an empty body.
        }

        return new ContentStream();
    }
}
