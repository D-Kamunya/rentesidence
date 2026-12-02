<?php

namespace Tests\Feature\Demo;

use App\Models\DemoInvite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Model-level lock (isolated sqlite — the full migration set has MySQL-only ALTERs). */
class DemoInviteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'demo_invite_sqlite', 'database.connections.demo_invite_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        DB::purge('demo_invite_sqlite');
        DB::setDefaultConnection('demo_invite_sqlite');
        (require base_path('database/migrations/2026_12_02_000001_create_demo_invites_table.php'))->up();
        (require base_path('database/migrations/2026_12_02_000002_add_revoked_and_expiry_to_demo_invites.php'))->up();
    }

    public function test_issue_creates_unique_unguessable_tokens_and_status_progresses(): void
    {
        $a = DemoInvite::issue(['name' => 'Acme'], 1);
        $b = DemoInvite::issue(['name' => 'Beta'], 1);

        $this->assertNotSame($a->token, $b->token);
        $this->assertSame(40, strlen($a->token));
        $this->assertSame('sent', $a->status());

        $a->forceFill(['opened_at' => now()])->save();
        $this->assertSame('opened', $a->fresh()->status());

        $a->forceFill(['completed_at' => now()])->save();
        $this->assertSame('watched', $a->fresh()->status());
        $this->assertStringContainsString('/demo/i/' . $a->token, $a->url());
    }

    public function test_revoked_and_expired_links_are_inactive_and_restore_reactivates(): void
    {
        $a = DemoInvite::issue(['name' => 'Acme'], 1);
        $this->assertTrue($a->isActive());

        $a->forceFill(['revoked_at' => now()])->save();
        $this->assertFalse($a->fresh()->isActive());
        $this->assertSame('revoked', $a->fresh()->status());

        $a->forceFill(['revoked_at' => null])->save();
        $this->assertTrue($a->fresh()->isActive());

        $a->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertFalse($a->fresh()->isActive());
        $this->assertSame('expired', $a->fresh()->status());

        $a->forceFill(['expires_at' => now()->addDay()])->save();
        $this->assertTrue($a->fresh()->isActive());
    }
}
