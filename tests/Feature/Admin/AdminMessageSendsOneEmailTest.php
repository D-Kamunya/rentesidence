<?php

namespace Tests\Feature\Admin;

use App\Mail\LifecycleMail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Admin → "Message user" used to email twice: once from the conversation, once from an extra job. */
class AdminMessageSendsOneEmailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.am_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'am_sqlite']);
        DB::purge('am_sqlite');

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->string('password')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->integer('status')->default(USER_STATUS_ACTIVE); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('support_tickets', function ($t) { $t->id(); $t->unsignedBigInteger('requester_user_id'); $t->unsignedTinyInteger('requester_role')->nullable(); $t->string('subject'); $t->string('category')->nullable(); $t->string('status')->default('open'); $t->string('priority')->default('normal'); $t->boolean('admin_unread')->default(true); $t->boolean('requester_unread')->default(false); $t->timestamp('last_reply_at')->nullable(); $t->timestamps(); $t->softDeletes(); });
        Schema::create('support_ticket_replies', function ($t) { $t->id(); $t->unsignedBigInteger('support_ticket_id'); $t->unsignedBigInteger('user_id'); $t->boolean('is_admin')->default(false); $t->text('body'); $t->timestamps(); });
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->text('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->tinyInteger('is_seen')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('languages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('code')->nullable(); $t->tinyInteger('default')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });

        DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => 1]);
        DB::table('users')->insert([
            ['id' => 1, 'first_name' => 'Admin', 'email' => 'admin@site.test', 'role' => USER_ROLE_ADMIN, 'password' => Hash::make('x')],
            ['id' => 5, 'first_name' => 'Wanjiku', 'email' => 'wanjiku.k@gmail.com', 'role' => USER_ROLE_AFFILIATE, 'password' => Hash::make('x')],
        ]);
    }

    public function test_messaging_a_user_sends_exactly_one_email(): void
    {
        Mail::fake();
        Queue::fake();

        $this->actingAs(User::find(1))
            ->post(route('admin.user.message'), ['user_id' => 5, 'subject' => 'Your payout number', 'body' => 'Please confirm it.'])
            ->assertSessionHas('success');

        Mail::assertQueued(LifecycleMail::class, 1);
        Mail::assertQueued(LifecycleMail::class, fn ($m) => $m->hasTo('wanjiku.k@gmail.com'));
        Queue::assertNothingPushed();                                            // no second mail job
        $this->assertSame(1, DB::table('support_tickets')->where('requester_user_id', 5)->count());
    }
}
