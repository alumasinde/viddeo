<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

final class TooManyRequestsException extends HttpException
{
    public function __construct(int $retryAfter, string $message = '')
    {
        parent::__construct(429, $message, ['Retry-After' => (string) $retryAfter], 'rate_limited');
    }
}
