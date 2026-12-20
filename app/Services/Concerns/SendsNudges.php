<?php

namespace App\Services\Concerns;

use App\Models\SupportTicket;
use App\Models\User;
use App\Services\SupportTicketService;
use Illuminate\Support\Carbon;

/**
 * What the owner and affiliate nudge cadences share: how a nudge is greeted, spaced and delivered.
 *
 * A nudge lands in the person's welcome thread AND in their inbox, and the two need different endings:
 * in the thread they can reply on the spot; the email comes from a no-reply address, so it must never
 * ask for a reply. It gets a button to the actual next step (route next-step, resolved when clicked)
 * plus a link to the thread.
 */
trait SendsNudges
{
    /** First name, or the full name when the first name is only a salutation ("Mr"). */
    private static function greetName(User $user): string
    {
        $first = trim((string) ($user->first_name ?? ''));
        $salutations = ['mr', 'mrs', 'ms', 'miss', 'dr', 'eng', 'prof', 'rev', 'hon', 'sir', 'madam', 'mx'];
        if ($first === '' || in_array(strtolower(rtrim($first, '.')), $salutations, true)) {
            return trim($first . ' ' . trim((string) ($user->last_name ?? ''))) ?: __('there');
        }

        return $first;
    }

    /**
     * Have $days calendar days passed? Compared by DATE: the cadence runs weekly at a fixed time, and an
     * exact 7×24h comparison skipped people a whole week whenever the previous run finished seconds later.
     */
    private static function spacingPassed($lastSentAt, int $days): bool
    {
        return ! $lastSentAt
            || Carbon::parse($lastSentAt)->startOfDay()->lte(now()->startOfDay()->subDays($days));
    }

    /** Pick the wording for the nth nudge about the same step (a forced send past the cap wraps round). */
    private static function variant(array $variants, int $stepCount): array
    {
        return $variants[(max(1, $stepCount) - 1) % count($variants)];
    }

    /**
     * $openLink: for someone who has never got into their account. The button goes straight there, and it's
     * email only, because a message inside the account is one they wouldn't see.
     *
     * @param array{subject:string, text:string, button:string} $copy
     */
    private static function deliver(User $user, User $admin, array $copy, ?string $openLink = null): void
    {
        $support = app(SupportTicketService::class);
        $greeted = __('Hi :name,', ['name' => self::greetName($user)]) . "\n\n" . $copy['text'];
        $body    = $greeted . "\n\n" . __('If you\'re stuck, reply here and a person on our team will help.');
        $email   = [
            'subject' => $copy['subject'],
            'text'    => $greeted,
            'button'  => ['url' => $openLink ?? route('next-step'), 'label' => $copy['button']],
        ];

        if ($openLink) {
            $support->emailSignedOut($user, $email);
            return;
        }

        $ticket = self::findWelcomeThread($user);
        if ($ticket) {
            $support->reply($ticket, $admin, $body, true, $email);
        } else {
            $support->adminStartConversation($user, $admin, $copy['subject'], $body, true, $email);
        }
    }

    /** The person's most recent still-open support thread that WE started (the welcome), if any. */
    private static function findWelcomeThread(User $user): ?SupportTicket
    {
        return SupportTicket::where('requester_user_id', $user->id)
            ->where('status', '!=', SupportTicket::STATUS_CLOSED)
            ->with(['replies' => fn ($q) => $q->oldest()])
            ->latest('last_reply_at')
            ->get()
            ->first(fn ($t) => (bool) optional($t->replies->first())->is_admin === true);
    }
}
