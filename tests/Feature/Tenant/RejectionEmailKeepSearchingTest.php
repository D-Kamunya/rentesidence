<?php

namespace Tests\Feature\Tenant;

use App\Mail\LifecycleMail;
use App\Models\HouseHuntApplication;
use App\Services\TenantApplicationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The "not successful" email keeps the applicant's search going: someone without an account is
 * invited to create a free one (email pre-filled); someone with an account is sent back to search.
 */
class RejectionEmailKeepSearchingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.rej_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'rej_sqlite']);
        DB::purge('rej_sqlite');
        config(['settings' => ['send_email_status' => ACTIVE, 'app_name' => 'Centresidence'], 'mail.status' => 1, 'mail.mailers.smtp.username' => 'x']);
        Mail::fake();

        Schema::create('users', function ($t) { $t->id(); $t->string('email')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('email_templates', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); $t->string('category')->nullable(); $t->string('subject')->nullable(); $t->text('body')->nullable(); $t->unsignedTinyInteger('status')->default(1); $t->softDeletes(); $t->timestamps(); });
    }

    private function sendFor(string $email): ?LifecycleMail
    {
        $app = new HouseHuntApplication(['first_name' => 'Amina', 'last_name' => 'K', 'email' => $email]);
        $m = new \ReflectionMethod(TenantApplicationService::class, 'sendRejection');
        $m->setAccessible(true);
        $m->invoke(app(TenantApplicationService::class), 10, $app);

        $sent = null;
        Mail::assertSent(LifecycleMail::class, function ($mail) use (&$sent) { $sent = $mail; return true; });
        return $sent;
    }

    private function blocksOf(LifecycleMail $mail): string
    {
        $r = new \ReflectionObject($mail);
        foreach ($r->getProperties() as $p) {
            $p->setAccessible(true);
            $v = $p->getValue($mail);
            if (is_array($v) && isset($v['blocks'])) {
                return json_encode($v['blocks']);
            }
        }
        return '';
    }

    public function test_someone_without_an_account_is_invited_to_create_one(): void
    {
        $blocks = $this->blocksOf($this->sendFor('new@example.test'));
        $this->assertStringContainsString('Create your free account', $blocks);
        $this->assertStringContainsString('join', $blocks);
        $this->assertStringContainsString('new%40example.test', $blocks);
    }

    public function test_someone_with_an_account_is_sent_back_to_search(): void
    {
        DB::table('users')->insert(['email' => 'has@example.test']);
        $blocks = $this->blocksOf($this->sendFor('has@example.test'));
        $this->assertStringContainsString('Keep searching', $blocks);
        $this->assertStringContainsString('house-hunt', $blocks);
    }
}
