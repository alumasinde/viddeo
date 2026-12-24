<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use RuntimeException;

class HttpException extends RuntimeException
{
    /** @param array<string, string> $headers */
    public function __construct(
        private int $status,
        string $message = '',
        private array $headers = [],
        private string $errorCode = 'http_error',
    ) {
        parent::__construct($message !== '' ? $message : self::defaultMessage($status), $status);
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public static function defaultMessage(int $status): string
    {
        return match ($status) {
            400 => 'Bad request.',
            401 => 'Authentication required.',
            403 => 'You do not have permission to perform this action.',
            404 => 'The requested resource was not found.',
            405 => 'Method not allowed.',
            409 => 'The resource was modified by someone else.',
            413 => 'The upload is too large.',
            419 => 'Your session has expired. Please refresh the page.',
            422 => 'The given data was invalid.',
            429 => 'Too many requests. Please slow down.',
            default => 'Something went wrong.',
        };
    }
}
