<?php

namespace Tests\Unit;

use App\Models\Lead;
use Tests\TestCase;

/**
 * Lead::isGuidedDemoLink() is the ONE place that decides self-serve vs live-call, shared by
 * the scheduled-demo email, the Schedule-a-Demo form default, and the lead page's demo chip
 * badge (2026-12-18, demo-schedule-link-scope). All three must agree on the same link.
 */
class LeadDemoLinkTest extends TestCase
{
    public function test_our_own_guided_demo_url_is_recognised(): void
    {
        $this->assertTrue(Lead::isGuidedDemoLink('https://centresidence.com/demo?ref=AMINA10&lead=42'));
    }

    public function test_an_external_meeting_link_is_not_guided(): void
    {
        $this->assertFalse(Lead::isGuidedDemoLink('https://meet.google.com/abc-defg-hij'));
        $this->assertFalse(Lead::isGuidedDemoLink('https://zoom.us/j/1234567890'));
    }

    public function test_null_or_empty_link_is_not_guided(): void
    {
        $this->assertFalse(Lead::isGuidedDemoLink(null));
        $this->assertFalse(Lead::isGuidedDemoLink(''));
    }
}
