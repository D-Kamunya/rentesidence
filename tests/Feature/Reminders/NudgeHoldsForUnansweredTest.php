<?php

namespace Tests\Feature\Reminders;

use App\Models\SupportTicket;
use App\Models\User;
use App\Services\AffiliateEngagementService;
use App\Services\OwnerAdvisor\OwnerSetupService;
use App\Services\OwnerSetupFollowupService;
use App\Services\SupportTicketService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * An automatic nudge must never land while the person is waiting on an answer from us: it would mark
 * their thread "answered" and take the question off the admin waiting list.
 */
class NudgeHoldsForUnansweredTest extends TestCase
{
    private const ADMIN = 1, OWNER = 2, AFFILIATE = 3;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.nudge_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'nudge_sqlite']);
        DB::purge('nudge_sqlite');
        Model::unguard();
        Mail::fake();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->integer('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->text('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->tinyInteger('is_seen')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->timestamp('welcomed_at')->nullable(); $t->timestamp('setup_followup_at')->nullable(); $t->unsignedInteger('setup_followup_count')->default(0); $t->string('setup_followup_step')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('academy_status')->nullable(); $t->tinyInteger('status')->default(1); $t->timestamp('welcomed_at')->nullable(); $t->timestamp('engagement_followup_at')->nullable(); $t->unsignedInteger('engagement_followup_count')->default(0); $t->string('engagement_followup_step')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('leads', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->timestamps(); });
        Schema::create('academy_modules', function ($t) { $t->id(); $t->string('title'); $t->integer('duration_minutes')->nullable(); $t->integer('module_order')->default(0); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('affiliate_academy_progress', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->unsignedBigInteger('module_id'); $t->timestamp('completed_at')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_09_20_000001_create_support_tickets_tables.php'))->up();

        DB::table('users')->insert([
            ['id' => self::ADMIN, 'first_name' => 'Admin', 'email' => 'admin@example.test', 'role' => USER_ROLE_ADMIN],
            ['id' => self::OWNER, 'first_name' => 'Olive', 'email' => 'olive@example.test', 'role' => USER_ROLE_OWNER],
            ['id' => self::AFFILIATE, 'first_name' => 'Ada', 'email' => 'ada@example.test', 'role' => USER_ROLE_AFFILIATE],
        ]);
        DB::table('owners')->insert(['user_id' => self::OWNER, 'welcomed_at' => now()->subDays(30)]);
        DB::table('affiliates')->insert(['user_id' => self::AFFILIATE, 'academy_status' => 'in_progress', 'welcomed_at' => now()->subDays(30)]);

        $this->mock(OwnerSetupService::class)->shouldReceive('checklist')->andReturn([
            'total' => 1, 'done' => 0, 'complete' => false,
            'steps' => [['key' => 'property', 'label' => 'Add a property', 'done' => false, 'cta_url' => '/p']],
        ]);
    }

    /** @return array<string, array{0: class-string, 1: int, 2: string, 3: string}> */
    public function cadences(): array
    {
        return [
            'owner'     => [OwnerSetupFollowupService::class, self::OWNER, 'owners', 'setup_followup_count'],
            'affiliate' => [AffiliateEngagementService::class, self::AFFILIATE, 'affiliates', 'engagement_followup_count'],
        ];
    }

    private function welcome(int $userId): SupportTicket
    {
        return app(SupportTicketService::class)->adminStartConversation(User::find($userId), User::find(self::ADMIN), 'Welcome', 'Welcome aboard', false);
    }

    /** @dataProvider cadences */
    public function test_a_nudge_still_goes_out_when_nobody_is_waiting(string $service, int $userId, string $table, string $count): void
    {
        $ticket = $this->welcome($userId);

        $this->assertTrue($service::send(User::find($userId)));
        $this->assertSame(2, $ticket->replies()->count());
        $this->assertSame(1, (int) DB::table($table)->where('user_id', $userId)->value($count));
    }

    /** @dataProvider cadences */
    public function test_an_unanswered_question_holds_the_nudge_even_after_admin_opened_it_and_even_with_force(string $service, int $userId, string $table, string $count): void
    {
        $support = app(SupportTicketService::class);
        $ticket  = $this->welcome($userId);
        $support->reply($ticket, User::find($userId), 'How do I add a unit?', false);
        $support->markRead($ticket, 'admin');   // opened, not answered

        $this->assertFalse($service::send(User::find($userId)));
        $this->assertFalse($service::send(User::find($userId), true));

        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->status, 'still on the waiting list');
        $this->assertSame(2, $ticket->replies()->count());
        $this->assertSame(0, (int) DB::table($table)->where('user_id', $userId)->value($count), 'a held nudge is not used up');
    }

    /** @dataProvider cadences */
    public function test_a_question_in_a_separate_thread_also_holds_it(string $service, int $userId): void
    {
        $this->welcome($userId);
        app(SupportTicketService::class)->open(User::find($userId), ['subject' => 'Help', 'body' => 'Stuck']);

        $this->assertFalse($service::send(User::find($userId)));
    }

    /** @dataProvider cadences */
    public function test_nudges_resume_once_we_answer_or_resolve(string $service, int $userId): void
    {
        $support = app(SupportTicketService::class);
        $ticket  = $this->welcome($userId);
        $support->reply($ticket, User::find($userId), 'Thanks', false);
        $this->assertFalse($service::send(User::find($userId)));

        $support->setStatus($ticket, SupportTicket::STATUS_RESOLVED);
        $this->assertTrue($service::send(User::find($userId)));

        // Someone else's open question never holds this person's nudge.
        $other = $userId === self::OWNER ? self::AFFILIATE : self::OWNER;
        $support->open(User::find($other), ['subject' => 'Help', 'body' => 'Stuck']);
        $this->assertTrue($service::send(User::find($userId), true));
    }
}
