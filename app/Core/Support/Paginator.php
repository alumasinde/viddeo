<?php

declare(strict_types=1);

namespace App\Core\Support;

final class Paginator
{
    public static function perPage(mixed $value, int $default = 24, int $max = 100): int
    {
        $n = (int) $value;
        return $n < 1 ? $default : min($n, $max);
    }

    public static function page(mixed $value): int
    {
        return max(1, (int) $value);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public static function result(array $items, int $total, int $page, int $perPage): array
    {
        return [
            'data' => $items,
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => max(1, (int) ceil($total / max(1, $perPage))),
            ],
        ];
    }
}
