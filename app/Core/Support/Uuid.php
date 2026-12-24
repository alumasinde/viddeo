<?php

declare(strict_types=1);

namespace App\Core\Support;

final class Uuid
{
    /** Time-ordered UUID v7 (better index locality than v4). */
    public static function v7(): string
    {
        $ms = (int) floor(microtime(true) * 1000);
        $bytes = pack('J', $ms);
        $time = substr($bytes, 2, 6);
        $rand = random_bytes(10);
        $rand[0] = chr((ord($rand[0]) & 0x0f) | 0x70);
        $rand[2] = chr((ord($rand[2]) & 0x3f) | 0x80);
        $hex = bin2hex($time . $rand);
        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }

    public static function isValid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /** Short random id used inside editor documents (pages, elements, clips). */
    public static function shortId(string $prefix = ''): string
    {
        return $prefix . bin2hex(random_bytes(6));
    }

    public static function token(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
