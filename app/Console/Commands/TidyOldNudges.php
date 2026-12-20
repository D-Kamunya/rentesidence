<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\SupportTicket;
use App\Models\SupportTicketReply;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Clears the automatic follow-ups sent before the nudges were rewritten (20 December 2026) out of people's
 * support conversations, with the bell entries they left, so the new series doesn't land under a pile of
 * near-identical messages. Emails already sent can't be recalled.
 *
 *   php artisan support:tidy-old-nudges            # preview, changes nothing
 *   php artisan support:tidy-old-nudges --delete   # saves a copy, then removes them
 *
 * Only the old automatic wording is matched (OLD_NUDGE). The welcome, anything typed by hand and the new
 * messages stay. A conversation's first message always stays: buttons in emails already sent open it. A
 * conversation the person wrote in is left whole.
 */
class TidyOldNudges extends Command
{
    protected $signature = 'support:tidy-old-nudges {--delete : Remove them (otherwise just preview)} {--yes : Skip the confirmation prompt (for non-interactive shells)}';
    protected $description = 'Remove the old repeated automatic follow-ups from support conversations. Preview without --delete.';

    /** How every old automatic message opened: "Name, just checking in. 👋" and then its fixed second sentence. */
    private const OLD_NUDGE = '/^[^\n]*, (?:'
        . 'just checking in\.[^\n]*\s+(?:I noticed you haven\'t quite finished setting up your |You signed up to earn with )'
        . '|checking in\.[^\n]*\s+You\'re all set up on '
        . '|still here to help\.[^\n]*\s+You\'re nearly set up on '
        . '|still here for you\.[^\n]*\s+You\'re fully set up on '
        . '|still here to help you earn\.[^\n]*\s+You\'re close '
        . ')/u';

    public function handle(): int
    {
        $plan = $written = [];
        SupportTicket::with(['replies', 'requester'])->chunkById(200, function ($tickets) use (&$plan, &$written) {
            foreach ($tickets as $ticket) {
                $old = $this->oldNudges($ticket);
                if ($old->isEmpty()) {
                    continue;
                }
                if ($this->personWrote($ticket)) {
                    $written[] = $ticket;
                    continue;
                }
                $plan[] = [$ticket, $old];
            }
        });

        foreach ($written as $ticket) {
            $this->warn("Left alone, they wrote to us: #{$ticket->id} {$this->name($ticket)}, \"{$ticket->subject}\" ({$ticket->status})");
        }
        if (! $plan) {
            $this->info('No old automatic messages to remove.');
            return self::SUCCESS;
        }

        $total = array_sum(array_map(fn ($p) => $p[1]->count(), $plan));
        $this->table(['Conversation', 'Person', 'Subject', 'To remove', 'Stays'], array_map(fn ($p) => [
            '#' . $p[0]->id, $this->name($p[0]), $p[0]->subject, $p[1]->count(), $p[0]->replies->count() - $p[1]->count(),
        ], $plan));
        $this->line("{$total} old automatic message(s) in " . count($plan) . ' conversation(s).');

        if (! $this->option('delete')) {
            $this->info('Preview only, nothing was changed. Add --delete to remove them.');
            return self::SUCCESS;
        }
        if (! $this->option('yes') && ! $this->confirm("Remove these {$total} message(s)? A copy is saved first.")) {
            $this->warn('Aborted.');
            return self::SUCCESS;
        }

        $file = storage_path('app/old-nudges-' . now()->format('Y-m-d-His') . '.json');
        $copy = json_encode(array_merge(...array_map(fn ($p) => $p[1]->map->getAttributes()->all(), $plan)), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (! $copy || file_put_contents($file, $copy) === false) {
            $this->error("Could not save a copy to {$file}. Nothing was removed.");
            return self::FAILURE;
        }

        $removed = $bells = 0;
        foreach ($plan as [$ticket, $old]) {
            DB::transaction(function () use ($ticket, $old, &$removed, &$bells) {
                $ticket = SupportTicket::lockForUpdate()->find($ticket->id);
                if (! $ticket || $this->personWrote($ticket)) {
                    return; // they wrote to us while the question was on screen
                }
                foreach ($old as $reply) {
                    $bells += $this->removeBell($ticket, $reply);
                }
                $removed += SupportTicketReply::whereKey($old->modelKeys())->delete();
                $ticket->update(['last_reply_at' => SupportTicketReply::where('support_ticket_id', $ticket->id)->max('created_at')]);
            });
        }

        $this->info("Removed {$removed} message(s) and {$bells} bell notification(s). Copy saved in {$file}");
        return self::SUCCESS;
    }

    /** The old automatic messages in this conversation, never its first message. */
    private function oldNudges(SupportTicket $ticket)
    {
        return $ticket->replies->sortBy('id')->values()->slice(1)
            ->filter(fn ($reply) => preg_match(self::OLD_NUDGE, str_replace("\r\n", "\n", $reply->body)) === 1)
            ->values();
    }

    private function personWrote(SupportTicket $ticket): bool
    {
        return SupportTicketReply::where('support_ticket_id', $ticket->id)->where('is_admin', false)->exists();
    }

    /** The bell entry saved together with this message (same moment, same conversation). */
    private function removeBell(SupportTicket $ticket, SupportTicketReply $reply): int
    {
        return Notification::where('user_id', $ticket->requester_user_id)
            ->where('title', __('Support reply'))
            ->where('url', 'like', '%/support/' . $ticket->id)
            ->whereBetween('created_at', [$reply->created_at, $reply->created_at->copy()->addSeconds(5)])
            ->delete();
    }

    private function name(SupportTicket $ticket): string
    {
        return trim(($ticket->requester->first_name ?? '') . ' ' . ($ticket->requester->last_name ?? '')) ?: 'user ' . $ticket->requester_user_id;
    }
}
