<?php

namespace Tests\Feature\Support;

use App\Models\Affiliate;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\AffiliateEngagementService;
use App\Services\OwnerSetupFollowupService;
use App\Services\SupportTicketService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** support:tidy-old-nudges takes out the old automatic repeats and nothing else. */
class TidyOldNudgesTest extends TestCase
{
    private const ADMIN = 1, OWNER = 2, AFFILIATE = 3;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.tidy_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false,
        ]]);
        config(['database.default' => 'tidy_sqlite']);
        DB::purge('tidy_sqlite');
        Model::unguard();
        Mail::fake();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->integer('status')->default(USER_STATUS_ACTIVE); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->text('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->tinyInteger('is_seen')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliates', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->string('academy_status')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('academy_modules', function ($t) { $t->id(); $t->string('title'); $t->integer('duration_minutes')->nullable(); $t->integer('module_order')->default(0); $t->boolean('is_active')->default(true); $t->timestamps(); });
        Schema::create('affiliate_academy_progress', function ($t) { $t->id(); $t->unsignedBigInteger('affiliate_id'); $t->unsignedBigInteger('module_id'); $t->timestamp('completed_at')->nullable(); $t->timestamps(); });
        (require database_path('migrations/2026_09_20_000001_create_support_tickets_tables.php'))->up();

        DB::table('users')->insert([
            ['id' => self::ADMIN, 'first_name' => 'Admin', 'last_name' => 'A', 'email' => 'admin@site.test', 'role' => USER_ROLE_ADMIN],
            ['id' => self::OWNER, 'first_name' => 'Olive', 'last_name' => 'Otieno', 'email' => 'olive@site.test', 'role' => USER_ROLE_OWNER],
            ['id' => self::AFFILIATE, 'first_name' => 'Ada', 'last_name' => 'Achieng', 'email' => 'ada@site.test', 'role' => USER_ROLE_AFFILIATE],
        ]);
        DB::table('affiliates')->insert(['id' => 9, 'user_id' => self::AFFILIATE, 'academy_status' => 'in_progress']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->copies());
        parent::tearDown();
    }

    private function copies(): array
    {
        return glob(storage_path('app/old-nudges-2019-*.json')); // every test that deletes travels to 2019
    }

    /** Word for word what the old services sent. */
    private function oldNudges(): array
    {
        return [
            "Olive, just checking in. 👋\n\nI noticed you haven't quite finished setting up your Centresidence account yet, and I didn't want you to get stuck.\n\nThe first step is adding your property.",
            "Olive, still here to help. 🙌\n\nYou're nearly set up on Centresidence — I'd hate for you to miss out on collecting rent over one quick step.\n\nThe first step is adding your property.",
            "Olive, checking in. 👋\n\nYou're all set up on Centresidence — nice work. But I noticed you haven't billed any rent yet.",
            "Olive, still here for you. 🙌\n\nYou're fully set up on Centresidence but still not collecting — let's fix that.",
            "Ada, just checking in. 👋\n\nYou signed up to earn with Centresidence and I didn't want you to get stuck on the way there.",
            "Ada, still here to help you earn. 🙌\n\nYou're close — I'd hate for you to leave money on the table over one step.",
        ];
    }

    private function thread(int $userId = self::OWNER, string $first = 'Olive, welcome to Centresidence'): SupportTicket
    {
        return app(SupportTicketService::class)->adminStartConversation(User::find($userId), User::find(self::ADMIN), 'Welcome', $first, false);
    }

    private function say(SupportTicket $ticket, string $body, bool $admin = true): void
    {
        $this->travel(1)->days();
        app(SupportTicketService::class)->reply($ticket, User::find($admin ? self::ADMIN : $ticket->requester_user_id), $body, $admin);
    }

    private function bodies(SupportTicket $ticket): array
    {
        return DB::table('support_ticket_replies')->where('support_ticket_id', $ticket->id)->orderBy('id')->pluck('body')->all();
    }

    private function tidy()
    {
        return $this->artisan('support:tidy-old-nudges', ['--delete' => true, '--yes' => true]);
    }

    public function test_old_repeats_go_and_the_welcome_and_typed_messages_stay(): void
    {
        $this->travelTo('2019-12-01 10:45:00');
        $ticket = $this->thread();
        foreach ($this->oldNudges() as $body) {
            $this->say($ticket, $body);
        }
        $this->say($ticket, 'Olive, just checking in. Did the water bill get sorted?');
        $typedAt = now()->toDateTimeString();
        $this->say($ticket, $this->oldNudges()[1]);

        $this->tidy()->assertSuccessful();

        $this->assertSame(['Olive, welcome to Centresidence', 'Olive, just checking in. Did the water bill get sorted?'], $this->bodies($ticket));
        $this->assertSame($typedAt, $ticket->fresh()->last_reply_at->toDateTimeString());
        $this->assertSame(2, DB::table('notifications')->where('user_id', self::OWNER)->count(), 'the bell keeps the welcome and the typed message');

        $this->assertCount(1, $this->copies());
        $this->assertSame([...$this->oldNudges(), $this->oldNudges()[1]], array_column(json_decode(file_get_contents($this->copies()[0]), true), 'body'));
    }

    public function test_a_preview_or_a_no_changes_nothing(): void
    {
        $this->travelTo('2019-12-01 10:45:00');
        $ticket = $this->thread();
        $this->say($ticket, $this->oldNudges()[0]);

        $this->artisan('support:tidy-old-nudges')->expectsOutputToContain('Preview only')->assertSuccessful();
        $this->artisan('support:tidy-old-nudges', ['--delete' => true])->expectsConfirmation('Remove these 1 message(s)? A copy is saved first.', 'no')->assertSuccessful();

        $this->assertCount(2, $this->bodies($ticket));
        $this->assertSame(2, DB::table('notifications')->count());
        $this->assertSame([], $this->copies());
    }

    public function test_a_conversation_the_person_wrote_in_is_left_whole(): void
    {
        $this->travelTo('2019-12-01 10:45:00');
        $theirs = $this->thread();
        $this->say($theirs, $this->oldNudges()[0]);
        $this->say($theirs, 'I need help with units', false);
        $this->say($theirs, $this->oldNudges()[1]);

        $this->tidy()->expectsOutputToContain('Left alone, they wrote to us')->assertSuccessful();

        $this->assertCount(4, $this->bodies($theirs));
    }

    public function test_someone_who_writes_while_the_question_is_on_screen_is_left_alone(): void
    {
        $this->travelTo('2019-12-01 10:45:00');
        $ticket = $this->thread();
        $this->say($ticket, $this->oldNudges()[0]);

        // Between the list and the delete: the copy is saved, then the person's message lands first.
        $wrote = false;
        DB::listen(function ($query) use (&$wrote, $ticket) {
            if (! $wrote && $this->copies()) {
                $wrote = true;
                DB::table('support_ticket_replies')->insert(['support_ticket_id' => $ticket->id, 'user_id' => self::OWNER, 'is_admin' => false, 'body' => 'hello?']);
            }
        });
        $this->tidy()->assertSuccessful();

        $this->assertTrue($wrote);
        $this->assertCount(3, $this->bodies($ticket));
    }

    public function test_the_first_message_stays_even_when_it_was_an_old_nudge(): void
    {
        $this->travelTo('2019-12-01 10:45:00');
        $ticket = $this->thread(self::AFFILIATE, $this->oldNudges()[4]);
        $this->say($ticket, $this->oldNudges()[5]);

        $this->tidy()->assertSuccessful();

        $this->assertSame([$this->oldNudges()[4]], $this->bodies($ticket), 'emails already sent link to this conversation');
    }

    public function test_none_of_the_new_messages_is_taken_for_an_old_one(): void
    {
        $owner = new \ReflectionMethod(OwnerSetupFollowupService::class, 'copy');
        $aff   = new \ReflectionMethod(AffiliateEngagementService::class, 'copy');
        $owner->setAccessible(true);
        $aff->setAccessible(true);
        $this->travelTo('2019-12-01 10:45:00');
        $ticket = $this->thread();
        foreach (['confirm', 'property', 'units', 'deposit', 'tenant', 'getpaid', 'recurring', 'transact'] as $key) {
            foreach ($owner->invoke(null, ['key' => $key, 'partial' => false]) as $copy) {
                $this->say($ticket, "Hi Olive,\n\n" . $copy['text']);
            }
        }
        foreach (['academy', 'first_lead', 'certify', 'convert'] as $stage) {
            foreach ($aff->invoke(null, $stage, Affiliate::first()) as $copy) {
                $this->say($ticket, "Hi Ada,\n\n" . $copy['text']);
            }
        }

        $this->tidy()->expectsOutputToContain('No old automatic messages')->assertSuccessful();
        $this->assertCount(37, $this->bodies($ticket));
    }
}
