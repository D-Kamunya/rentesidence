<?php

use App\Http\Controllers\Admin\CurrencyController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\LanguageController;
use App\Http\Controllers\Admin\MailController;
use App\Http\Controllers\Admin\OwnerController;
use App\Http\Controllers\Admin\DemoPrepController;
use App\Http\Controllers\Admin\AffiliateController;
use App\Http\Controllers\Admin\AcademyAdminController;
use App\Http\Controllers\Admin\AffiliateLeadsController;
use App\Http\Controllers\Admin\MarketingMaterialController;
use App\Http\Controllers\Admin\ActionTemplateController;
use App\Http\Controllers\Admin\AdminLeadSuggestionController;
use App\Http\Controllers\Admin\AdminMarketplaceController;
use App\Http\Controllers\Admin\ProductCategoryController;
use App\Http\Controllers\Admin\AdminKnowledgeBaseController;
use App\Http\Controllers\Owner\OwnerWalletController;
use App\Http\Controllers\Owner\SmsCreditsController;
use App\Http\Controllers\Admin\SmsCreditsAdminController;
use App\Http\Controllers\Affiliates\AffiliateWithdrawalController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\BlogController as AdminBlogController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Artisan;

Route::group(['prefix' => 'admin', 'as' => 'admin.', 'middleware' => ['auth', 'admin']], function () {
    Route::get('/', [DashboardController::class, 'dashboard'])->name('dashboard');
    Route::get('notification', [DashboardController::class, 'notification'])->name('notification');
    // Aggregated vacancy demand pool (storefront "notify me" / House Watch captures).
    Route::get('vacancy-demand', [\App\Http\Controllers\Admin\VacancyDemandController::class, 'index'])->name('vacancy-demand');

    // Centresidence — Infrastructure & Finance OS (read-only admin visibility).
    Route::group(['prefix' => 'centresidence', 'as' => 'centresidence.'], function () {
        Route::get('/', [\App\Http\Controllers\Admin\CentresidenceController::class, 'index'])->name('index');
        Route::get('partners', [\App\Http\Controllers\Admin\CentresidenceController::class, 'partners'])->name('partners');
        Route::get('applications', [\App\Http\Controllers\Admin\CentresidenceController::class, 'applications'])->name('applications');
        Route::get('facilities', [\App\Http\Controllers\Admin\CentresidenceController::class, 'facilities'])->name('facilities');
        Route::post('facilities/{id}/confirm-disbursement', [\App\Http\Controllers\Admin\CentresidenceController::class, 'confirmDisbursement'])->name('facilities.confirm-disbursement');
        Route::post('facilities/{id}/force-disburse', [\App\Http\Controllers\Admin\CentresidenceController::class, 'forceDisburse'])->name('facilities.force-disburse');
        Route::get('remittances', [\App\Http\Controllers\Admin\CentresidenceController::class, 'remittances'])->name('remittances');
        Route::post('remittances/prepare', [\App\Http\Controllers\Admin\CentresidenceController::class, 'remittancePrepare'])->name('remittances.prepare');
        Route::post('remittances/{id}/mark-sent', [\App\Http\Controllers\Admin\CentresidenceController::class, 'remittanceMarkSent'])->name('remittances.mark-sent');
        Route::get('defaults', [\App\Http\Controllers\Admin\CentresidenceController::class, 'defaults'])->name('defaults');
        // Field-study / custom-install survey queue (e.g. reticulated gas) + quotation entry.
        Route::get('field-studies', [\App\Http\Controllers\Admin\CentresidenceController::class, 'fieldStudies'])->name('field-studies');
        Route::post('field-studies/{id}/quote', [\App\Http\Controllers\Admin\CentresidenceController::class, 'recordQuote'])->name('field-studies.quote');
        Route::get('revenue', [\App\Http\Controllers\Admin\CentresidenceController::class, 'revenue'])->name('revenue');
        Route::get('modules', [\App\Http\Controllers\Admin\CentresidenceController::class, 'modules'])->name('modules');
        Route::get('modules/{id}/edit', [\App\Http\Controllers\Admin\CentresidenceController::class, 'moduleEdit'])->name('modules.edit');
        Route::put('modules/{id}', [\App\Http\Controllers\Admin\CentresidenceController::class, 'moduleUpdate'])->name('modules.update');
        Route::post('modules/{module}/cost-components', [\App\Http\Controllers\Admin\CentresidenceController::class, 'costComponentStore'])->name('modules.cost-components.store');
        Route::put('cost-components/{id}', [\App\Http\Controllers\Admin\CentresidenceController::class, 'costComponentUpdate'])->name('cost-components.update');
        Route::delete('cost-components/{id}', [\App\Http\Controllers\Admin\CentresidenceController::class, 'costComponentDestroy'])->name('cost-components.destroy');
        Route::get('self-financed', [\App\Http\Controllers\Admin\CentresidenceController::class, 'selfFinanced'])->name('self-financed');
        Route::get('deploy', [\App\Http\Controllers\Admin\CentresidenceController::class, 'deployForm'])->name('deploy');
        Route::post('deploy', [\App\Http\Controllers\Admin\CentresidenceController::class, 'deployStore'])->name('deploy.store');
        Route::get('devices', [\App\Http\Controllers\Admin\CentresidenceController::class, 'devices'])->name('devices');
        Route::put('devices/{id}', [\App\Http\Controllers\Admin\CentresidenceController::class, 'deviceUpdate'])->name('devices.update');
        Route::post('gateways', [\App\Http\Controllers\Admin\CentresidenceController::class, 'gatewayStore'])->name('gateways.store');
        Route::put('gateways/{id}', [\App\Http\Controllers\Admin\CentresidenceController::class, 'gatewayUpdate'])->name('gateways.update');
        Route::post('partners', [\App\Http\Controllers\Admin\CentresidenceController::class, 'partnerStore'])->name('partners.store');
        Route::put('partners/{id}/fees', [\App\Http\Controllers\Admin\CentresidenceController::class, 'partnerFees'])->name('partners.fees');
        Route::get('infrastructure', [\App\Http\Controllers\Admin\CentresidenceController::class, 'infrastructure'])->name('infrastructure');
        Route::get('integrations', [\App\Http\Controllers\Admin\CentresidenceController::class, 'integrations'])->name('integrations');
        Route::post('integrations', [\App\Http\Controllers\Admin\CentresidenceController::class, 'integrationsSave'])->name('integrations.save');
    });
    // Academy landing (modules index)
    Route::get('academy', [AcademyAdminController::class, 'index'])->name('academy.index');
    // Modules CRUD
    Route::get('academy/create', [AcademyAdminController::class, 'create'])->name('academy.create');
    Route::post('academy', [AcademyAdminController::class, 'store'])->name('academy.store');
    Route::get('academy/{academy}/edit', [AcademyAdminController::class, 'edit'])->name('academy.edit');
    Route::put('academy/{academy}', [AcademyAdminController::class, 'update'])->name('academy.update');
    Route::delete('academy/{academy}', [AcademyAdminController::class, 'destroy'])->name('academy.destroy');
    // Questions
    Route::get('academy/{module}/questions', [AcademyAdminController::class, 'questions'])->name('academy.questions');
    Route::get('academy/{module}/questions/create', [AcademyAdminController::class, 'createQuestion'])->name('academy.questions.create');
    Route::post('academy/{module}/questions', [AcademyAdminController::class, 'storeQuestion'])->name('academy.questions.store');
    Route::get('academy/questions/{question}/edit', [AcademyAdminController::class, 'editQuestion'])->name('academy.questions.edit');
    Route::put('academy/questions/{question}', [AcademyAdminController::class, 'updateQuestion'])->name('academy.questions.update');
    Route::delete('academy/questions/{question}', [AcademyAdminController::class, 'destroyQuestion'])->name('academy.questions.destroy');
    Route::delete('academy/options/{option}', [AcademyAdminController::class, 'destroyOption'])->name('academy.options.destroy');
    // Affiliate performance
    Route::get('/affiliates/performance', [AcademyAdminController::class, 'affiliatesPerformance'])->name('affiliates.performance');
    // Reset failed module
    Route::post('/affiliate/admin/reset-module/{affiliate}/{module}', [AcademyAdminController::class, 'resetAffiliateModule'])->name('reset-module');
    // Leads overview — one row per affiliate (index page)
    Route::get('/leads', [AffiliateLeadsController::class, 'index']) ->name('leads.index');
    // One affiliate's leads (drill-down). Registered BEFORE /leads/{lead} so it isn't shadowed.
    Route::get('/leads/affiliate/{affiliate}', [AffiliateLeadsController::class, 'affiliateLeads'])->name('leads.affiliate');
    // Single lead view (details page)
    Route::get('/leads/{lead}', [AffiliateLeadsController::class, 'show'])->name('leads.show');
    // Approve conversion → starts trial
    Route::post('/leads/{lead}/approve', [AffiliateLeadsController::class, 'approveTrial']) ->name('leads.approve');
    // Reject conversion
    Route::post('/leads/{lead}/reject', [AffiliateLeadsController::class, 'rejectTrial']) ->name('leads.reject');
    // Marketing Materials CRUD
    Route::get('/materials', [MarketingMaterialController::class, 'index'])->name('materials.index');
    Route::get('/materials/create', [MarketingMaterialController::class, 'create'])->name('materials.create');
    Route::post('/materials', [MarketingMaterialController::class, 'store'])->name('materials.store');
    Route::get('/materials/{id}/edit', [MarketingMaterialController::class, 'edit'])->name('materials.edit');
    Route::put('/materials/{id}', [MarketingMaterialController::class, 'update'])->name('materials.update');
    Route::delete('/materials/{id}', [MarketingMaterialController::class, 'destroy'])->name('materials.destroy');
    // Marketing Templates CRUD
    Route::get('/templates', [ActionTemplateController::class, 'index'])->name('templates.index');
    Route::get('/templates/create', [ActionTemplateController::class, 'create'])->name('templates.create');
    Route::post('/templates', [ActionTemplateController::class, 'store'])->name('templates.store');
    Route::get('/templates/{id}/edit', [ActionTemplateController::class, 'edit'])->name('templates.edit');
    Route::put('/templates/{id}', [ActionTemplateController::class, 'update'])->name('templates.update');
    Route::delete('/templates/{id}', [ActionTemplateController::class, 'destroy'])->name('templates.destroy');
    // Demo Prep Settings
    Route::get('/demo-prep', [DemoPrepController::class, 'index'])->name('demo_prep.index');
    Route::post('/demo-prep/sections', [DemoPrepController::class, 'store'])->name('demo_prep.sections.store');
    Route::get('/demo-prep/sections/{id}/edit', [DemoPrepController::class, 'edit'])->name('demo_prep.sections.edit');
    Route::put('/demo-prep/sections/{id}', [DemoPrepController::class, 'update'])->name('demo_prep.sections.update');
    Route::delete('/demo-prep/sections/{id}', [DemoPrepController::class, 'destroy'])->name('demo_prep.sections.destroy');
    // Admin-issued tracked demo links
    Route::get('/demo-invites', [\App\Http\Controllers\Admin\DemoInviteController::class, 'index'])->name('demo_invites.index');
    Route::post('/demo-invites', [\App\Http\Controllers\Admin\DemoInviteController::class, 'store'])->name('demo_invites.store');
    Route::post('/demo-invites/{id}/revoke', [\App\Http\Controllers\Admin\DemoInviteController::class, 'revoke'])->name('demo_invites.revoke');
    Route::post('/demo-invites/{id}/restore', [\App\Http\Controllers\Admin\DemoInviteController::class, 'restore'])->name('demo_invites.restore');
    // Suggestions CRUD
    Route::get('/suggestions', [AdminLeadSuggestionController::class, 'index'])->name('suggestions.index');
    Route::get('/suggestions/lead/{lead}', [AdminLeadSuggestionController::class, 'lead'])->name('suggestions.lead');
    Route::post('/suggestions/generate', [AdminLeadSuggestionController::class, 'generate'])->name('suggestions.generate');
    Route::delete('/suggestions/{id}', [AdminLeadSuggestionController::class, 'destroy'])->name('suggestions.destroy');
    // Marketplace CRUD
    Route::get('/marketplace', [AdminMarketplaceController::class, 'index'])->name('marketplace.index');
    Route::get('/marketplace/create', [AdminMarketplaceController::class, 'create'])->name('marketplace.create');
    Route::post('/marketplace', [AdminMarketplaceController::class, 'store'])->name('marketplace.store');
    Route::get('/marketplace/{lead}', [AdminMarketplaceController::class, 'show'])->name('marketplace.show');
    Route::delete('/marketplace/{lead}', [AdminMarketplaceController::class, 'destroy'])->name('marketplace.destroy');
    // Activate/deactivate owners
    Route::post('/owner/activate/{id}', [OwnerController::class, 'activate'])->name('owner.activate');
    Route::post('/owner/deactivate/{id}', [OwnerController::class, 'deactivate'])->name('owner.deactivate');
    // Wallet actions
    Route::get('/wallet/commissions',          [OwnerWalletController::class, 'adminDashboard'])->name('wallet.commissions');
    Route::get('/wallet/owner/{wallet}',       [OwnerWalletController::class, 'adminOwnerWallet'])->name('wallet.owner');
    Route::get('/wallet/owner/{wallet}/summary', [OwnerWalletController::class, 'adminOwnerSummary'])->name('wallet.owner.summary');
    Route::post('/wallet/withdrawal/{withdrawal}/approve', [OwnerWalletController::class, 'approveWithdrawal'])->name('wallet.withdrawal.approve');
    Route::post('/wallet/withdrawal/{withdrawal}/mark-paid',[OwnerWalletController::class, 'markPaidWithdrawal'])->name('wallet.withdrawal.mark-paid');
    Route::post('/wallet/withdrawal/{withdrawal}/reject',  [OwnerWalletController::class, 'rejectWithdrawal'])->name('wallet.withdrawal.reject');
    // B2C payouts still waiting for M-Pesa's answer + the hand decision (ledger 2026-12-26).
    Route::get('/wallet/payouts-waiting', [\App\Http\Controllers\Admin\PayoutsWaitingController::class, 'index'])->name('wallet.payouts-waiting');
    Route::post('/wallet/payouts-waiting/{kind}/{id}', [\App\Http\Controllers\Admin\PayoutsWaitingController::class, 'settle'])->whereNumber('id')->name('wallet.payouts-waiting.settle');
    Route::post('/wallet/withdrawal-mode',                 [OwnerWalletController::class, 'setWithdrawalMode'])->name('wallet.withdrawal.mode');
    // Affiliate Withdrawals
    Route::get('/affiliate/withdrawals',                          [AffiliateWithdrawalController::class, 'adminIndex'])->name('affiliate.withdrawals');
    Route::post('/affiliate/withdrawal/{withdrawal}/approve',     [AffiliateWithdrawalController::class, 'approve'])->name('affiliate.withdrawal.approve');
    Route::post('/affiliate/withdrawal/{withdrawal}/reject',      [AffiliateWithdrawalController::class, 'reject'])->name('affiliate.withdrawal.reject');
    Route::get('/affiliate/{affiliate}/earnings', [AffiliateWithdrawalController::class, 'affiliateEarnings'])->name('affiliate.earnings');

    // Feature announcements — "what's new" CRUD.
    Route::group(['prefix' => 'feature-announcements', 'as' => 'feature-announcements.'], function () {
        Route::get('/', [\App\Http\Controllers\Admin\FeatureAnnouncementController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Admin\FeatureAnnouncementController::class, 'store'])->name('store');
        Route::put('{announcement}', [\App\Http\Controllers\Admin\FeatureAnnouncementController::class, 'update'])->name('update');
        Route::post('{announcement}/toggle', [\App\Http\Controllers\Admin\FeatureAnnouncementController::class, 'toggle'])->name('toggle');
        Route::delete('{announcement}', [\App\Http\Controllers\Admin\FeatureAnnouncementController::class, 'destroy'])->name('destroy');
    });

    // Support (reusable rail) — admin inbox for tickets from every account type.
    Route::group(['prefix' => 'support', 'as' => 'support.'], function () {
        Route::get('/', [\App\Http\Controllers\Admin\SupportController::class, 'index'])->name('index');
        Route::get('/{ticket}', [\App\Http\Controllers\Admin\SupportController::class, 'show'])->name('show');
        Route::post('/{ticket}/reply', [\App\Http\Controllers\Admin\SupportController::class, 'reply'])->name('reply');
        Route::post('/{ticket}/status', [\App\Http\Controllers\Admin\SupportController::class, 'updateStatus'])->name('status');
    });

    // System incidents — genuine platform failures captured by targeted hooks.
    Route::group(['prefix' => 'incidents', 'as' => 'incidents.'], function () {
        Route::get('/', [\App\Http\Controllers\Admin\SystemIncidentController::class, 'index'])->name('index');
        Route::post('/{incident}/acknowledge', [\App\Http\Controllers\Admin\SystemIncidentController::class, 'acknowledge'])->name('acknowledge');
        Route::post('/{incident}/resolve', [\App\Http\Controllers\Admin\SystemIncidentController::class, 'resolve'])->name('resolve');
    });

    // Invite-a-landlord reward payouts — admin-initiated, batched, reusing the B2C rail.
    Route::get('/referral-payouts',                       [\App\Http\Controllers\Admin\ReferralPayoutController::class, 'index'])->name('referral-payouts.index');
    Route::post('/referral-payouts/{payout}/approve',     [\App\Http\Controllers\Admin\ReferralPayoutController::class, 'approvePayout'])->name('referral-payouts.approve');
    Route::post('/referral-payouts/{payout}/reject',      [\App\Http\Controllers\Admin\ReferralPayoutController::class, 'rejectPayout'])->name('referral-payouts.reject');
    Route::post('/referral-payouts/{ownerId}/clawback',   [\App\Http\Controllers\Admin\ReferralPayoutController::class, 'clawback'])->name('referral-payouts.clawback');
    Route::post('/referral-payouts/{referralId}/create-owner', [\App\Http\Controllers\Admin\ReferralPayoutController::class, 'createOwner'])->name('referral-payouts.create-owner');

    Route::prefix('knowledge-base')->name('kb.')->group(function () {
        // Categories
        Route::get('/categories', [AdminKnowledgeBaseController::class, 'categories'])->name('categories');
        Route::post('/categories', [AdminKnowledgeBaseController::class, 'storeCategory'])->name('categories.store');
        Route::put('/categories/{category}', [AdminKnowledgeBaseController::class, 'updateCategory'])->name('categories.update');
        Route::delete('/categories/{category}', [AdminKnowledgeBaseController::class, 'destroyCategory'])->name('categories.destroy');
        
        // Articles
        Route::get('/articles', [AdminKnowledgeBaseController::class, 'articles'])->name('articles');
        Route::get('/articles/create', [AdminKnowledgeBaseController::class, 'createArticle'])->name('articles.create');
        Route::post('/articles', [AdminKnowledgeBaseController::class, 'storeArticle'])->name('articles.store');
        Route::get('/articles/{article}/edit', [AdminKnowledgeBaseController::class, 'editArticle'])->name('articles.edit');
        Route::put('/articles/{article}', [AdminKnowledgeBaseController::class, 'updateArticle'])->name('articles.update');
        Route::delete('/articles/{article}', [AdminKnowledgeBaseController::class, 'destroyArticle'])->name('articles.destroy');
    });

    // Blog management routes
    Route::prefix('blog')->name('blog.')->group(function () {
        Route::get('/dashboard', [AdminBlogController::class, 'dashboard'])->name('dashboard');
        
        // Categories
        Route::get('/categories', [AdminBlogController::class, 'categories'])->name('categories');
        Route::post('/categories', [AdminBlogController::class, 'storeCategory'])->name('categories.store');
        Route::put('/categories/{category}', [AdminBlogController::class, 'updateCategory'])->name('categories.update');
        Route::delete('/categories/{category}', [AdminBlogController::class, 'destroyCategory'])->name('categories.destroy');
        
        // Posts
        Route::get('/posts', [AdminBlogController::class, 'posts'])->name('posts');
        Route::get('/posts/create', [AdminBlogController::class, 'createPost'])->name('posts.create');
        Route::post('/posts', [AdminBlogController::class, 'storePost'])->name('posts.store');
        Route::get('/posts/{post}/edit', [AdminBlogController::class, 'editPost'])->name('posts.edit');
        Route::put('/posts/{post}', [AdminBlogController::class, 'updatePost'])->name('posts.update');
        Route::delete('/posts/{post}', [AdminBlogController::class, 'destroyPost'])->name('posts.destroy');
        
        // Comments
        Route::get('/comments', [AdminBlogController::class, 'comments'])->name('comments');
        Route::post('/comments/{comment}/approve', [AdminBlogController::class, 'approveComment'])->name('comments.approve');
        Route::post('/comments/{comment}/spam', [AdminBlogController::class, 'markCommentAsSpam'])->name('comments.spam');
        Route::delete('/comments/{comment}', [AdminBlogController::class, 'destroyComment'])->name('comments.destroy');

        // Subscribers
        Route::get('/subscribers', [AdminBlogController::class, 'subscribers'])->name('subscribers');
        // Bridge: start an outreach campaign pre-loaded with the active blog subscribers.
        Route::get('/subscribers/outreach', [AdminBlogController::class, 'subscribersToOutreach'])->name('subscribers.outreach');
        Route::delete('/subscribers/{subscriber}', [AdminBlogController::class, 'destroySubscriber'])->name('subscribers.destroy');
    });
    

    Route::prefix('sms-credits')->name('sms.credits.')->group(function () {
        Route::get('/',        [SmsCreditsAdminController::class, 'index'])->name('index');
        Route::put('/settings',[SmsCreditsAdminController::class, 'updateSettings'])->name('settings');
        Route::post('/topup',  [SmsCreditsAdminController::class, 'manualTopup'])->name('topup');
    });

    // Rental income tax (Kenya MRI) rates — KRA changes them, so they're settings, not code.
    Route::prefix('tax-settings')->name('tax.settings.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\TaxSettingsController::class, 'index'])->name('index');
        Route::put('/', [\App\Http\Controllers\Admin\TaxSettingsController::class, 'update'])->name('update');
    });

    Route::prefix('agreement-settings')->name('agreement.settings.')->group(function () {
        Route::get('/',  [\App\Http\Controllers\Admin\AgreementSettingsController::class, 'index'])->name('index');
        Route::put('/',  [\App\Http\Controllers\Admin\AgreementSettingsController::class, 'update'])->name('update');
    });

    Route::prefix('marketplace-settings')->name('marketplace.settings.')->group(function () {
        Route::get('/',  [\App\Http\Controllers\Admin\MarketplaceSettingsController::class, 'index'])->name('index');
        Route::put('/',  [\App\Http\Controllers\Admin\MarketplaceSettingsController::class, 'update'])->name('update');
    });

    Route::prefix('screening')->name('screening.')->group(function () {
        Route::get('/',                       [\App\Http\Controllers\Admin\ScreeningAdminController::class, 'index'])->name('index');
        Route::put('/settings',               [\App\Http\Controllers\Admin\ScreeningAdminController::class, 'updateSettings'])->name('settings');
        Route::put('/disputes/{dispute}',     [\App\Http\Controllers\Admin\ScreeningAdminController::class, 'updateDispute'])->name('disputes.update');
        Route::post('/recompute/{profile}',   [\App\Http\Controllers\Admin\ScreeningAdminController::class, 'recompute'])->name('recompute');
        Route::post('/rebuild',               [\App\Http\Controllers\Admin\ScreeningAdminController::class, 'rebuild'])->name('rebuild');
        Route::post('/disputes/{dispute}/notify-owners', [\App\Http\Controllers\Admin\ScreeningAdminController::class, 'notifyOwners'])->name('disputes.notify');
    });

    // Email suppression list — deliverability safety net (view/add/un-suppress).
    Route::get('email-suppressions', [\App\Http\Controllers\Admin\EmailSuppressionController::class, 'index'])->name('email-suppressions.index');
    Route::post('email-suppressions', [\App\Http\Controllers\Admin\EmailSuppressionController::class, 'store'])->name('email-suppressions.store');
    Route::post('email-suppressions/{id}/remove', [\App\Http\Controllers\Admin\EmailSuppressionController::class, 'destroy'])->name('email-suppressions.remove');

    // SMS suppression list — the SMS sibling of the above (view/add/un-suppress).
    Route::get('sms-suppressions', [\App\Http\Controllers\Admin\SmsSuppressionController::class, 'index'])->name('sms-suppressions.index');
    Route::post('sms-suppressions', [\App\Http\Controllers\Admin\SmsSuppressionController::class, 'store'])->name('sms-suppressions.store');
    Route::post('sms-suppressions/{id}/remove', [\App\Http\Controllers\Admin\SmsSuppressionController::class, 'destroy'])->name('sms-suppressions.remove');

    // Marketplace refunds — admin green-lights the B2C payout to the buyer.
    Route::get('marketplace-refunds', [\App\Http\Controllers\Admin\MarketplaceRefundController::class, 'index'])->name('marketplace.refunds');
    Route::post('marketplace-refunds/{id}/approve', [\App\Http\Controllers\Admin\MarketplaceRefundController::class, 'approve'])->name('marketplace.refunds.approve');
    Route::post('marketplace-refunds/{id}/refunded', [\App\Http\Controllers\Admin\MarketplaceRefundController::class, 'markRefunded'])->name('marketplace.refunds.refunded');
    Route::post('marketplace-refunds/{id}/decline', [\App\Http\Controllers\Admin\MarketplaceRefundController::class, 'decline'])->name('marketplace.refunds.decline');

    Route::group(['prefix' => 'owner', 'as' => 'owner.'], function () {
        Route::get('/', [OwnerController::class, 'index'])->name('index');
         // register owner
        Route::get('register', [OwnerController::class, 'owner_register_form'])->name('register.form');
        Route::post('register', [OwnerController::class, 'owner_register_store'])->name('register.store');
        // Owner detail — uptake + setup progress (numeric id = owner's user id; keeps 'register' etc. clear).
        // Website sign-ups waiting for their check before their homes go public (OwnerPublicCheck).
        Route::get('awaiting-check', [OwnerController::class, 'awaitingCheck'])->name('awaiting-check');
        Route::post('awaiting-check/setting', [OwnerController::class, 'publicCheckSetting'])->name('awaiting-check.setting');
        Route::post('{owner}/public-check', [OwnerController::class, 'verifyPublic'])->whereNumber('owner')->name('public-check');
        Route::get('{owner}', [OwnerController::class, 'show'])->whereNumber('owner')->name('show');
        // Assign / change / clear the affiliate attributed to an existing owner (prospective-only).
        Route::post('{owner}/assign-affiliate', [OwnerController::class, 'assignAffiliate'])->name('assign-affiliate');
        // Marketplace suspension (rule breaches) — audited; lifts only by an admin, never by renewal.
        Route::post('{owner}/marketplace/suspend', [OwnerController::class, 'suspendMarketplace'])->whereNumber('owner')->name('marketplace.suspend');
        Route::post('{owner}/marketplace/lift', [OwnerController::class, 'liftMarketplace'])->whereNumber('owner')->name('marketplace.lift');

    });

    Route::group(['prefix' => 'affiliates', 'as' => 'affiliates.'], function () {
        Route::get('/', [AffiliateController::class, 'index'])->name('index');
        // Team program oversight (read-only): is it working, what does it cost, anything suspicious.
        Route::get('teams', [\App\Http\Controllers\Admin\AffiliateTeamController::class, 'index'])->name('teams.index');
        Route::get('teams/{affiliate}', [\App\Http\Controllers\Admin\AffiliateTeamController::class, 'show'])->whereNumber('affiliate')->name('teams.show');
         // register affiliate
        Route::get('register', [AffiliateController::class, 'affiliate_register_form'])->name('register.form');
        Route::post('register', [AffiliateController::class, 'affiliate_register_store'])->name('register.store');
        // edit an affiliate's contact details (name/email/phone — NOT password)
        Route::get('{affiliate}/edit', [AffiliateController::class, 'edit'])->name('edit');
        Route::post('{affiliate}/update', [AffiliateController::class, 'update'])->name('update');
        // admin view of an affiliate's earnings (every affiliate, not just those who withdrew)
        Route::get('{affiliate}/earnings', [AffiliateController::class, 'earnings'])->name('earnings');
        // suspend / reinstate an affiliate
        Route::post('{affiliate}/suspend', [AffiliateController::class, 'suspend'])->name('suspend');
        Route::post('{affiliate}/reinstate', [AffiliateController::class, 'reinstate'])->name('reinstate');
        // ARCHIVE (soft delete, history kept; named `delete` for compatibility) → restore, or delete
        // permanently ONLY when the archived record has no history at all.
        Route::post('{affiliate}/delete', [AffiliateController::class, 'destroy'])->name('delete');
        Route::post('{affiliate}/restore', [AffiliateController::class, 'restore'])->name('restore');
        Route::post('{affiliate}/purge', [AffiliateController::class, 'purge'])->name('purge');

        // Prospective-affiliate applications (from the public "become an affiliate" page).
        Route::group(['prefix' => 'applications', 'as' => 'applications.'], function () {
            Route::get('/', [\App\Http\Controllers\Admin\AffiliateApplicationController::class, 'index'])->name('index');
            Route::post('invite', [\App\Http\Controllers\Admin\AffiliateApplicationController::class, 'updateInvite'])->name('invite');
            Route::post('{application}/approve', [\App\Http\Controllers\Admin\AffiliateApplicationController::class, 'approve'])->name('approve');
            Route::post('{application}/reject', [\App\Http\Controllers\Admin\AffiliateApplicationController::class, 'reject'])->name('reject');
            Route::post('{application}/delete', [\App\Http\Controllers\Admin\AffiliateApplicationController::class, 'destroy'])->name('delete');
        });
    });

    // Admin-initiated contact: start a support thread with any user (owner/affiliate/…).
    Route::post('user-message', [\App\Http\Controllers\Admin\UserMessageController::class, 'send'])->name('user.message');

    // In-system outreach campaigns (recruitment-first): paste a list, send CS-layout mail, track + auto-follow-up.
    Route::group(['prefix' => 'outreach', 'as' => 'outreach.'], function () {
        Route::get('/', [\App\Http\Controllers\Admin\OutreachController::class, 'index'])->name('index');
        Route::get('create', [\App\Http\Controllers\Admin\OutreachController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\Admin\OutreachController::class, 'store'])->name('store');
        Route::get('{campaign}', [\App\Http\Controllers\Admin\OutreachController::class, 'show'])->name('show');
        Route::post('{campaign}/recipients', [\App\Http\Controllers\Admin\OutreachController::class, 'addRecipients'])->name('recipients');
        Route::post('{campaign}/send', [\App\Http\Controllers\Admin\OutreachController::class, 'send'])->name('send');
        Route::post('{campaign}/delete', [\App\Http\Controllers\Admin\OutreachController::class, 'destroy'])->name('delete');
    });

    Route::group(['prefix' => 'language', 'as' => 'language.'], function () {
        Route::get('/', [LanguageController::class, 'index'])->name('index');
        Route::post('store', [LanguageController::class, 'store'])->name('store')->middleware('isDemo');
        Route::post('update/{id}', [LanguageController::class, 'update'])->name('update')->middleware('isDemo');
        Route::delete('delete/{id}', [LanguageController::class, 'delete'])->name('delete');

        Route::get('translate/{id}/{iso_code?}', [LanguageController::class, 'translateLanguage'])->name('translate');
        Route::get('update-translate/{id}', [LanguageController::class, 'updateTranslate'])->name('update.translate');
        Route::post('import', [LanguageController::class, 'import'])->name('import');
    });

    Route::group(['prefix' => 'setting', 'as' => 'setting.'], function () {
        Route::get('general-setting', [SettingController::class, 'generalSetting'])->name('general-setting');
        Route::post('general-settings-update', [SettingController::class, 'generalSettingUpdate'])->name('general-setting.update');
        Route::get('color-setting', [SettingController::class, 'colorSetting'])->name('color-setting');
        Route::get('smtp-setting', [SettingController::class, 'smtpSetting'])->name('smtp.setting');
        Route::get('recaptcha-setting', [SettingController::class, 'recaptchaSetting'])->name('recaptcha.setting');
        Route::get('map-box-setting', [SettingController::class, 'mapBoxSetting'])->name('map-box.setting')->middleware('isDemo');
        Route::post('general-settings-env-update', [SettingController::class, 'generalSettingEnvUpdate'])->name('general-setting-env.update');
        Route::get('sms-setting', [SettingController::class, 'smsSetting'])->name('sms.setting');
        Route::get('tenancy-setting', [SettingController::class, 'tenancySetting'])->name('tenancy.setting');
        Route::get('frontend-setting', [SettingController::class, 'frontendSetting'])->name('frontend.setting');
        Route::get('listing-setting', [SettingController::class, 'listingSetting'])->name('listing.setting');
        Route::get('marketplaceaccounts-setting', [SettingController::class, 'marketplaceAccounts'])->name('marketplaceaccounts.setting');
        Route::post('marketplaceaccounts-setting', [SettingController::class, 'saveMarketplaceAccounts'])->name('marketplaceaccounts.setting.save');
        Route::get('rentaccounts-setting', [SettingController::class, 'rentAccounts'])->name('rentaccounts.setting');
        Route::post('rentaccounts-setting', [SettingController::class, 'saveRentAccounts'])->name('rentaccounts.setting.save');
        Route::get('reminder-setting', [SettingController::class, 'reminderSetting'])->name('reminder.setting');
        Route::get('subscription-reminder-setting', [SettingController::class, 'subscriptionReminderSetting'])->name('subscription.reminder.setting');
        Route::get('cron-setting', [SettingController::class, 'cronSetting'])->name('cron.setting');
        Route::get('affiliate-setting', [SettingController::class, 'affiliateSetting'])->name('affiliate.setting');

        Route::group(['prefix' => 'currency', 'as' => 'currency.'], function () {
            Route::get('/', [CurrencyController::class, 'index'])->name('index');
            Route::post('store', [CurrencyController::class, 'store'])->name('store');
            Route::put('update/{id}', [CurrencyController::class, 'update'])->name('update');
            Route::delete('destroy/{id}', [CurrencyController::class, 'delete'])->name('destroy');
        });

        Route::get('storage-link', [SettingController::class, 'storageLink']);
        Route::get('migrate-seed', [SettingController::class, 'migrateSeed']);
        Route::get('cache-clear', [SettingController::class, 'cacheClear']);
    });

    Route::group(['prefix' => 'mail', 'as' => 'mail.'], function () {
        Route::post('test-send', [MailController::class, 'testSend'])->name('test.send');
    });


    Route::resource('product-categories', ProductCategoryController::class)->except(['show', 'create', 'edit']);

    Route::get('/cleanup', function () {
        Artisan::call('config:clear');
        Artisan::call('cache:clear');
        Artisan::call('view:clear');
        Artisan::call('route:clear');
        Artisan::call('queue:restart');

        return response()->json(['message' => 'Cleanup completed!']);

    })->name('cleanup');

    Route::get('/migrate', function () {
        Artisan::call('migrate', [
            '--force' => true,
        ]);

        return response()->json(['message' => 'Migration completed!']);

    })->name('migrate');
});
