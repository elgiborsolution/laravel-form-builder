<?php

namespace ESolution\DataSources\Support;

class PerPage
{
    /** Client `per_page` clamped to 1..datasources.pagination.max_per_page; invalid or empty uses $default. */
    public static function resolve(mixed $value, int $default = 10): int
    {
        $max = max(1, (int) config('datasources.pagination.max_per_page', 100));
        $perPage = is_numeric($value) ? (int) $value : 0;

        return min($perPage > 0 ? $perPage : $default, $max);
    }
}
