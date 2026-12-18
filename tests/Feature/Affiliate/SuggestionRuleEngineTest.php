<?php

namespace Tests\Feature\Affiliate;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Services\Suggestions\PropertyManagementSuggestionStrategy;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * The property-sales suggestion rules, tested purely — leads are built in memory
 * (no DB) and the strategy reads only their loaded state. Locks the extracted
 * behaviour so the fat-command → service refactor is safe.
 */
class SuggestionRuleEngineTest extends TestCase
{
    private function lead(array $attrs, ?Collection $activities = null): Lead
    {
        $lead = (new Lead())->forceFill($attrs);
        $lead->setRelation('company', null);
        $lead->setRelation('activities', $activities ?? collect());

        return $lead;
    }

    /** @return \App\Services\Suggestions\SuggestionCandidate[] */
    private function candidates(Lead $lead): array
    {
        return (new PropertyManagementSuggestionStrategy())->candidatesFor($lead, now());
    }

    public function test_hot_active_idle_lead_gets_a_high_priority_call(): void
    {
        $c = $this->candidates($this->lead([
            'status' => 'active', 'temperature' => 'hot',
            'last_activity_at' => now()->subHours(50),
        ]));

        $this->assertCount(1, $c);
        $this->assertSame('call', $c[0]->actionType);
        $this->assertSame('high', $c[0]->priority);
    }

    public function test_recently_active_lead_gets_nothing(): void
    {
        $c = $this->candidates($this->lead([
            'status' => 'active', 'temperature' => 'hot',
            'last_activity_at' => now()->subHours(2), // under the 48h idle threshold
        ]));

        $this->assertCount(0, $c);
    }

    public function test_demo_in_20_hours_gets_an_email_reminder(): void
    {
        // 20h sits safely in the (12, 24] band — avoids the hour-truncation boundary.
        $c = $this->candidates($this->lead([
            'status' => 'demo_scheduled',
            'demo_scheduled_at' => now()->addHours(20),
            'last_activity_at' => now(),
        ]));

        $this->assertCount(1, $c);
        $this->assertSame('email', $c[0]->actionType);
        $this->assertSame('reminder', $c[0]->category);
    }

    /**
     * A self-serve guided-demo link has nothing for the affiliate to "confirm" or join — the
     * reminder copy should nudge the PROSPECT to open it, not read like a two-sided appointment.
     * No demo_meeting_link set here == the default (prefilled guided link) case.
     */
    public function test_demo_reminder_with_no_meeting_link_uses_self_serve_wording(): void
    {
        $c = $this->candidates($this->lead([
            'status' => 'demo_scheduled',
            'demo_scheduled_at' => now()->addMinutes(90), // 1.5h: safely inside (0,2], avoids the hour-truncation boundary
            'last_activity_at' => now(),
        ]));

        $this->assertCount(1, $c);
        $this->assertStringContainsString('opens in 2 hours', $c[0]->message);
        $this->assertStringNotContainsString('Call(recommended) to confirm', $c[0]->message);
    }

    public function test_demo_reminder_with_our_own_guided_link_uses_self_serve_wording(): void
    {
        $c = $this->candidates($this->lead([
            'status' => 'demo_scheduled',
            'demo_scheduled_at' => now()->addMinutes(90), // 1.5h: safely inside (0,2], avoids the hour-truncation boundary
            'last_activity_at' => now(),
            'demo_meeting_link' => 'https://centresidence.com/demo?ref=AMINA10&lead=42',
        ]));

        $this->assertCount(1, $c);
        $this->assertStringContainsString('opens in 2 hours', $c[0]->message);
    }

    /** An external Zoom/Meet link means the affiliate must show up too — "join"/"confirm" wording. */
    public function test_demo_reminder_with_a_live_meeting_link_uses_join_wording(): void
    {
        $c = $this->candidates($this->lead([
            'status' => 'demo_scheduled',
            'demo_scheduled_at' => now()->addMinutes(90), // 1.5h: safely inside (0,2], avoids the hour-truncation boundary
            'last_activity_at' => now(),
            'demo_meeting_link' => 'https://meet.google.com/abc-defg-hij',
        ]));

        $this->assertCount(1, $c);
        $this->assertStringContainsString('Call(recommended) to confirm', $c[0]->message);
        $this->assertStringNotContainsString('opens in', $c[0]->message);
    }

    public function test_converted_lead_without_recent_checkin_gets_retention(): void
    {
        $c = $this->candidates($this->lead([
            'status' => 'converted', 'temperature' => 'warm',
            'updated_at' => now()->subDays(40),
        ]));

        $this->assertCount(1, $c);
        $this->assertSame('retention', $c[0]->category);
    }

    public function test_trial_expired_activity_triggers_an_urgent_call(): void
    {
        $activity = new LeadActivity();
        $activity->type = 'trial_expired';
        $activity->created_at = now()->subDay();

        $c = $this->candidates($this->lead([
            'status' => 'active', 'temperature' => 'cold',
            'last_activity_at' => now(), // keeps the ACTIVE rule from firing
        ], collect([$activity])));

        $this->assertCount(1, $c);
        $this->assertSame('trial_expired', $c[0]->category);
        $this->assertSame('high', $c[0]->priority);
    }

    public function test_demo_completed_lead_that_also_watched_the_demo_gets_one_suggestion_not_two(): void
    {
        // Both branches used to fire for this lead (status demo_completed AND a demo_viewed
        // activity), producing two near-identical Call cards. The demo_completed branch owns the
        // stage, so only ITS suggestion should appear.
        $viewed = new LeadActivity();
        $viewed->type = 'demo_viewed';
        $viewed->created_at = now()->subHours(30);

        $c = $this->candidates($this->lead([
            'status' => 'demo_completed', 'temperature' => 'hot',
            'last_activity_at' => now()->subHours(20), // >12h, so the demo_completed branch fires
        ], collect([$viewed])));

        $demoComplete = array_filter($c, fn ($x) => $x->category === 'demo_complete');
        $this->assertCount(1, $demoComplete);
        $this->assertStringContainsString('set them up on Free', array_values($demoComplete)[0]->message);
        $this->assertStringNotContainsString('watched your demo', array_values($demoComplete)[0]->message);
    }

    public function test_viewed_demo_before_demo_is_marked_complete_still_nudges(): void
    {
        // A prospect who self-watched the guided demo while the affiliate hasn't yet moved the
        // lead to demo_completed SHOULD still get the "watched your demo" nudge.
        $viewed = new LeadActivity();
        $viewed->type = 'demo_viewed';
        $viewed->created_at = now()->subHours(30);

        $c = $this->candidates($this->lead([
            'status' => 'active', 'temperature' => 'hot',
            'last_activity_at' => now(), // keeps the ACTIVE intro rule from firing
        ], collect([$viewed])));

        $this->assertCount(1, $c);
        $this->assertStringContainsString('watched your demo', $c[0]->message);
    }
}
