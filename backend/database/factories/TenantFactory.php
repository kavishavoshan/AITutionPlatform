<?php

namespace Database\Factories;

use App\Models\Tenant;
use App\Modules\Tenant\Enums\TenantStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company().' Tuition',
            'slug' => 'tuition-'.Str::lower(Str::random(16)),
            'status' => TenantStatus::Active,
            'timezone' => 'Asia/Colombo',
            'activated_at' => now(),
        ];
    }

    public function suspended(): static
    {
        return $this->state(fn () => [
            'status' => TenantStatus::Suspended,
        ]);
    }

    public function closed(): static
    {
        return $this->state(fn () => [
            'status' => TenantStatus::Closed,
        ]);
    }
}
