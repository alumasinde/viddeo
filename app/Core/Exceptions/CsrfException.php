<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

final class CsrfException extends HttpException
{
    public function __construct(string $message = '')
    {
        parent::__construct(419, $message, [], 'csrf_mismatch');
    }
}
