<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Entry/exit for the guided-demo sandbox. `enter()` is a public, tokenless link an affiliate can
 * share or launch on a call — it signs the viewer into the seeded read-only demo owner and flags
 * the session as demo_mode (which the DemoReadonly guard then enforces + the guided tour auto-runs
 * against). `exit()` tears the session down cleanly. The demo owner is a fabricated account with no
 * real data, money, or gateway creds, so even without the read-only guard the blast radius is nil;
 * the guard makes it genuinely untouchable.
 */
class DemoController extends Controller
{
    public function enter(Request $request)
    {
        $ownerId = (int) getOption('demo_sandbox_owner_user_id');
        if (! $ownerId || ! User::where('id', $ownerId)->exists()) {
            return redirect()->route('login')->with('error', __('The demo is not available right now.'));
        }

        return $this->startSession($request, $ownerId);
    }

    /**
     * Admin-issued tracked link (/demo/i/{token}). Same sandbox, but the open is recorded against
     * the named invite and the issuing admin is pinged. Link-preview bots (WhatsApp, Slack, etc.)
     * are served a stub so unfurling the link doesn't fake an "opened".
     */
    public function enterInvite(Request $request, string $token)
    {
        $invite = \App\Models\DemoInvite::where('token', $token)->first();
        // Unknown, revoked or expired → a dead-end page, NOT the open demo (a "deleted" link must
        // genuinely stop working). Revoke is evaluated on each link open, so a visitor already
        // mid-demo is not kicked out.
        if (! $invite || ! $invite->isActive()) {
            return response()->view('demo.invite-inactive', [], 410);
        }
        if (preg_match('/bot|crawl|spider|preview|facebookexternalhit|whatsapp|slack|telegram|curl|wget/i', (string) $request->userAgent())) {
            return response('<!doctype html><title>'.e(config('app.name')).' demo</title>', 200);
        }

        $ownerId = (int) getOption('demo_sandbox_owner_user_id');
        if (! $ownerId || ! User::where('id', $ownerId)->exists()) {
            return redirect()->route('login')->with('error', __('The demo is not available right now.'));
        }

        $first = ! $invite->opened_at;
        $invite->forceFill([
            'opened_at'      => $invite->opened_at ?: now(),
            'last_opened_at' => now(),
            'open_count'     => $invite->open_count + 1,
        ])->save();

        $response = $this->startSession($request, $ownerId);
        $request->session()->put('demo_invite', $invite->id);
        $request->session()->forget('demo_viewed_logged');

        if ($first) {
            $this->notifyInviteOwner($invite, __('Demo opened: :name', ['name' => $invite->name]),
                __(':name just opened the demo link you sent.', ['name' => $invite->name]));
            \App\Jobs\Mail\SendDemoInviteEventMail::dispatch($invite->id, 'opened');
        }

        return $response;
    }

    private function notifyInviteOwner(\App\Models\DemoInvite $invite, string $title, string $body): void
    {
        // Sender must be a real user (bell inner-joins sender_id) — the receiving admin themselves.
        addNotification($title, $body, route('admin.demo_invites.index'), null, (int) $invite->created_by, (int) $invite->created_by);
    }

    private function startSession(Request $request, int $ownerId)
    {
        Auth::loginUsingId($ownerId);
        $request->session()->forget('demo_invite');
        $request->session()->put('demo_mode', true);
        $request->session()->put('demo_autostart_tour', true);

        // Attribution (phase 5): carry the affiliate referral code / lead id through the demo.
        if ($request->filled('ref')) {
            $request->session()->put('demo_ref', (string) $request->query('ref'));
        }
        if ($request->filled('lead')) {
            $request->session()->put('demo_lead', (int) $request->query('lead'));
        }

        return redirect()->route('owner.dashboard');
    }

    /**
     * Engagement beacon — the guided tour pings this once it's been substantially viewed. If the
     * demo link carried an affiliate ref + a lead id, record a `demo_viewed` activity on THAT lead
     * (validated: the lead must belong to the affiliate the ref resolves to) so the lead heats
     * itself and the suggestion engine can nudge the affiliate. A GET, so it passes the read-only
     * guard; it writes only to the affiliate's own lead, never the demo account. Fires once.
     */
    public function viewed(Request $request)
    {
        if (! $request->session()->get('demo_mode') || $request->session()->get('demo_viewed_logged')) {
            return response()->noContent();
        }

        if ($inviteId = (int) $request->session()->get('demo_invite')) {
            $invite = \App\Models\DemoInvite::find($inviteId);
            if ($invite) {
                if (! $invite->completed_at) {
                    $invite->forceFill(['completed_at' => now()])->save();
                    $this->notifyInviteOwner($invite, __('Demo watched: :name', ['name' => $invite->name]),
                        __(':name went through the demo — follow up while interest is high.', ['name' => $invite->name]));
                    \App\Jobs\Mail\SendDemoInviteEventMail::dispatch($invite->id, 'watched');
                }
                $request->session()->put('demo_viewed_logged', true);
            }
            return response()->noContent();
        }

        $leadId = (int) $request->session()->get('demo_lead');
        $ref    = (string) $request->session()->get('demo_ref');

        if ($leadId && $ref !== '') {
            $affiliate = \App\Models\Affiliate::where('referral_code', $ref)->first();
            $lead      = \App\Models\Lead::find($leadId);

            if ($affiliate && $lead && (int) $lead->affiliate_id === (int) $affiliate->user_id) {
                app(\App\Services\LeadService::class)->logActivity(
                    $lead, 'demo_viewed', __('Prospect viewed the guided demo'), (int) $affiliate->user_id
                );
                $request->session()->put('demo_viewed_logged', true);

                // Immediate "they're hot now" pull — in-app bell + email, so an affiliate who isn't
                // in the app still catches the peak-interest window. Fires once per viewing session
                // (the demo_viewed_logged guard above blocks re-fires within a session; a fresh
                // session is a genuine new view / re-engagement worth surfacing).
                // NOTE: the notification bell query INNER-JOINs users on sender_id, so a null sender
                // is created-but-never-shown. Use an admin (system) as the sender, like the other
                // system notifications; fall back to the affiliate themselves if no admin exists.
                $senderId = \App\Models\User::where('role', USER_ROLE_ADMIN)->value('id') ?: (int) $affiliate->user_id;
                addNotification(
                    __('A prospect watched your guided demo'),
                    __(':company just viewed the demo — follow up while interest is high.', ['company' => optional($lead->company)->company_name ?: __('A prospect')]),
                    route('affiliate.leads.show', $lead->id),
                    null,
                    (int) $affiliate->user_id,
                    (int) $senderId
                );
                \App\Jobs\Mail\SendDemoViewedMail::dispatch($lead->id);
            }
        }

        return response()->noContent();
    }

    public function exit(Request $request)
    {
        $request->session()->forget(['demo_mode', 'demo_autostart_tour', 'demo_ref', 'demo_lead', 'demo_invite']);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', __('You have left the demo.'));
    }
}
