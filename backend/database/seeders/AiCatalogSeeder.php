<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds the global AI model catalog (idempotent; safe to re-run). Models
 * are provisional per the AI research. No prices are seeded: prices must
 * be entered explicitly with `php artisan ai:price-version` from the
 * provider's current price list, and are estimates only.
 */
class AiCatalogSeeder extends Seeder
{
    public const MODELS = [
        ['provider' => 'gemini', 'model_code' => 'gemini-3.5-flash-lite', 'display_name' => 'Gemini 3.5 Flash-Lite (primary)'],
        ['provider' => 'gemini', 'model_code' => 'gemini-3.1-flash-lite', 'display_name' => 'Gemini 3.1 Flash-Lite'],
        ['provider' => 'gemini', 'model_code' => 'gemini-3.5-flash', 'display_name' => 'Gemini 3.5 Flash (advanced)'],
    ];

    public function run(): void
    {
        foreach (self::MODELS as $model) {
            $exists = DB::table('ai_models')->where('provider', $model['provider'])->where('model_code', $model['model_code'])->exists();

            if ($exists) {
                // Never re-enable a model an operator disabled.
                DB::table('ai_models')->where('provider', $model['provider'])->where('model_code', $model['model_code'])
                    ->update(['display_name' => $model['display_name'], 'updated_at' => now()]);

                continue;
            }

            DB::table('ai_models')->insert([...$model, 'enabled' => true, 'capabilities' => json_encode(['structured_output', 'pdf', 'image']), 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
