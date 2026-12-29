<?php

declare(strict_types=1);

namespace Bazzastyle\BazzaBot\Exception;

/**
 * Wraps \PDOException. Never include bound parameter values in the message
 * to avoid leaking secrets/PII into logs.
 */
class DatabaseException extends BazzabotException
{
    /**
     * Wraps a PDOException, keeping it as the previous exception and the SQL in the message.
     *
     * Bound parameter values are deliberately never included.
     *
     * @param \PDOException $e The original PDO exception, kept as previous.
     * @param string $sql The failed SQL (without bound values).
     * @return self The wrapping exception.
     */
    public static function fromPdoException(\PDOException $e, string $sql): self
    {
        return new self(
            sprintf('Database query failed (%s): %s', $sql, $e->getMessage()),
            (int) $e->getCode(),
            $e,
        );
    }
}
