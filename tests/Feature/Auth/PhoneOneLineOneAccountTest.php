<?php

namespace Tests\Feature\Auth;

use App\Exceptions\PhoneTakenException;
use App\Models\AffiliateApplication;
use App\Models\User;
use App\Rules\PhoneNotTaken;
use App\Services\TenantService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * One phone line, one account, compared as a LINE ("0712 000 111" = "+254712000111"), on every path:
 * the form rule, the save backstop, the "find this person" lookups, and the snapshot that lists old copies.
 */
class PhoneOneLineOneAccountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.pl_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['database.default' => 'pl_sqlite']);
        DB::purge('pl_sqlite');

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->string('password')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->integer('status')->default(1); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->string('verify_token')->nullable(); $t->timestamp('email_verified_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('tenants', function ($t) { $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->integer('status')->default(TENANT_STATUS_ACTIVE); $t->softDeletes(); $t->timestamps(); });
        Schema::create('affiliate_applications', function ($t) { $t->id(); $t->string('first_name'); $t->string('last_name'); $t->string('email'); $t->string('phone'); $t->string('status')->default('pending'); $t->unsignedBigInteger('converted_user_id')->nullable(); $t->softDeletes(); $t->timestamps(); });

        DB::table('users')->insert([
            ['id' => 1, 'first_name' => 'Owner', 'email' => 'owner.one@gmail.com', 'contact_number' => '0712 000 111', 'role' => USER_ROLE_OWNER],
            ['id' => 2, 'first_name' => 'Other', 'email' => 'owner.two@gmail.com', 'contact_number' => '0722000222', 'role' => USER_ROLE_OWNER],
        ]);
    }

    // ── The form rule ──────────────────────────────────────────────────────────

    public function test_the_form_rule_refuses_another_spelling_of_a_taken_line_and_lets_an_owner_keep_theirs(): void
    {
        $check = fn ($phone, $id = null) => Validator::make(['contact_number' => $phone], ['contact_number' => [new PhoneNotTaken($id)]])->passes();

        $this->assertFalse($check('+254712000111'));            // new account, same line spelled differently
        $this->assertFalse($check('254 712-000-111'));
        $this->assertTrue($check('0733000333'));                // a free line
        $this->assertTrue($check('+254712000111', 1));          // their own line, re-spelled
        $this->assertFalse($check('+254712000111', 2));         // someone else's line on an edit

        DB::table('users')->where('id', 1)->update(['deleted_at' => now()]);
        $this->assertFalse($check('0712000111'));               // a deleted account still holds it, like the old unique index
    }

    public function test_no_exact_text_phone_uniqueness_rule_is_left_anywhere(): void
    {
        $left = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'php' && str_contains(file_get_contents($f->getPathname()), "unique:users,contact_number")
                && ! str_ends_with($f->getPathname(), 'Rules/PhoneNotTaken.php')) {
                $left[] = str_replace(base_path() . '/', '', $f->getPathname());
            }
        }
        $this->assertSame([], $left, 'use new PhoneNotTaken($userId) instead of unique:users,contact_number');
    }

    // ── The save backstop ──────────────────────────────────────────────────────

    public function test_saving_a_new_account_on_a_taken_line_is_refused_whatever_path_saves_it(): void
    {
        $this->expectException(PhoneTakenException::class);
        User::create(['first_name' => 'Dup', 'contact_number' => '+254 712 000 111', 'role' => USER_ROLE_TENANT]);
    }

    public function test_an_account_cannot_be_moved_onto_someone_elses_line_but_can_keep_and_respell_its_own(): void
    {
        $two = User::find(2);
        $two->contact_number = '254712000111';
        try {
            $two->save();
            $this->fail('moved onto another account\'s line');
        } catch (PhoneTakenException $e) {
            $this->assertSame('An account already exists with this phone number.', $e->getMessage());
        }
        $this->assertSame('0722000222', DB::table('users')->where('id', 2)->value('contact_number'));

        $one = User::find(1);
        $one->contact_number = '+254712000111';                // same line, new spelling
        $one->save();
        $this->assertSame('+254712000111', DB::table('users')->where('id', 1)->value('contact_number'));
    }

    public function test_an_old_duplicate_still_saves_when_its_number_is_untouched_or_only_respelled(): void
    {
        DB::table('users')->insert(['id' => 3, 'first_name' => 'Old', 'contact_number' => '+254712000111', 'role' => USER_ROLE_TENANT]);

        $old = User::find(3);
        $old->first_name = 'Old Renamed';
        $old->save();                                          // number not touched → saves
        $old->contact_number = '0712 000 111';
        $old->save();                                          // same line → saves
        $this->assertSame('Old Renamed', DB::table('users')->where('id', 3)->value('first_name'));
    }

    // ── "Find this person" lookups ─────────────────────────────────────────────

    public function test_adding_a_tenant_finds_the_existing_person_by_line_not_by_exact_text(): void
    {
        DB::table('users')->insert(['id' => 5, 'first_name' => 'Imani', 'contact_number' => '0799 555 000', 'role' => USER_ROLE_TENANT, 'owner_user_id' => 1, 'deleted_at' => now()]);
        DB::table('tenants')->insert(['user_id' => 5, 'owner_user_id' => 1, 'status' => TENANT_STATUS_CLOSE]);
        $this->actingAs(User::find(1));
        $resolve = fn (?string $email, ?string $phone) => (fn () => $this->resolveTenantIdentity($email, $phone))->call(app(TenantService::class));

        [$relink, $err] = $resolve(null, '+254799555000');     // their own released tenant → relinked, not duplicated
        $this->assertSame(5, (int) $relink?->id);
        $this->assertNull($err);

        [$none, $err] = $resolve(null, '+254 722 000 222');    // another owner's account → neutral refusal
        $this->assertNull($none);
        $this->assertSame('An account already exists with this email or phone number.', $err);

        [$none, $err] = $resolve(null, '0700111222');          // nobody → brand new
        $this->assertSame([null, null], [$none, $err]);
    }

    public function test_approving_an_affiliate_whose_phone_is_an_owners_line_in_another_spelling_is_refused(): void
    {
        $app = AffiliateApplication::create(['first_name' => 'Wanjiru', 'last_name' => 'M', 'email' => 'wanjiru.m@gmail.com', 'phone' => '+254 722 000 222', 'status' => 'pending']);

        $res = app(\App\Http\Controllers\Admin\AffiliateApplicationController::class)->approve($app);

        $this->assertSame('An account already exists with this email or phone number.', $res->getSession()->get('error'));
        $this->assertSame(2, DB::table('users')->count());
        $this->assertSame('pending', $app->fresh()->status);
    }

    // ── The snapshot list ──────────────────────────────────────────────────────

    public function test_the_snapshot_lists_shared_lines_as_ids_and_roles_never_the_number(): void
    {
        DB::table('users')->insert([
            ['id' => 7, 'first_name' => 'T', 'contact_number' => '+254 712 000 111', 'role' => USER_ROLE_TENANT, 'deleted_at' => null],
            ['id' => 8, 'first_name' => 'Gone', 'contact_number' => '0722000222', 'role' => USER_ROLE_TENANT, 'deleted_at' => now()], // deleted: not live
        ]);

        $this->artisan('ops:snapshot')
            ->expectsOutputToContain('#1 owner + #7 tenant')
            ->expectsOutputToContain('1 shared line(s)')
            ->doesntExpectOutputToContain('712000111')->doesntExpectOutputToContain('712 000')
            ->assertExitCode(0);
    }
}
