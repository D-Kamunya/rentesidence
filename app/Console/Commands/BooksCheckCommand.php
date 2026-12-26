<?php

namespace App\Console\Commands;

use App\Services\Ops\BooksCheck;
use Illuminate\Console\Command;

/**
 * Nightly: do the stored money figures agree with their records? A broken rule opens a System Health
 * incident; a rule that holds again resolves its own. Prints record numbers only, never names.
 *
 * --report: print the picture and change nothing (no incidents opened or resolved). Safe on live.
 */
class BooksCheckCommand extends Command
{
    protected $signature = 'books:check
        {--report : Print only; open or resolve no incidents}
        {--since= : Judge records from this day (default: setting books_check_since, else 2026-12-10)}';

    protected $description = 'Check that wallets, payments, commissions and financing agree with their records';

    public function handle(BooksCheck $check): int
    {
        $results = $check->run($this->option('since') ?: null);
        $this->line('Per-record rules judge records from ' . substr($check->since(), 0, 10) . '; wallet, affiliate-total and financing rules cover all history.');

        foreach ($results as $r) {
            $line = match ($r['status']) {
                'ok'       => "<info>OK</info>       {$r['name']}",
                'skipped'  => "<comment>SKIPPED</comment>  {$r['name']} ({$r['note']})",
                'error'    => "<error>ERROR</error>    {$r['name']}: {$r['note']}",
                default    => '<error>MISMATCH</error> ' . $r['title'] . ' [' . count($r['ids']) . ']: '
                    . implode(', ', array_slice($r['ids'], 0, BooksCheck::SHOW_IDS)) . (count($r['ids']) > BooksCheck::SHOW_IDS ? ' …' : ''),
            };
            $this->line($line);
        }

        if ($this->option('report')) {
            $this->line('Report only: System Health not touched.');
        } elseif ($this->option('since')) {
            // A one-off look further back must not open or clear the nightly incidents.
            $this->line('--since given: report only, System Health not touched.');
        } else {
            $check->record($results);
        }

        return self::SUCCESS;
    }
}
