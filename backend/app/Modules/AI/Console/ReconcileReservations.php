<?php

namespace App\Modules\AI\Console;

use App\Modules\AI\Usage\AiBudget;
use Illuminate\Console\Command;

/**
 * Moves budget reservations that were never settled (worker crashed or was
 * killed mid-call) to "uncertain" once they expire. They are not released:
 * the provider may have billed the call.
 */
final class ReconcileReservations extends Command
{
    protected $signature = 'ai:reconcile-reservations';

    protected $description = 'Mark expired, unsettled AI budget reservations as uncertain';

    public function handle(AiBudget $budget): int
    {
        $this->info($budget->expireReservations().' expired reservation(s) marked uncertain.');

        return self::SUCCESS;
    }
}
