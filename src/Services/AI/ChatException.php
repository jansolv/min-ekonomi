<?php

declare(strict_types=1);

namespace MinEkonomi\Services\AI;

use RuntimeException;

/**
 * Domänundantag för AI-chatt och familjens AI-baskontext med HTTP-status och felkod.
 */
final class ChatException extends RuntimeException
{
    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly int $httpStatus = 422,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}
