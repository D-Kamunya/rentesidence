<?php

namespace App\Console\Commands;

use App\Services\Tax\MriReportService;
use Illuminate\Console\Command;

/** Daily: remind owners whose MRI report is due soon and not yet marked filed (once per report). */
class MriRemind extends Command
{
    protected $signature = 'mri:remind';

    protected $description = 'Remind owners shortly before their rental income (MRI) return is due';

    public function handle(MriReportService $mri): int
    {
        $this->info('MRI reminders sent: ' . $mri->remindUnfiled(now()));
        return self::SUCCESS;
    }
}
