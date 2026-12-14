<?php

namespace App\Support\Api;

final class Pagination
{
    public static function rules(): array
    {
        return [
            'page' => [
                'sometimes',
                'integer',
                'min:1',
                // Bounds OFFSET scans on paginated lists.
                'max:10000',
            ],
            'per_page' => [
                'sometimes',
                'integer',
                'min:1',
                'max:'.config('api.pagination.max_per_page'),
            ],
        ];
    }

    public static function page(array $validated): int
    {
        return (int) ($validated['page'] ?? 1);
    }

    public static function perPage(array $validated): int
    {
        return (int) (
            $validated['per_page']
            ?? config('api.pagination.default_per_page')
        );
    }
}
