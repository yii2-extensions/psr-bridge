<?php

declare(strict_types=1);

namespace yii2\extensions\psrbridge\worker;

use Yii;
use yii\db\Connection;

/**
 * Rolls back the transactions a request left open on persistent database connections.
 *
 * A classic SAPI closes the connection when the request ends, which makes the database roll back. A persistent
 * connection stays open, so the next request would otherwise run inside the previous visitor's transaction.
 */
final class OpenTransactions
{
    /**
     * Log category of the rollback error, kept from the application method that wrote it first.
     */
    private const string LOG_CATEGORY = 'yii2\extensions\psrbridge\http\Application::rollBackOpenTransactions';

    /**
     * Rolls back every transaction left open on the connection, and logs an error when there was one.
     *
     * @param Connection $connection Persistent connection to check.
     * @param int|string $id         Component ID of the connection, named in the log message.
     */
    public static function rollBack(Connection $connection, int|string $id): void
    {
        $transaction = $connection->getTransaction();

        if ($transaction !== null) {
            Yii::error(
                "Rolling back a transaction left open on the persistent component '{$id}'.",
                self::LOG_CATEGORY,
            );

            // a nested transaction only releases its savepoint, so roll back until none is active.
            do {
                $transaction->rollBack();

                $transaction = $connection->getTransaction();
            } while ($transaction !== null);
        }
    }
}
