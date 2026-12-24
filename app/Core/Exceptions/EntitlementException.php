<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/** Thrown when the workspace plan does not allow an action (limit reached, feature not included). */
final class EntitlementException extends HttpException
{
    public function __construct(string $message, private string $feature = '')
    {
        parent::__construct(402, $message, [], 'plan_limit');
    }

    public function feature(): string
    {
        return $this->feature;
    }
}
