<?php

namespace Tests\Feature\Mail;

use App\Jobs\SendOwnerMailJob;
use App\Models\User;
use App\Services\SmsMail\MailService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Owner mail is paced like Admin → Affiliates → Outreach (60/hour by default, under the ~200/hour host cap) with ONE shared
 * clock across all owners, so simultaneous sends never burst past the host's hourly cap.
 */
class OwnerMailPacingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Cache::flush();
        config(['mail.status' => 1, 'mail.mailers.smtp.username' => 'smtp-user', 'settings' => []]);
    }

    private function owner(int $id): User
    {
        return (new User)->forceFill(['id' => $id, 'first_name' => 'Owner', 'last_name' => (string) $id, 'email' => "o{$id}@example.com"]);
    }

    /** @test */
    public function each_email_is_its_own_job_spaced_to_the_hourly_rate_across_owners(): void
    {
        $this->assertSame('success', MailService::sendOwnerMail(['a@x.test', 'b@x.test', 'c@x.test'], 'S', 'Hi', $this->owner(1)));
        $this->assertSame('success', MailService::sendOwnerMail(['d@x.test', 'e@x.test'], 'S', 'Hi', $this->owner(2)));

        $delays = [];
        Queue::assertPushed(SendOwnerMailJob::class, function ($job) use (&$delays) {
            $delays[] = $job->delay->getTimestamp();
            return true;
        });
        $this->assertCount(5, $delays);
        sort($delays);
        for ($i = 1; $i < 5; $i++) {
            $gap = $delays[$i] - $delays[$i - 1];
            $this->assertGreaterThanOrEqual(59, $gap, 'no two owner emails closer than 3600/60 s');
            $this->assertLessThanOrEqual(61, $gap);
        }
    }

    /** @test */
    public function the_rate_is_a_setting_not_code(): void
    {
        config(['settings.owner_mail_send_per_hour' => 30]); // getOption reads config('settings')
        MailService::sendOwnerMail(['a@x.test', 'b@x.test'], 'S', 'Hi', $this->owner(3));

        $ts = [];
        Queue::assertPushed(SendOwnerMailJob::class, function ($job) use (&$ts) { $ts[] = $job->delay->getTimestamp(); return true; });
        sort($ts);
        $this->assertEqualsWithDelta(120, $ts[1] - $ts[0], 1);
    }
}
