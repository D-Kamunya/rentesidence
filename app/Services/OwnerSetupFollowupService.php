<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Owner;
use App\Models\User;
use App\Services\Concerns\SendsNudges;
use App\Services\OwnerAdvisor\OwnerSetupService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The ongoing "stuck in setup" follow-up — the automated second-and-onward touch after the welcome,
 * for owners who signed up but haven't finished setting up to collect rent. It's a bounded, stage-
 * aware CADENCE, not a one-off:
 *
 *   - It names the owner's next unfinished step and the email's button opens it (see nextStep()).
 *   - It repeats weekly, up to MAX_PER_STEP nudges per sticking point, each one worded differently.
 *   - When the owner ADVANCES to a new step, the cadence RESETS (count back to 1 on the new step).
 *   - Owners who already bill are left alone, whatever the checklist says: a step we add later must not
 *     tell a working owner they're "not set up". The one exception is get-paid, because invoices without
 *     a Till/Paybill go out with nowhere for the money to land.
 *   - Setup finished but ZERO invoices → a 'transact' check-in until the first invoice exists.
 *
 * Delivered as a reply INTO the owner's welcome support thread (so it reads as us checking in, and
 * they can reply), falling back to a fresh thread. State on owners: setup_followup_count (per current
 * step), setup_followup_step (last step nudged), setup_followup_at (last sent — spacing). $force sends
 * now regardless of grace/spacing/cap (for a deliberate sweep of the current stuck cohort).
 * Never sends while one of their threads is waiting on our reply, $force included.
 */
class OwnerSetupFollowupService
{
    use SendsNudges;

    public const GRACE_DAYS    = 3; // give a newly-welcomed owner room before the first follow-up
    public const SPACING_DAYS  = 7; // minimum gap between follow-ups
    public const MAX_PER_STEP  = 3; // never more than this many nudges about the SAME stuck step

    /** Returns true if a follow-up was sent, false if skipped (not eligible / not due / already set up). */
    public static function send(User $user, bool $force = false): bool
    {
        $owner = Owner::where('user_id', $user->id)->first();

        // Only follow up owners we've already welcomed (the welcome is touch 1).
        if (! $owner || ! $owner->welcomed_at) {
            return false;
        }

        try {
            // They wrote to us and haven't had an answer: a person replies first, the nudge waits for a
            // later run (nothing is counted). Applies to $force too, since it would bury the question.
            if (app(SupportTicketService::class)->isAwaitingAdminReply((int) $user->id)) {
                return false;
            }

            $next = self::nextStep((int) $user->id);
            if (! $next) {
                return false;
            }
            $currentStep = $next['key'];
            $sameStep    = $owner->setup_followup_step === $currentStep;

            if (! $force && ! self::isDue($owner, $sameStep)) {
                return false;
            }

            $admin = User::where('role', USER_ROLE_ADMIN)->first();
            if (! $admin) {
                return false;
            }

            // Nudge number for THIS step (resets when the owner advances to a new step).
            $stepCount = $sameStep ? ((int) $owner->setup_followup_count + 1) : 1;

            self::deliver($user, $admin, self::variant(self::copy($next), $stepCount), $currentStep === 'confirm' ? $next['url'] : null);

            $owner->forceFill([
                'setup_followup_step'  => $currentStep,
                'setup_followup_count' => $stepCount,
                'setup_followup_at'    => now(),
            ])->save();

            return true;
        } catch (\Throwable $e) {
            Log::warning('Owner setup follow-up failed for user ' . $user->id . ': ' . $e->getMessage());
            return false;
        }
    }

    /** Cadence gate: respect the post-welcome grace, the spacing interval, and the per-step cap. */
    private static function isDue(Owner $owner, bool $sameStep): bool
    {
        // welcomed_at isn't cast on the model — parse defensively to Carbon.
        $welcomedAt = $owner->welcomed_at ? \Illuminate\Support\Carbon::parse($owner->welcomed_at) : null;

        // Grace: give a freshly-welcomed owner room before the first follow-up.
        if ($welcomedAt && $welcomedAt->gt(now()->subDays(self::GRACE_DAYS))) {
            return false;
        }
        if (! self::spacingPassed($owner->setup_followup_at, self::SPACING_DAYS)) {
            return false;
        }
        // Per-step cap: only applies while they're stuck on the SAME step. Advancing resets it.
        if ($sameStep && (int) $owner->setup_followup_count >= self::MAX_PER_STEP) {
            return false;
        }
        return true;
    }

    /**
     * The step worth chasing now, with the page that does it, or null when there's nothing to chase.
     * Also answers the next-step link in the emails, so a click always opens the CURRENT step.
     *
     * The deposit rule is only chased before the first tenant: after that the owner is already placing
     * tenants without it, and it would hide the steps that stop rent reaching them.
     *
     * Someone who signed up when confirming came first, and never got in, gets the link that opens the account.
     *
     * @return array{key:string, url:string, partial:bool}|null
     */
    public static function nextStep(int $userId): ?array
    {
        $user    = User::find($userId);
        $confirm = app(UserEmailVerifyService::class);
        if ($confirm->neverOpened($user)) {
            return ['key' => 'confirm', 'url' => $confirm->link($user), 'partial' => false];
        }

        $checklist = app(OwnerSetupService::class)->checklist($userId);
        if (($checklist['total'] ?? 0) === 0) {
            return null; // bare install → nothing to nudge
        }

        $open = collect($checklist['steps'])->where('done', false)->keyBy('key')
            ->only(['property', 'units', 'deposit', 'tenant', 'getpaid', 'recurring']);
        if (! $open->has('tenant')) {
            $open->forget('deposit');
        }

        $hasInvoices = Schema::hasTable('invoices') && Invoice::where('owner_user_id', $userId)->exists();
        if ($hasInvoices) {
            $open = $open->only(['getpaid']);
        }

        $step = $open->first();
        if (! $step) {
            return $hasInvoices ? null : ['key' => 'transact', 'url' => route('owner.invoice.index'), 'partial' => false];
        }

        return [
            'key'     => $step['key'],
            // Steps done right on the dashboard checklist: open that form there (even if the checklist was dismissed).
            'url'     => isset($step['inline']) ? route('owner.dashboard', ['setup' => $step['key']]) : $step['cta_url'],
            'partial' => ! empty($step['partial']),
        ];
    }

    /** Three nudges per step: what to do, why it matters or how small it is, then an offer of help. */
    private static function copy(array $next): array
    {
        $app  = getOption('app_name') ?: 'Centresidence';
        $n    = fn (string $subject, string $text, string $button) => compact('subject', 'text', 'button');
        $key  = $next['key'] === 'getpaid' && ! empty($next['partial']) ? 'getpaid_partial' : $next['key'];

        return match ($key) {
            'confirm' => [
                $n(__('Confirm your email to open your account'), __("You signed up for :app but never got into your account.\n\nPress the button and it opens. That also confirms this is your email address, so there's nothing to fill in.", ['app' => $app]), __('Confirm and open my account')),
                $n(__('Your account is still waiting for you'), __("It's set up and nobody has used it yet. The button confirms your email and takes you straight in, where you can add your first property."), __('Confirm and open my account')),
                $n(__('Do you still want your :app account?', ['app' => $app]), __("You signed up but never got in.\n\nIf you want the account, the button opens it. If you've changed your mind, you don't need to do anything, and we won't remind you again."), __('Confirm and open my account')),
            ],
            'property' => [
                $n(__('Next step: add your first property'), __("Your :app account is open, but there's no property in it yet, so there's nothing to collect rent on.\n\nStart with one building. You need its name, the number of units and a short description.", ['app' => $app]), __('Add a property')),
                $n(__('You can start with just one building'), __("You don't have to load everything you manage at once.\n\nAdd one property, its units and one tenant. That's enough to see how rent collection works before you bring in the rest."), __('Start with one property')),
                $n(__('Is something stopping you adding a property?'), __("Your account still has no property in it. If you're short of time, or you're not sure :app fits the way you work, tell us and we'll help you set it up.\n\nIf you'd rather do it yourself, the button takes you straight to the page.", ['app' => $app]), __('Add a property')),
            ],
            'units' => [
                $n(__('Next step: add the units in your property'), __("Your property is in. Now add its units (the houses, rooms or shops you rent out), so each tenant has a place and a rent amount."), __('Add units')),
                $n(__('Your property has no units yet'), __("Tenants and rent are attached to units, so nothing can be billed until there's at least one.\n\nAdd the units that are occupied now. The empty ones can wait."), __('Add units')),
                $n(__('Want help adding your units?'), __("Your property still has no units. If you have many, or aren't sure how to enter them, send us the list and we'll help you get them in."), __('Add units')),
            ],
            'deposit' => [
                $n(__('Next step: choose your deposit rule'), __("Your units are in. Before your first tenant, choose the deposit you ask for. One month's rent is already picked for you, so it may only need saving.\n\nIt's on your dashboard checklist."), __('Choose deposit rule')),
                $n(__('Do you ask tenants for a deposit?'), __("Choose one month's rent, two months' rent or no deposit at all. New tenants are then asked for the right amount when they move in, and you can change the rule whenever you like."), __('Choose deposit rule')),
                $n(__('Not sure which deposit rule to pick?'), __("If your deposits work differently, for example a fixed amount or a percentage, you can set that too, under Other options. Tell us how you do it and we'll help you set it up."), __('Choose deposit rule')),
            ],
            'tenant' => [
                $n(__('Next step: add your first tenant'), __("Your property and units are ready. Add a tenant and we'll send them their own login, so they can see what they owe."), __('Add a tenant')),
                $n(__('Start with one tenant'), __("Pick one tenant you're comfortable trying this with. Add them, see how their rent is billed, then bring in the others when you're ready."), __('Add a tenant')),
                $n(__('Want help bringing your tenants in?'), __("Your units are ready but there are no tenants in them yet. If you have a list of tenants, tell us and we'll help you add them."), __('Add a tenant')),
            ],
            'getpaid' => [
                $n(__('Where should your rent be paid?'), __("You haven't added where your rent should be paid. Until you do, tenants can't pay you by M-Pesa through :app.\n\nAdd your Till or Paybill on your dashboard checklist. The button opens the form.", ['app' => $app]), __('Add my Till or Paybill')),
                $n(__('Your tenants can\'t pay you by M-Pesa yet'), __("The only thing missing is your Till or Paybill number. Rent then goes straight to that number, not through us.\n\nHave the number ready, check it carefully and save it on your dashboard checklist."), __('Add my Till or Paybill')),
                $n(__('Don\'t have a Till or Paybill?'), __("You still haven't added where your rent should be paid. If you don't have a Till or Paybill, or aren't sure which number to use, tell us and we'll go through your options with you."), __('Add my Till or Paybill')),
            ],
            'getpaid_partial' => [
                $n(__('Some of your properties can\'t take M-Pesa yet'), __("You've added M-Pesa for some of your properties, but at least one isn't covered, so its tenants can't pay you that way.\n\nYour dashboard checklist names the ones that are missing."), __('Cover my other properties')),
                $n(__('One M-Pesa account can cover the rest'), __("The Till or Paybill you save on your dashboard checklist is used for every property that doesn't have its own account. Add it once and they're all covered."), __('Cover my other properties')),
                $n(__('Want help with M-Pesa for your other properties?'), __("At least one of your properties still has no M-Pesa account. If different buildings should be paid into different accounts, tell us how you want it and we'll help you set it up."), __('Cover my other properties')),
            ],
            'recurring' => [ // only reached when a tenant's unit has no rent type, so nothing bills them
                $n(__('Some of your tenants aren\'t being billed'), __("Rent for at least one of your tenants doesn't go out on its own, because their unit has no rent type yet (monthly or yearly).\n\nYour dashboard checklist names them. Set the rent type and their invoices go out every month from then on."), __('Set rent type')),
                $n(__('One setting starts their rent billing'), __("Open the unit, choose monthly or yearly, and save. That's all: from then on the invoices go out on their own and you only step in when something changes."), __('Set rent type')),
                $n(__('Want help with rent billing?'), __("A tenant's rent still isn't billed automatically. If their rent works differently, for example on set dates or with extra charges, tell us how it works and we'll help you set it up."), __('Set rent type')),
            ],
            default => [ // transact: set up, never billed
                $n(__('You\'re set up, but no rent has been billed yet'), __("Your property and tenants are in, but no rent invoice has gone out. Raise the first one and your tenants will know what to pay and how."), __('Raise an invoice')),
                $n(__('Try it with one invoice'), __("Bill one tenant this month and see how it goes. If it works for you, do the rest."), __('Raise an invoice')),
                $n(__('Is something holding up your first invoice?'), __("You're fully set up, but nothing has been billed. If the dates or amounts don't look right, or you're waiting for something, tell us and we'll help you sort it out."), __('Raise an invoice')),
            ],
        };
    }
}
