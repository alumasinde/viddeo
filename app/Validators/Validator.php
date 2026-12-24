<?php

declare(strict_types=1);

namespace App\Validators;

use App\Core\Exceptions\ValidationException;

/**
 * Rule-based validator. Rules: required, nullable, string, int, numeric, bool,
 * array, email, min:n, max:n, between:a,b, in:a,b,c, regex:/x/, uuid, hex_color,
 * url, confirmed, same:field.
 */
final class Validator
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, string|list<string>> $rules
     * @param array<string, string> $messages
     * @return array<string, mixed> only the validated keys
     */
    public static function validate(array $data, array $rules, array $messages = []): array
    {
        $errors = [];
        $clean = [];
        foreach ($rules as $field => $fieldRules) {
            $fieldRules = is_string($fieldRules) ? explode('|', $fieldRules) : $fieldRules;
            $present = array_key_exists($field, $data) && $data[$field] !== '' && $data[$field] !== null;
            $value = $data[$field] ?? null;
            $label = str_replace('_', ' ', $field);

            if (!$present) {
                if (in_array('required', $fieldRules, true)) {
                    $errors[$field][] = $messages["{$field}.required"] ?? "The {$label} field is required.";
                } elseif (array_key_exists($field, $data) && in_array('nullable', $fieldRules, true)) {
                    $clean[$field] = null;
                }
                continue;
            }

            foreach ($fieldRules as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $error = self::check($name, $arg, $value, $data, $label);
                if ($error !== null) {
                    $errors[$field][] = $messages["{$field}.{$name}"] ?? $error;
                    break;
                }
            }
            if (!isset($errors[$field])) {
                $clean[$field] = self::cast($fieldRules, $value);
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $clean;
    }

    /** @param array<string, mixed> $data */
    private static function check(string $rule, ?string $arg, mixed $value, array $data, string $label): ?string
    {
        $size = fn ($v) => is_array($v) ? count($v) : (is_numeric($v) && !is_string($v) ? $v : mb_strlen((string) $v));
        return match ($rule) {
            'required', 'nullable' => null,
            'string' => is_string($value) ? null : "The {$label} must be text.",
            'int' => filter_var($value, FILTER_VALIDATE_INT) !== false ? null : "The {$label} must be a whole number.",
            'numeric' => is_numeric($value) ? null : "The {$label} must be a number.",
            'bool' => in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false', 'on'], true) ? null : "The {$label} must be true or false.",
            'array' => is_array($value) ? null : "The {$label} must be a list.",
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false && mb_strlen((string) $value) <= 191 ? null : "The {$label} must be a valid email address.",
            'url' => filter_var($value, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', (string) $value) ? null : "The {$label} must be a valid URL.",
            'uuid' => is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) ? null : "The {$label} is invalid.",
            'hex_color' => is_string($value) && preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value) ? null : "The {$label} must be a hex colour.",
            'slug' => is_string($value) && preg_match('/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/', $value) ? null : "The {$label} may only contain lowercase letters, numbers and dashes.",
            'min' => (is_numeric($value) && !is_string($value) ? $value : (is_numeric($value) && str_contains($arg ?? '', '.') ? (float) $value : $size($value))) >= (float) $arg ? null : "The {$label} must be at least {$arg}" . (is_string($value) && !is_numeric($value) ? ' characters.' : '.'),
            'max' => $size($value) <= (float) $arg ? null : "The {$label} may not be greater than {$arg}" . (is_string($value) ? ' characters.' : '.'),
            'between' => (function () use ($value, $arg, $label) {
                [$a, $b] = array_map('floatval', explode(',', (string) $arg));
                return is_numeric($value) && $value >= $a && $value <= $b ? null : "The {$label} must be between {$a} and {$b}.";
            })(),
            'in' => in_array((string) $value, explode(',', (string) $arg), true) ? null : "The selected {$label} is invalid.",
            'regex' => is_string($value) && preg_match((string) $arg, $value) ? null : "The {$label} format is invalid.",
            'confirmed' => ($data[str_replace(' ', '_', $label) . '_confirmation'] ?? null) === $value ? null : "The {$label} confirmation does not match.",
            'same' => ($data[(string) $arg] ?? null) === $value ? null : "The {$label} must match {$arg}.",
            default => throw new \InvalidArgumentException("Unknown validation rule [{$rule}]."),
        };
    }

    /** @param list<string> $rules */
    private static function cast(array $rules, mixed $value): mixed
    {
        if (in_array('int', $rules, true)) {
            return (int) $value;
        }
        if (in_array('numeric', $rules, true)) {
            return (float) $value;
        }
        if (in_array('bool', $rules, true)) {
            return in_array($value, [true, 1, '1', 'true', 'on'], true);
        }
        if (in_array('string', $rules, true) || in_array('email', $rules, true)) {
            return trim((string) $value);
        }
        return $value;
    }
}
