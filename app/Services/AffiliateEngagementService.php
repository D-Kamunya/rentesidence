<?php

namespace App\Services;

use App\Models\Affiliate;
use App\Models\AcademyModule;
use App\Models\Owner;
use App\Models\User;
use App\Services\Concerns\SendsNudges;
use Illuminate\Support\Facades\Log;

/**
 * The ongoing affiliate engagement cadence — the automated second-and-onward touch after the welcome,
 * for affiliates who signed up but haven't reached their first real win. Mirrors OwnerSetupFollowupService:
 * a bounded, stage-aware CADENCE that nudges the affiliate's CURRENT sticking point and advances with
 * them, so it anticipates the next place they stall and re-engages the two "notorious" idle groups.
 *
 * Stages (first that applies; what each level opens is AcademyAccess):
 *   - academy:    the opening modules aren't done → do them, the dashboard and first leads open.
 *   - first_lead: dashboard open but ZERO leads → add your first landlord (certified or not).
 *   - certify:    has leads (or even an owner) but isn't certified → finish, or they can't withdraw.
 *   - convert:    certified, has leads, but NO converted/attributed owner → turn a lead into a signed owner.
 * It STOPS once the affiliate is certified AND has a real win, an attributed owner.
 *
 * Bounded like the owner cadence: a post-welcome grace, a spacing interval, and a per-stage cap; when the
 * affiliate advances a stage the cadence RESETS for a fresh sequence. Delivered as a reply INTO the welcome
 * support thread (so it reads as us checking in, and they can reply + it's emailed), falling back to a fresh
 * thread. Each nudge about a stage is worded differently and the email's button opens the next step.
 * State on affiliates: engagement_followup_count/_step/_at. $force sends now regardless of gating.
 * Never sends while one of their threads is waiting on our reply, $force included.
 */
class AffiliateEngagementService
{
    use SendsNudges;

    public const GRACE_DAYS   = 3; // give a newly-welcomed affiliate room before the first follow-up
    public const SPACING_DAYS = 7; // minimum gap between follow-ups
    public const MAX_PER_STEP = 3; // never more than this many nudges about the SAME stuck stage

    /** Returns true if a follow-up was sent, false if skipped (not eligible / not due / already active). */
    public static function send(User $user, bool $force = false): bool
    {
        $affiliate = Affiliate::where('user_id', $user->id)->first();

        // Only follow up affiliates we've already welcomed (the welcome is touch 1).
        if (! $affiliate || ! $affiliate->welcomed_at) {
            return false;
        }

        try {
            // They wrote to us and haven't had an answer: a person replies first, the nudge waits for a
            // later run (nothing is counted). Applies to $force too, since it would bury the question.
            if (app(SupportTicketService::class)->isAwaitingAdminReply((int) $user->id)) {
                return false;
            }

            $stage = self::currentStage($affiliate);
            if ($stage === null) {
                return false; // active (has an attributed owner) → nothing to nudge
            }

            $sameStep = $affiliate->engagement_followup_step === $stage;
            if (! $force && ! self::isDue($affiliate, $sameStep)) {
                return false;
            }

            $admin = User::where('role', USER_ROLE_ADMIN)->first();
            if (! $admin) {
                return false;
            }

            $stepCount = $sameStep ? ((int) $affiliate->engagement_followup_count + 1) : 1;

            self::deliver($user, $admin, self::variant(self::copy($stage, $affiliate), $stepCount));

            $affiliate->forceFill([
                'engagement_followup_step'  => $stage,
                'engagement_followup_count' => $stepCount,
                'engagement_followup_at'    => now(),
            ])->save();

            return true;
        } catch (\Throwable $e) {
            Log::warning('Affiliate engagement follow-up failed for user ' . $user->id . ': ' . $e->getMessage());
            return false;
        }
    }

    /** The affiliate's current sticking point, or null once they're certified with a real win (attributed owner). */
    public static function currentStage(Affiliate $affiliate): ?string
    {
        $access    = app(AcademyAccess::class);
        $certified = $access->isCertified($affiliate);

        if (Owner::where('affiliate_id', $affiliate->id)->exists()) {
            // They're earning. Uncertified, that money can't be withdrawn yet, so that's what's worth saying.
            return $certified ? null : 'certify';
        }

        if (! $certified && ! $access->hasStarted($affiliate)) {
            return 'academy';
        }

        if ($access->leadsUsed($affiliate) === 0 && ($certified || $access->leadLimit() > 0)) {
            return 'first_lead';
        }

        return $certified ? 'convert' : 'certify';
    }

    /** Cadence gate: respect the post-welcome grace, the spacing interval, and the per-stage cap. */
    private static function isDue(Affiliate $affiliate, bool $sameStep): bool
    {
        $welcomedAt = $affiliate->welcomed_at ? \Illuminate\Support\Carbon::parse($affiliate->welcomed_at) : null;

        if ($welcomedAt && $welcomedAt->gt(now()->subDays(self::GRACE_DAYS))) {
            return false;
        }
        if (! self::spacingPassed($affiliate->engagement_followup_at, self::SPACING_DAYS)) {
            return false;
        }
        if ($sameStep && (int) $affiliate->engagement_followup_count >= self::MAX_PER_STEP) {
            return false;
        }
        return true;
    }

    /** Where the next-step link in the emails lands: the page for the CURRENT stage. */
    public static function nextStepUrl(User $user): string
    {
        $affiliate = Affiliate::where('user_id', $user->id)->first();

        return route(match ($affiliate ? self::currentStage($affiliate) : null) {
            'academy', 'certify' => 'affiliate.academy.index',
            'first_lead' => 'affiliate.leads.create',
            'convert'    => 'affiliate.leads',
            default      => 'affiliate.dashboard',
        });
    }

    /** Three nudges per stage: what to do, why it's worth it or how small it is, then an offer of help. */
    private static function copy(string $stage, Affiliate $affiliate): array
    {
        $app = getOption('app_name') ?: 'Centresidence';
        $n   = fn (string $subject, string $text, string $button) => compact('subject', 'text', 'button');

        return match ($stage) {
            'academy' => self::academyCopy($affiliate, $app),
            'certify' => self::certifyCopy($affiliate, $app),
            'first_lead' => [
                $n(__('Next step: add your first landlord'), __("Your dashboard is open, so you can start adding landlords now.\n\nBegin with one you already know. All you're doing at this point is adding them as a lead, so you can follow up."), __('Add a landlord')),
                $n(__('Who do you know that collects rent?'), __("Think of your own landlord, a relative with a few rooms to let, or a caretaker who can introduce you to the owner.\n\nOne name is enough to start. Add them and you'll see suggestions for what to do next."), __('Add a landlord')),
                $n(__('Want help with your first landlord?'), __("You can add landlords but haven't added one yet. If you're not sure who to approach or what to say, tell us what's holding you back and we'll help you plan the first conversation."), __('Add a landlord')),
            ],
            default => [ // convert
                $n(__('Next step: help one of your leads sign up'), __("You've added leads, but none of them has an account yet. Pick the one who's most interested and help them open an account and add a property. That's where your commission starts."), __('See my leads')),
                $n(__('Which of your leads is closest to saying yes?'), __("Choose one lead and contact them this week. Offer to show them how it works, or sit with them while they add their first property."), __('See my leads')),
                $n(__('Want help closing one of your leads?'), __("None of your leads has signed up yet. Tell us which one you're working on and what they're unsure about, and we'll help you answer it."), __('See my leads')),
            ],
        };
    }

    /** Getting started: what the opening modules take and open. With none configured, it's the whole course. */
    private static function academyCopy(Affiliate $affiliate, string $app): array
    {
        $n       = fn (string $subject, string $text, string $button) => compact('subject', 'text', 'button');
        $access  = app(AcademyAccess::class);
        $partial = $access->starterCount() > 0;
        $goal    = $partial ? $access->modules()->take($access->starterCount()) : $access->modules();
        $left    = $access->remaining($affiliate, $goal);
        $started = $left->count() < $goal->count();

        $opens = match (true) {
            ! $partial                 => __('Finishing the academy opens your dashboard, adding landlords and everything else.'),
            $access->leadLimit() > 0   => trans_choice('{1} After that your dashboard opens and you can add your first landlord.|[2,*] After that your dashboard opens and you can add up to :count landlords.', $access->leadLimit()),
            default                    => __('After that your dashboard opens.'),
        };
        $size   = trans_choice('{1} There\'s :count module to do:time.|[2,*] There are :count modules to do:time.', $left->count(), ['time' => self::totalTime($left)]);
        $next   = self::nextLine($left->first());
        $button = $started ? __('Continue the academy') : __('Start the academy');

        return [
            $n($started ? __('Pick up the academy where you left off') : __('Next step: your first academy module'),
                $size . ' ' . $opens . "\n\n" . $next, $button),
            $n(__('What the academy opens for you'),
                $opens . ($partial ? ' ' . __('You earn commission on the landlords you bring in, and finishing the whole course lets you withdraw it.') : '') . "\n\n" . $size . ' ' . $next, $button),
            $n(__('Is something holding up your training?'),
                __("You joined to earn with :app, but your dashboard is still closed. If the academy is taking too long, a page isn't working or you've changed your mind, tell us. It helps us either way.", ['app' => $app]) . "\n\n" . $next, $button),
        ];
    }

    /** Working already, not certified: what's left, and what it's costing them. */
    private static function certifyCopy(Affiliate $affiliate, string $app): array
    {
        $n      = fn (string $subject, string $text, string $button) => compact('subject', 'text', 'button');
        $access = app(AcademyAccess::class);
        $left   = $access->remaining($affiliate, $access->modules());
        $size   = trans_choice('{1} There\'s :count module left:time.|[2,*] There are :count modules left:time.', $left->count(), ['time' => self::totalTime($left)]);
        $next   = self::nextLine($left->first());

        return [
            $n(__('Finish the academy so you can withdraw'), __("You've started working with landlords. Commission you earn is recorded for you, but you can only withdraw it once you're certified.") . "\n\n" . $size . ' ' . $next, __('Continue the academy')),
            $n(__('Add as many landlords as you like'), __("Until you're certified there's a limit on how many landlords you can add. Certification removes it, and opens the lead marketplace, your referral link and your marketing tools.") . "\n\n" . $size . ' ' . $next, __('Continue the academy')),
            $n(__('Need a hand finishing the academy?'), __("If a module is unclear, or you've used up your attempts on one, tell us which and we'll help you through it.") . "\n\n" . $size . ' ' . $next, __('Continue the academy')),
        ];
    }

    private static function nextLine(?AcademyModule $module): string
    {
        if (! $module) {
            return __('Open it to pick up where you left off.');
        }

        return (int) $module->duration_minutes > 0
            ? __('Next is ":title", about :min minutes.', ['title' => $module->title, 'min' => $module->duration_minutes])
            : __('Next is ":title".', ['title' => $module->title]);
    }

    /** ", about 2 hours 15 minutes in all" (to the nearest 5 minutes), or nothing when the length isn't known. */
    private static function totalTime(\Illuminate\Support\Collection $modules): string
    {
        $minutes = (int) $modules->sum('duration_minutes');
        if ($minutes <= 0) {
            return '';
        }
        $rounded = max(5, (int) round($minutes / 5) * 5);
        $parts   = array_filter([
            intdiv($rounded, 60) ? trans_choice('{1} :count hour|[2,*] :count hours', intdiv($rounded, 60)) : null,
            $rounded % 60 ? __(':n minutes', ['n' => $rounded % 60]) : null,
        ]);

        return __(', about :time in all', ['time' => implode(' ', $parts)]);
    }
}
