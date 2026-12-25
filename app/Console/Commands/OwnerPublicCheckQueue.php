<?php

namespace App\Console\Commands;

use App\Services\OwnerPublicCheck;
use Illuminate\Console\Command;

/**
 * Hourly: keeps the "landlords waiting for a check" item on System Health in step with the queue. Warns
 * once the oldest has waited past owner_public_check_warn_hours, texts the admin past
 * owner_public_check_alert_hours, and clears itself when nobody waits. Prints only when someone waits.
 */
class OwnerPublicCheckQueue extends Command
{
    protected $signature = 'owners:public-check';

    protected $description = 'Raise or clear the System Health item for website sign-ups waiting for their check';

    public function handle(OwnerPublicCheck $check): int
    {
        $incident = $check->checkQueue();
        if ($incident) {
            $this->line(now()->toDateTimeString() . ' ' . $incident->severity . ': ' . $incident->title);
        }

        return self::SUCCESS;
    }
}
