<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\exception;

use Psr\Container\NotFoundExceptionInterface;
use Throwable;
use yii\di\NotInstantiableException;

/**
 * Thrown when the container has no entry for the requested ID and cannot create a class of that name.
 */
final class EntryNotFoundException extends NotInstantiableException implements NotFoundExceptionInterface
{
    /**
     * Reports an unresolved container entry and preserves the underlying error, if any.
     *
     * @param string         $id       Requested entry ID.
     * @param string         $message  Reason the ID cannot be resolved.
     * @param Throwable|null $previous Error raised while looking for the class.
     */
    public function __construct(public readonly string $id, string $message, ?Throwable $previous = null)
    {
        parent::__construct($id, $message, 0, $previous);
    }
}
