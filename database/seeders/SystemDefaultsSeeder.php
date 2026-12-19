<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

/**
 * Plants sane defaults for the operational "knobs" our own features read via getOption()
 * — marketplace escrow timing, the credit-rail prices/quotas, SMS behaviour, plan-notice
 * timing. Every one of these already has a code-level fallback in getOption(), so the app
 * works even unseeded; this seeder MATERIALISES them so a fresh deploy comes up fully
 * configured and every knob is visible/auditable in one place (no mental go-live checklist).
 *
 * ── Self-healing & SAFE to re-run ──────────────────────────────────────────────
 * ONLY-IF-ABSENT: a key already present in the settings table is left untouched. This is
 * the critical difference from BrandingSeeder (which overwrites): app:deploy runs seeders
 * on every deploy, so overwriting here would silently reset an admin's tuned values (e.g.
 * a return window bumped to 3) back to the default on the next pull. Never do that.
 *
 * ONE EXCEPTION — the $authoritative block at the end FORCES a tiny set of critical toggles ON
 * every seed (the invoice + subscription reminder statuses). These are the getting-paid /
 * retention backbone and the reminder commands hard-exit when they are off, so a stray "off" is
 * a silent total outage with no legitimate upside. Only their ON/OFF status is asserted; the
 * cadence/day-lists stay admin-tunable. Add to $authoritative only for the same kind of
 * must-never-be-off safety switch.
 *
 * Deliberately EXCLUDED:
 *   - Base-template general settings (app_name, frontend/email toggles) — owned by the
 *     admin General Settings UI + BrandingSeeder; not ours to seed here.
 *   - The package/plan catalog and owner Terms & Conditions — gated on the agency +
 *     free-tier sittings; seed those only once those decisions are made.
 *   - Credentials/keys (M-Pesa, SMTP, gateways) — real per-environment secrets, entered
 *     at go-live, never seeded.
 *
 *   php artisan db:seed --class=Database\\Seeders\\SystemDefaultsSeeder
 */
class SystemDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        $defaults = [
            // ── Marketplace escrow timing (Admin → Settings → Marketplace Settings) ──
            // Return/settlement window after delivery: how long a buyer can still cancel/
            // return AND when a delivered order's funds release to the seller (same value).
            'marketplace_return_window_days' => 2,
            // Safety-net grace: release paid-but-never-delivered orders so money never
            // sticks in escrow. Kept generous — covers far-flung sellers; must be >= window.
            'marketplace_auto_release_days'  => 7,

            // ── Credit rail — agreements (Admin → Settings → Agreement Settings) ──
            // Agreements are a usage-revenue rail like SMS, so the free plan is NOT given a
            // generous grant (that would undercut the rail). Kept small, not zero: every send
            // costs us one OTP SMS, so a tiny allowance lets a small landlord TEST e-sign
            // (which seeds Global Tenant ID adoption) before they start paying per agreement.
            'agreement_free_quota' => 3,    // free e-sign agreements/month on the free plan
            'agreement_price'      => 50,   // price per agreement credit once quota is used

            // ── Affiliate commission model (Admin → Settings → Affiliate Settings) ──
            // The rates every affiliate income line reads (subscription, rent, marketplace,
            // screening, agreement, gas token, financing). Seeded because getOption() falls
            // back to 0 — an unseeded deploy would silently pay affiliates NOTHING. The
            // first-time rate is the activation bounty (owner's first activity in each line);
            // the recurring rate then applies for RECURRING_COMMISSION_MONTHS, measured per
            // line from that line's first commission.
            'FIRST_TIME_COMMISSION_RATE' => 40, // % of our take on the owner's first event/line (uplifted from 30 — 2026-10-28 distribution sitting)
            'RECURRING_COMMISSION_RATE'  => 10, // % of our take thereafter, within the window
            'RECURRING_COMMISSION_MONTHS' => 24, // how long the recurring share runs, per line (uplifted from 12 — 2026-10-28 distribution sitting; bounded so we reclaim the mature owner's full margin)

            // ── Affiliate team program (one level; override paid by us ON TOP of the recruit's pay) ──
            'TEAM_PROGRAM_ENABLED'   => 0,  // ships OFF until the one-page counsel sign-off — flip in Affiliate Settings
            'TEAM_OVERRIDE_RATE'     => 5,  // % of the direct recruit's commission (locked 2026-11-27)
            'TEAM_MIN_PAYING_OWNERS' => 1,  // paying (revenue-generating) owners needed to build a team + earn on it
            'TEAM_ACTIVE_DAYS'       => 60, // recency for rent/usage revenue to count an owner as "paying"

            // ── Affiliate suspension (decided 2026-12-19) ──
            'AFFILIATE_SUSPENDED_ACCRUES' => 0, // 0 = a suspended affiliate earns nothing new; 1 = it keeps accruing (withdrawable after reinstatement). Archived never earns.

            // ── Credit rail — tenant screening ──
            'screening_free_quota' => 3,    // free screenings/month on the free plan
            'screening_price'      => 30,   // price per screening credit once quota is used

            // ── SMS behaviour / credit rail ──
            'sms_credit_price'          => 2.00, // price per SMS credit (Free tier / global default) — set above the paid-plan rate so the upgrade saving is demonstrable; SMS is the free tier's monetization rail
            'sms_cost_floor'            => 0.80, // our gateway cost (Advanta) — per-plan SMS prices are floored above this so we never sell below cost
            'sms_low_credit_threshold'  => 30,   // low-credit nudge — below the 50-credit trial grant so a fresh account isn't warned on day one
            'free_welcome_sms_grant'    => 15,   // one-time SMS gift to a new FREE owner (non-expiring) so they can taste the system; kept small so the per-SMS cost still nudges upgrades. 0 disables.
            // ── Affiliate "Set up on Free" invite (consent-gated owner onboarding) ──
            'affiliate_free_invite_expiry_days' => 7,  // days a Free-activation invite stays valid before it lapses (no account exists until accepted, so lapsed = nothing to clean up)
            'affiliate_free_invite_max_pending' => 15, // how many un-accepted invites one affiliate may have outstanding at once — anti-phantom cap; they follow up or let them lapse before sending more
            'sms_reminder_cooldown_hours' => 24, // min gap between the same SMS reminder
            'sms_paused_digest_days'      => 7,  // look-back window for the paused-backlog re-engagement digest
            'sms_paused_digest_throttle_days' => 7, // min gap between paused-digest nudges per owner
            'sms_advisory_per_tenant'     => 3,  // advisory: est. SMS credits per tenant over a rent cycle (invoice ~2 segments + ~1 reminder)
            'sms_advisory_margin_percent' => 20, // advisory: headroom % on top of the per-tenant estimate

            // ── Reminder day-lists (tunable — WHEN to remind; the ON/OFF status is forced below) ──
            // These are only-if-absent so an admin can retune the cadence. The status flags that
            // ACTIVATE reminders are authoritative (see $authoritative) — they must never sit OFF.
            'reminder_days'                       => '3,1',   // invoice: days BEFORE due to remind
            'OVERDUE_REMAINDER_DAYS'              => '1,3,7', // invoice: days AFTER due to remind
            'subscription_reminder_days'          => '7,3,1', // subscription: days BEFORE renewal
            'SUBSCRIPTION_OVERDUE_REMAINDER_DAYS' => '1,3,7', // subscription: days AFTER expiry

            // ── Subscription / plan notices ──
            'plan_expiry_notice_days' => 3, // days before expiry to warn the owner

            // ── Tenancy lifecycle ──
            'vacation_notice_days' => 30, // required notice-to-vacate period (days) before move-out

            // ── Vacancy storefront / House Watch ──
            'vacancy_watch_cooldown_days' => 7, // min gap between House Watch match emails to the same prospect
        ];

        // Pull existing keys once so we only insert what's missing (never overwrite).
        $existing = Setting::whereIn('option_key', array_keys($defaults))
            ->pluck('option_key')
            ->all();

        $planted = 0;
        foreach ($defaults as $key => $value) {
            if (in_array($key, $existing, true)) {
                continue; // admin (or a prior seed) already set it — leave it alone
            }
            Setting::create(['option_key' => $key, 'option_value' => (string) $value]);
            $planted++;
        }

        // ── AUTHORITATIVE (force ON every seed) — the reminder backbone ─────────────────
        // Unlike everything above, these are OVERWRITTEN on every deploy. Rationale (user, go-live):
        // invoice + subscription reminders are the backbone of getting-paid and retention; the
        // commands hard-exit when the status is inactive, so a single stray "off" (a fat-fingered
        // toggle, a stale live value) becomes a SILENT, total reminder outage. There is no legitimate
        // reason to run with them off, so we assert them ON authoritatively. Only the ON/OFF STATUS is
        // forced — the day-lists and everyday-cadence flags remain admin-tunable (only-if-absent above).
        $authoritative = [
            'remainder_status'                      => REMAINDER_STATUS_ACTIVE,              // invoice due reminders
            'OVERDUE_REMAINDER_STATUS'              => REMAINDER_STATUS_ACTIVE,              // invoice overdue reminders
            'subscription_remainder_status'         => SUBSCRIPTION_REMAINDER_STATUS_ACTIVE, // subscription renewal reminders
            'SUBSCRIPTION_OVERDUE_REMAINDER_STATUS' => SUBSCRIPTION_REMAINDER_STATUS_ACTIVE, // subscription post-expiry reminders
        ];
        $forced = 0;
        foreach ($authoritative as $key => $value) {
            $setting = Setting::firstOrNew(['option_key' => $key]);
            if (! $setting->exists || (string) $setting->option_value !== (string) $value) {
                $setting->option_value = (string) $value;
                $setting->save();
                $forced++;
            }
        }

        // Refresh the in-memory settings cache for the rest of this request.
        config(['settings' => Setting::pluck('option_value', 'option_key')->toArray()]);

        if ($this->command) {
            $this->command->info("SystemDefaultsSeeder: planted {$planted} missing setting(s); forced {$forced} authoritative reminder toggle(s) ON; other existing values left untouched.");
        }
    }
}
