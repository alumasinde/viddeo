<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

final class ValidationException extends HttpException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(private array $errors, string $message = '')
    {
        parent::__construct(422, $message !== '' ? $message : (string) (array_values($errors)[0][0] ?? 'The given data was invalid.'), [], 'validation_failed');
    }

    /** @return array<string, list<string>> */
    public function errors(): array
    {
        return $this->errors;
    }

    public static function withMessage(string $field, string $message): self
    {
        return new self([$field => [$message]]);
    }
}
