<?php

namespace Tests\Feature\Frontend;

use App\Models\User;
use App\Services\OwnerOnboardingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * One public way in (user, 2026-12-26 + 2026-12-28). From the public site an owner asks through the
 * home page contact form, "getting started" preselected; the admin checks the request and creates a
 * FREE account (free-first, 2026-10-27: never a trial). /get-started is the instant sign-up for the
 * adverts only: no public page links to it, the sitemap leaves it out and search engines are told not
 * to index it. The words people see say "free account", never "free trial", because that is what they get.
 */
class OnePublicWayInTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.wayin_sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['database.default' => 'wayin_sqlite', 'settings' => ['send_email_status' => 0]]);
        DB::purge('wayin_sqlite');
        Model::unguard();
        Mail::fake();

        Schema::create('users', function ($t) { $t->id(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable(); $t->string('email')->nullable(); $t->string('contact_number')->nullable(); $t->string('password')->nullable(); $t->string('remember_token')->nullable(); $t->string('verify_token')->nullable(); $t->timestamp('email_verified_at')->nullable(); $t->unsignedTinyInteger('role')->nullable(); $t->integer('status')->default(USER_STATUS_ACTIVE); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->boolean('must_change_password')->default(false); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owners', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('affiliate_id')->nullable(); $t->integer('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('settings', function ($t) { $t->id(); $t->string('option_key')->unique(); $t->text('option_value')->nullable(); $t->timestamps(); });
        Schema::create('languages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('code')->nullable(); $t->tinyInteger('default')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('packages', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('pricing_model')->nullable(); $t->integer('status')->default(1); $t->integer('is_trail')->default(0); $t->integer('is_default')->default(0); foreach (['max_maintainer', 'max_property', 'max_unit', 'max_tenant', 'max_invoice', 'max_auto_invoice', 'ticket_support', 'notice_support', 'monthly_price', 'yearly_price', 'per_monthly_price', 'per_yearly_price', 'quantity'] as $c) { $t->integer($c)->nullable(); } $t->softDeletes(); $t->timestamps(); });
        Schema::create('owner_packages', function ($t) { $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('package_id')->nullable(); foreach (['package_type', 'pricing_model', 'name'] as $c) { $t->string($c)->nullable(); } foreach (['quantity', 'max_maintainer', 'max_property', 'max_unit', 'max_tenant', 'max_invoice', 'max_auto_invoice', 'ticket_support', 'notice_support', 'monthly_price', 'yearly_price', 'per_monthly_price', 'per_yearly_price', 'order_id', 'is_trail', 'status'] as $c) { $t->integer($c)->nullable(); } $t->dateTime('start_date')->nullable(); $t->dateTime('end_date')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('owner_credit_transactions', function ($t) { $t->id(); $t->string('bucket'); $t->unsignedBigInteger('owner_user_id'); foreach (['type', 'reference', 'payment_id', 'description', 'status'] as $c) { $t->string($c)->nullable(); } foreach (['quantity', 'balance_before', 'balance_after'] as $c) { $t->integer($c)->default(0); } $t->decimal('amount_paid', 12, 2)->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamps(); });
        Schema::create('gateways', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id'); foreach (['title', 'slug', 'image', 'url', 'key', 'secret'] as $c) { $t->string($c)->nullable(); } $t->integer('status')->nullable(); $t->integer('mode')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('gateway_currencies', function ($t) { $t->id(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->unsignedBigInteger('gateway_id')->nullable(); $t->string('currency')->nullable(); $t->decimal('conversion_rate', 12, 2)->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('currencies', function ($t) { $t->id(); $t->string('currency_code')->nullable(); $t->string('symbol')->nullable(); $t->string('currency_placement')->nullable(); $t->string('current_currency')->nullable(); $t->softDeletes(); $t->timestamps(); });
        foreach (['invoice_types' => ['tax'], 'maintenance_issues' => [], 'ticket_topics' => [], 'kyc_configs' => ['details', 'is_both', 'tenant_id']] as $table => $extra) {
            Schema::create($table, function ($t) use ($extra) { $t->id(); $t->string('name')->nullable(); $t->unsignedBigInteger('owner_user_id')->nullable(); $t->integer('status')->default(1); $t->boolean('is_default')->default(false); foreach ($extra as $c) { $t->string($c)->nullable(); } $t->softDeletes(); $t->timestamps(); });
        }
        Schema::create('notifications', function ($t) { $t->id(); $t->string('title')->nullable(); $t->text('body')->nullable(); $t->text('url')->nullable(); $t->string('image')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('sender_id')->nullable(); $t->tinyInteger('is_seen')->default(0); $t->softDeletes(); $t->timestamps(); });
        Schema::create('messages', function ($t) { $t->id(); foreach (['first_name', 'last_name', 'email', 'phone', 'subject', 'intent', 'referral_code'] as $c) { $t->string($c)->nullable(); } $t->boolean('is_view')->default(0); $t->text('message')->nullable(); $t->text('reply')->nullable(); $t->unsignedBigInteger('referral_affiliate_id')->nullable(); $t->unsignedBigInteger('owner_id')->nullable(); $t->unsignedBigInteger('lead_id')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('blog_categories', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('slug')->nullable(); $t->string('color')->nullable(); $t->integer('status')->default(1); $t->softDeletes(); $t->timestamps(); });
        Schema::create('blog_posts', function ($t) { $t->id(); $t->unsignedBigInteger('blog_category_id')->nullable(); $t->unsignedBigInteger('author_id')->nullable(); foreach (['title', 'slug', 'status', 'featured_image', 'featured_image_alt', 'meta_title', 'meta_description', 'meta_keywords'] as $c) { $t->string($c)->nullable(); } $t->text('body')->nullable(); $t->text('excerpt')->nullable(); $t->text('tags')->nullable(); $t->integer('views_count')->default(0); $t->integer('likes_count')->default(0); $t->integer('shares_count')->default(0); $t->integer('comments_count')->default(0); $t->integer('reading_time')->nullable(); $t->boolean('is_featured')->default(false); $t->boolean('allow_comments')->default(true); $t->timestamp('published_at')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('blog_comments', function ($t) { $t->id(); $t->unsignedBigInteger('blog_post_id'); $t->unsignedBigInteger('parent_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->string('status')->nullable(); $t->text('body')->nullable(); $t->softDeletes(); $t->timestamps(); });
        Schema::create('blog_post_views', function ($t) { $t->id(); $t->unsignedBigInteger('blog_post_id'); $t->string('session_id')->nullable(); $t->string('ip_address')->nullable(); $t->string('user_agent')->nullable(); $t->timestamp('viewed_at')->nullable(); $t->unsignedBigInteger('user_id')->nullable(); $t->timestamps(); });
        Schema::create('blog_post_likes', function ($t) { $t->id(); $t->unsignedBigInteger('blog_post_id'); $t->string('session_id')->nullable(); $t->string('ip_address')->nullable(); $t->timestamps(); });

        DB::table('languages')->insert(['name' => 'English', 'code' => 'en', 'default' => 1]);
        DB::table('users')->insert(['id' => 1, 'first_name' => 'Admin', 'email' => 'admin@site.test', 'role' => USER_ROLE_ADMIN, 'password' => Hash::make('secret12')]);
    }

    private function contactFormUrl(): string
    {
        return route('frontend', ['intent' => 'trial']) . '#contact-us';
    }

    // ── no public page offers the ad-only sign-up ────────────────────────────────────────────────

    public function test_no_public_view_links_to_get_started(): void
    {
        // The landing itself (resources/views/get-started.blade.php) is the only place the name may appear.
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));
        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            if (realpath($file->getPathname()) === realpath(resource_path('views/get-started.blade.php'))) {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            if (preg_match("/route\\(\\s*['\"]get-started['\"]|url\\(\\s*['\"]\\/?get-started|href=\"\\/get-started/", $src)) {
                $offenders[] = str_replace(resource_path('views') . '/', '', $file->getPathname());
            }
        }
        $this->assertSame([], $offenders, 'These views link to the ad-only /get-started: ' . implode(', ', $offenders));
    }

    public function test_about_page_sends_owners_to_the_contact_form(): void
    {
        $html = $this->get(route('about'))->assertOk()->getContent();

        $this->assertStringContainsString(e($this->contactFormUrl()), $html);
        $this->assertStringNotContainsString(route('get-started'), $html);
    }

    public function test_blog_post_card_has_one_button_to_the_contact_form(): void
    {
        DB::table('blog_categories')->insert(['id' => 1, 'name' => 'Rent', 'slug' => 'rent']);
        DB::table('blog_posts')->insert(['id' => 1, 'blog_category_id' => 1, 'author_id' => 1, 'title' => 'Collect rent on time', 'slug' => 'collect-rent', 'status' => 'published', 'body' => '<p>Body.</p>', 'excerpt' => 'x', 'tags' => '[]', 'published_at' => now()->subDay()]);

        $html = $this->get(route('blog.show', 'collect-rent'))->assertOk()->getContent();

        $this->assertStringNotContainsString(route('get-started'), $html);
        $this->assertSame(1, substr_count($html, 'class="btn-cs-start"'), 'The card has one start button.');
        $this->assertSame(0, substr_count($html, 'class="btn-cs-ask"'), 'The second "Talk to us" button is merged in.');
        $this->assertMatchesRegularExpression('/href="' . preg_quote(e($this->contactFormUrl()), '/') . '" class="btn-cs-start"/', $html);
    }

    public function test_sitemap_leaves_out_get_started(): void
    {
        $xml = $this->get(route('sitemap'))->assertOk()->getContent();

        $this->assertStringContainsString(route('about'), $xml);
        $this->assertStringNotContainsString(route('get-started'), $xml);
    }

    public function test_get_started_still_works_for_the_ad_but_is_not_indexed(): void
    {
        $html = $this->get(route('get-started'))->assertOk()->getContent();

        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
    }

    // ── the words match what they get: a free account, not a trial ─────────────────────────────────

    public function test_getting_started_enquiry_is_labelled_free_account_not_trial(): void
    {
        $this->post(route('contact.message.store'), [
            'first_name' => 'Wanjiku', 'last_name' => 'Kamau', 'email' => 'wanjiku@mailbox.co.ke',
            'phone' => '0712000111', 'message' => 'I have 12 units in Ruiru.', 'intent' => 'trial',
        ])->assertOk();

        $msg = DB::table('messages')->first();
        $this->assertSame('trial', $msg->intent, 'The stored value stays "trial" so Create account keeps working.');
        $this->assertSame('Getting started (free account)', $msg->subject);

        $bell = DB::table('notifications')->where('user_id', 1)->first();
        $this->assertSame('New sign-up enquiry', $bell->title);
        $this->assertStringNotContainsStringIgnoringCase('trial', $bell->title);
    }

    public function test_home_form_and_admin_page_never_promise_a_trial(): void
    {
        $home = file_get_contents(resource_path('views/saas/frontend/index.blade.php'));
        $this->assertStringContainsString("__('Getting started (free account)')", $home);
        $this->assertStringNotContainsString('free trial', $home);

        $admin = file_get_contents(resource_path('views/saas/admin/message.blade.php'));
        $this->assertStringContainsString('creates a Free account', $admin);
        $this->assertStringNotContainsString("__('Trial enquiry", $admin);
    }

    public function test_an_account_made_from_an_enquiry_is_on_free_not_a_trial(): void
    {
        DB::table('packages')->insert([
            ['id' => 1, 'name' => 'Trial', 'pricing_model' => 'free', 'is_trail' => ACTIVE, 'is_default' => 1, 'status' => ACTIVE],
            ['id' => 2, 'name' => 'Free', 'pricing_model' => 'free', 'is_trail' => 0, 'is_default' => 0, 'status' => ACTIVE],
        ]);

        $made = app(OwnerOnboardingService::class)->create(['first_name' => 'Wanjiku', 'last_name' => 'Kamau', 'email' => 'wanjiku@mailbox.co.ke', 'phone' => '0712000111']);

        $plan = DB::table('owner_packages')->where('user_id', $made['user']->id)->where('status', ACTIVE)->first();
        $this->assertNotNull($plan);
        $this->assertSame(2, (int) $plan->package_id, 'Free plan, not the trial.');
        $this->assertNotEquals(ACTIVE, (int) $plan->is_trail);
        $this->assertInstanceOf(User::class, $made['user']);
    }
}
