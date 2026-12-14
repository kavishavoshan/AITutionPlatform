<?php

namespace Tests\Feature\Api;

use App\Support\Api\ApiResponse;
use App\Support\Api\Pagination;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PaginationTest extends TestCase
{
    public function test_default_pagination_values(): void
    {
        $this->assertSame(1, Pagination::page([]));

        $this->assertSame(20, Pagination::perPage([]));
    }

    public function test_custom_pagination_values(): void
    {
        $validated = [
            'page' => '2',
            'per_page' => '50',
        ];

        $this->assertSame(
            2,
            Pagination::page($validated)
        );

        $this->assertSame(
            50,
            Pagination::perPage($validated)
        );
    }

    public function test_invalid_pagination_is_rejected(): void
    {
        Route::get(
            '/api/v1/test-pagination',
            function (Request $request) {
                return $request->validate(
                    Pagination::rules()
                );
            }
        );

        $this->getJson(
            '/api/v1/test-pagination?page=0&per_page=101'
        )->assertUnprocessable()
            ->assertJsonStructure([
                'errors' => [
                    'fields' => ['page', 'per_page'],
                ],
            ]);
    }

    public function test_paginated_response_contains_metadata(): void
    {
        Route::get('/api/v1/test-pagination', function () {
            $paginator = new LengthAwarePaginator(
                items: [
                    ['name' => 'Example Student'],
                ],
                total: 170,
                perPage: 20,
                currentPage: 1,
            );

            return ApiResponse::paginated(
                paginator: $paginator,
                data: $paginator->items(),
            );
        });

        $this->getJson('/api/v1/test-pagination')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'meta.pagination.current_page',
                1
            )
            ->assertJsonPath(
                'meta.pagination.per_page',
                20
            )
            ->assertJsonPath(
                'meta.pagination.total',
                170
            )
            ->assertJsonPath(
                'meta.pagination.last_page',
                9
            );
    }
}
