<?php

declare(strict_types=1);

namespace MinEkonomi\Services\Reports;

use RuntimeException;

/**
 * Typat domänundantag för uppladdning, JSON-import, AI-analys och nedladdning av kvartalsrapporter.
 */
final class ReportIngestionException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 400
    ) {
        parent::__construct($message, $httpStatus);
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
