<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CommonController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\Listing\HouseHuntController;
use App\Http\Controllers\ProductPaymentController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\UserEmailVerifyController;
use App\Models\Language;
use App\Http\Controllers\BlogController;
use Carbon\Carbon;
use Illuminate\Support\Facades\App;
/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Auth::routes(['register' => false]);

Route::get('/local/{ln}', function ($ln) {
    $language = Language::where('code', $ln)->first();
    if (!$language) {
        $language = Language::where('default', 1)->first();
        if ($language) {
            $ln = $language->code;
        }
    }

    session(['local' => $ln]);
    Carbon::setLocale($ln);
    App::setLocale(session()->get('local'));
    return redirect()->back();
})->name('local');

Route::group(['middleware' => ['isFrontend']], function () {
    Route::get('/', [CommonController::class, 'index'])->name('frontend');
    Route::get('recurring-generate-invoice', [CommonController::class, 'generateInvoice'])->name('recurring.generate.invoice');
});

// Guided-demo sandbox — public, tokenless entry into the read-only demo owner (DemoReadonly
// guard enforces read-only once in; the guided tour auto-runs). Throttled to blunt abuse.
Route::get('demo', [\App\Http\Controllers\DemoController::class, 'enter'])->name('demo.enter')->middleware('throttle:30,1');
Route::get('demo/i/{token}', [\App\Http\Controllers\DemoController::class, 'enterInvite'])->name('demo.invite')->middleware('throttle:30,1');
Route::get('demo/exit', [\App\Http\Controllers\DemoController::class, 'exit'])->name('demo.exit');
// Engagement beacon — the guided tour pings this at ~80% viewed; records demo_viewed on the lead
// the share link carried. GET (passes the read-only guard); writes only to the affiliate's lead.
Route::get('demo/viewed', [\App\Http\Controllers\DemoController::class, 'viewed'])->name('demo.viewed');

Route::group(['middleware' => ['auth']], function () {
    Route::get('/logout', [LoginController::class, 'logout']);
    Route::group([], function () {
        Route::get('profile', [ProfileController::class, 'myProfile'])->name('profile');
        Route::post('profile', [ProfileController::class, 'profileUpdate'])->name('profile.update');
        Route::get('change-password', [ProfileController::class, 'changePassword'])->name('change-password');
        Route::post('change-password', [ProfileController::class, 'changePasswordUpdate'])->name('change-password.update');

        // One-time onboarding tours — mark a tour complete for the signed-in user (role-agnostic).
        Route::post('tour/complete', [\App\Http\Controllers\TourController::class, 'complete'])->name('tour.complete');
        Route::post('confirm-email/resend', [UserEmailVerifyController::class, 'resend'])->name('confirm-email.resend');
        Route::post('delete-my-account', [ProfileController::class, 'deleteMyAccount'])->name('delete-my-account');

        // Graduation account switch — swaps the session between a person's linked tenant and
        // affiliate accounts (self-only, resolved from the verified graduation link).
        Route::post('account/switch', [\App\Http\Controllers\AccountSwitchController::class, 'switch'])->name('account.switch');

        Route::get('notification-status/{id}/{role}', [NotificationController::class, 'status'])->name('notification.status');
        Route::post('notification/read-all', [NotificationController::class, 'readAll'])->name('notification.readAll');

        // The button in every nudge email: opens whatever the person's next step is NOW, not when we wrote.
        Route::get('next-step', \App\Http\Controllers\NextStepController::class)->name('next-step');

        // Support (reusable rail) — the requester side, shared by every account type.
        Route::group(['prefix' => 'support', 'as' => 'support.'], function () {
            Route::get('/', [\App\Http\Controllers\SupportController::class, 'index'])->name('index');
            Route::post('/', [\App\Http\Controllers\SupportController::class, 'store'])->middleware('throttle:20,60')->name('store');
            Route::get('/{ticket}', [\App\Http\Controllers\SupportController::class, 'show'])->name('show');
            Route::post('/{ticket}/reply', [\App\Http\Controllers\SupportController::class, 'reply'])->middleware('throttle:40,60')->name('reply');
            Route::post('/{ticket}/resolve', [\App\Http\Controllers\SupportController::class, 'resolve'])->name('resolve');
        });

        // Feature announcements — mark one seen (dismiss the "what's new" modal).
        Route::post('feature-announcement/{announcement}/seen', [\App\Http\Controllers\FeatureAnnouncementController::class, 'seen'])->name('feature-announcement.seen');
    });
});

Route::group(['prefix' => 'user', 'as' => 'user.'], function () {
    Route::get('email/verified/{token}', [UserEmailVerifyController::class, 'emailVerified'])->name('email.verified');
    Route::get('email/verify/{token}', [UserEmailVerifyController::class, 'emailVerify'])->name('email.verify');
});

Route::group(['prefix' => 'payment'], function () {
    // Checkout is initiated only by an authenticated tenant (the invoice / marketplace
    // pay pages). Require auth so a guest can't POST here and spawn orphan orders / hit
    // null-user errors. (The guest instant-pay flow uses the separate, throttled
    // `instant.payment.checkout`.) The verify/redirect routes below stay public by
    // design — the guest instant-pay redirect lands on them, and money effects there are
    // gated on server-side STK confirmation, not on the request being authenticated.
    Route::post('/', [PaymentController::class, 'checkout'])->middleware('auth')->name('payment.checkout');
    Route::post('/products', [ProductPaymentController::class, 'checkout'])->middleware('auth')->name('payment.products.checkout');
    Route::match(array('GET', 'POST'), 'verify', [PaymentController::class, 'verify'])->name('payment.verify');
    Route::get('verify-redirect/{type?}', [PaymentController::class, 'verifyRedirect'])->name('payment.verify.redirect');
    // Where the browser lands after a one-PIN bundle's STK: shows the outcome only; settles nothing.
    Route::match(array('GET', 'POST'), 'bundle/{bundle}/verify', [PaymentController::class, 'bundleVerify'])->whereNumber('bundle')->name('payment.bundle.verify');
    Route::match(array('GET', 'POST'), 'products/verify', [ProductPaymentController::class, 'verify'])->name('payment.products.verify');
    Route::get('products/verify-redirect/{type?}', [PaymentController::class, 'verifyRedirect'])->name('payment.products.verify.redirect');
});

// Public Blog Routes
// XML sitemap for search engines (submitted in Google Search Console).
Route::get('/sitemap.xml', [\App\Http\Controllers\SitemapController::class, 'index'])->name('sitemap');

Route::prefix('blog')->name('blog.')->group(function () {
    Route::get('/', [BlogController::class, 'index'])->name('index');
    // Static routes MUST come before the /{slug} catch-all, or they get matched as a
    // post slug (this is why unsubscribe silently 404'd before).
    Route::get('/unsubscribe', [BlogController::class, 'unsubscribe'])->name('unsubscribe');
    Route::post('/subscribe', [BlogController::class, 'subscribe'])->name('subscribe');
    Route::get('/{slug}', [BlogController::class, 'show'])->name('show');
    Route::post('/{post}/comment', [BlogController::class, 'comment'])->name('comment');
    Route::post('/{post}/like', [BlogController::class, 'like'])->name('like');
    Route::post('/{post}/share', [BlogController::class, 'share'])->name('share');
});

// Digital business card — the public /card page a printed QR resolves to (trade fairs etc.).
// ⚠️ The URL is fixed: distributed QR codes encode https://centresidence.com/card, so the path
// must stay /card even when the page is redesigned. Page: resources/views/card.blade.php.
Route::view('/card', 'card')->name('digital.card');

// Save Centresidence as a phone contact (vCard download from the card page).
Route::get('/card/contact', function () {
    $vcard = implode("\r\n", [
        'BEGIN:VCARD',
        'VERSION:3.0',
        'FN:Centresidence',
        'ORG:Centresidence',
        'TITLE:Infrastructure & Finance OS',
        'TEL;TYPE=WORK,VOICE:+254714389005',
        'EMAIL;TYPE=WORK:info@centresidence.com',
        'URL:https://centresidence.com/',
        'ADR;TYPE=WORK:;;Nairobi;;;Kenya',
        'NOTE:Real Estate. Simplified. Connected.',
        'END:VCARD',
        '',
    ]);

    return response($vcard, 200, [
        'Content-Type'        => 'text/vcard; charset=utf-8',
        'Content-Disposition' => 'attachment; filename="centresidence.vcf"',
    ]);
})->name('digital.card.contact');

// Public certificate verification — anyone holding a signed agreement certificate can
// confirm its authenticity (gated by the unguessable code, so agreements can't be enumerated).
Route::get('/agreement/verify/{code?}', [\App\Http\Controllers\Agreement\VerificationController::class, 'show'])->name('agreement.verify');
Route::post('/agreement/verify/{code}/document', [\App\Http\Controllers\Agreement\VerificationController::class, 'check'])->name('agreement.verify.document');
Route::post('/agreement/verify-by-document', [\App\Http\Controllers\Agreement\VerificationController::class, 'checkByDocument'])->name('agreement.verify.by-document');

// Claim with consent: the holder of an existing account confirms (or refuses) being linked to a landlord.
// The secret is a {token} param, so the Meta Pixel never loads here and no referrer leaves (SecretUrl).
// GET only shows the page (link scanners open links); answering is a POST.
Route::get('/account/confirm/{token}', [\App\Http\Controllers\AccountClaimController::class, 'show'])
    ->middleware('throttle:30,1')->name('account.confirm.show');
Route::post('/account/confirm/{token}', [\App\Http\Controllers\AccountClaimController::class, 'accept'])
    ->middleware('throttle:10,1')->name('account.confirm.accept');
Route::post('/account/confirm/{token}/decline', [\App\Http\Controllers\AccountClaimController::class, 'decline'])
    ->middleware('throttle:10,1')->name('account.confirm.decline');

Route::get('/get-filters', [HouseHuntController::class, 'getFiltersByType'])->name('get.filters');
Route::get('/get-cities', [HouseHuntController::class, 'getCitiesByState'])->name('get.cities');
Route::get('/house-hunt', [HouseHuntController::class, 'index'])->name('house.hunt');
Route::get('/house-hunt/view/{propertyId}', [HouseHuntController::class, 'viewProperty'])->name('house-hunt.view');
// "Already have an account? Sign in to apply": sign in, then come back to the same listing with its form open.
Route::get('/house-hunt/apply/sign-in', [HouseHuntController::class, 'signInToApply'])->name('house-hunt.apply.sign-in');

// Vacancy Storefront (Layer 1) — the owner's permanent, shareable, self-updating vacancy page.
// House Hunt scoped to one owner or one property, with a "notify me" funnel on the empty state.
// Public + token/id-addressed; the notify POST is throttled against lead-pipeline flooding.
Route::prefix('vacancies')->group(function () {
    Route::get('o/{token}', [\App\Http\Controllers\Storefront\VacancyStorefrontController::class, 'owner'])->name('storefront.owner');
    Route::get('p/{property}', [\App\Http\Controllers\Storefront\VacancyStorefrontController::class, 'property'])->whereNumber('property')->name('storefront.property');
    Route::post('notify', [\App\Http\Controllers\Storefront\VacancyStorefrontController::class, 'notify'])
        ->middleware('throttle:10,10')->name('storefront.notify');
});

// The printed property QR: a short, re-pointable code that counts the scan then opens the page.
Route::get('/p/{code}', [\App\Http\Controllers\Storefront\VacancyStorefrontController::class, 'short'])
    ->where('code', '[A-Za-z0-9]{5,12}')->middleware('throttle:120,1')->name('storefront.short');

// Invite-a-landlord funnel — public landing an invited landlord opens + the intake form.
// The submit is throttled so a leaked code can't be used to flood the lead pipeline.
Route::get('/invite/{code}', [\App\Http\Controllers\PublicReferralController::class, 'landing'])->name('referral.invite');
Route::post('/invite/{code}', [\App\Http\Controllers\PublicReferralController::class, 'submit'])
    ->middleware('throttle:8,10')
    ->name('referral.invite.submit');

// Scan-to-pay — a tenant scans the stable QR on their unit; this resolves their current unpaid rent
// invoice and hands off to the existing public instant-pay flow. Throttled (public, token-based).
Route::get('/rent/pay/{token}', [\App\Http\Controllers\ScanToPayController::class, 'resolve'])
    ->middleware('throttle:20,1')->name('scan.pay');
Route::get('/rent/pay/{token}/invoice/{invoice}', [\App\Http\Controllers\ScanToPayController::class, 'pick'])
    ->whereNumber('invoice')->middleware('throttle:30,1')->name('scan.pay.pick');

// The inside PROPERTY pay card (pay-card sitting, 2026-12-07): one re-pointable QR per property.
// Phone → we re-send the tenant's own pay link (identical reply whether or not the number matched).
Route::get('/r/{code}', [\App\Http\Controllers\PayCardController::class, 'show'])
    ->where('code', '[A-Za-z0-9]{5,12}')->middleware('throttle:60,1')->name('pay-card.show');
Route::post('/r/{code}', [\App\Http\Controllers\PayCardController::class, 'sendLink'])
    ->where('code', '[A-Za-z0-9]{5,12}')->middleware('throttle:5,1')->name('pay-card.link');
Route::get('/rent/pay-forget', [\App\Http\Controllers\PayCardController::class, 'forget'])->name('pay-card.forget');

// Affiliate "Set up on Free" — the public activation link an invited owner opens. The account is
// created only here (opening the link + setting a password = the owner's consent). The accept is
// throttled so a leaked token can't be hammered.
Route::get('/free/activate/{token}', [\App\Http\Controllers\PublicFreeInviteController::class, 'landing'])->name('free.invite');
Route::post('/free/activate/{token}', [\App\Http\Controllers\PublicFreeInviteController::class, 'accept'])
    ->middleware('throttle:8,10')
    ->name('free.invite.accept');
// Route::get('/owner/tenants/applications', function () {return view('owner.tenants.applications');})->name('owner.tenants.applications');
