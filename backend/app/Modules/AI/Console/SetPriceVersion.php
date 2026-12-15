<?php

namespace App\Modules\AI\Console;

use App\Models\AiModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Records a new price version for a catalog model (platform operator only;
 * there is no tenant-facing price input). The previous open version for the
 * same model, tier and currency is closed at the new effective time. Enter
 * prices from the provider's current price list; estimates are not invoices.
 */
final class SetPriceVersion extends Command
{
    protected $signature = 'ai:price-version
        {model : Model code, for example gemini-3.5-flash-lite}
        {--currency=USD : ISO currency code}
        {--input= : Price per million input tokens}
        {--output= : Price per million output tokens}
        {--thinking= : Price per million thinking tokens (defaults to the output price)}
        {--source= : URL of the provider price list used}
        {--provider=gemini}';

    protected $description = 'Add a versioned AI model price used for budget estimates';

    public function handle(): int
    {
        $decimal = '/^(0|[1-9][0-9]{0,7})(\.[0-9]{1,6})?$/';
        $currency = strtoupper((string) $this->option('currency'));
        $model = AiModel::query()->where('provider', $this->option('provider'))->where('model_code', $this->argument('model'))->first();

        foreach (['input', 'output'] as $option) {
            if (preg_match($decimal, (string) $this->option($option)) !== 1) {
                $this->error("--{$option} must be a non-negative decimal.");

                return self::FAILURE;
            }
        }

        if ($this->option('thinking') !== null && preg_match($decimal, (string) $this->option('thinking')) !== 1) {
            $this->error('--thinking must be a non-negative decimal.');

            return self::FAILURE;
        }

        if ($model === null || preg_match('/^[A-Z]{3}$/', $currency) !== 1 || ! filter_var($this->option('source'), FILTER_VALIDATE_URL)) {
            $this->error('A catalog model, an ISO currency and a --source URL are required.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($model, $currency): void {
            // Microsecond precision so a correction recorded in the same second is a distinct, later period.
            $now = now()->format('Y-m-d H:i:s.u');

            DB::table('ai_price_versions')
                ->where('model_id', $model->id)->where('service_tier', 'standard')->where('currency', $currency)
                ->whereNull('effective_to')->lockForUpdate()
                ->update(['effective_to' => $now, 'updated_at' => $now]);

            DB::table('ai_price_versions')->insert([
                'model_id' => $model->id,
                'service_tier' => 'standard',
                'currency' => $currency,
                'input_per_million' => (string) $this->option('input'),
                'output_per_million' => (string) $this->option('output'),
                'thinking_per_million' => $this->option('thinking'),
                'effective_from' => $now,
                'effective_to' => null,
                'source_url' => (string) $this->option('source'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $this->info("Price version recorded for {$model->model_code} ({$currency}).");

        return self::SUCCESS;
    }
}
