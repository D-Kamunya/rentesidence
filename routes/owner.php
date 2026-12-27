<?php

use App\Http\Controllers\Owner\DashboardController;
use App\Http\Controllers\Owner\DepositController;
use App\Http\Controllers\Owner\DocumentController;
use App\Http\Controllers\Owner\ExpenseController;
use App\Http\Controllers\Owner\ExpenseTypeController;
use App\Http\Controllers\Owner\GatewayController;
use App\Http\Controllers\Owner\InformationController;
use App\Http\Controllers\Owner\InvoiceController;
use App\Http\Controllers\Owner\ProductOrderController;
use App\Http\Controllers\Owner\InvoiceRecurringController;
use App\Http\Controllers\Owner\InvoiceTypeController;
use App\Http\Controllers\Owner\KycConfigController;
use App\Http\Controllers\Owner\LocationController;
use App\Http\Controllers\Owner\MaintainerController;
use App\Http\Controllers\Owner\MaintenanceIssueController;
use App\Http\Controllers\Owner\MaintenanceRequestController;
use App\Http\Controllers\Owner\NoticeBoardController;
use App\Http\Controllers\Owner\PropertyController;
use App\Http\Controllers\Owner\ReportController;
use App\Http\Controllers\Owner\SettingController;
use App\Http\Controllers\Owner\TenantController;
use App\Http\Controllers\Owner\TenantImportController;
use App\Http\Controllers\Owner\TicketController;
use App\Http\Controllers\Owner\TicketTopicController;
use App\Http\Controllers\Tenancy\DomainController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\Admin\ProductCategoryController;
use App\Http\Controllers\Owner\OwnerWalletController;
use App\Http\Controllers\Owner\SmsCreditsController;
use App\Http\Controllers\Owner\CreditTopUpController;
use App\Http\Controllers\Owner\TenantApplicationController;
use App\Http\Controllers\Owner\OwnerKnowledgeBaseController;
use App\Http\Controllers\Owner\TermsAcceptanceController;
use Illuminate\Support\Facades\Route;

Route::get('/account/suspended', fn() => view('owner.suspended'))->name('owner.suspended');

// Terms acceptance gate — reachable by a logged-in owner WITHOUT the terms.accepted middleware
// (else redirect loop). Deliberately not behind owner.active/infra.standing so acceptance is
// always possible; the accept-gate itself is enforced on the main owner group below.
Route::group(['prefix' => 'owner', 'as' => 'owner.', 'middleware' => ['auth', 'owner']], function () {
    Route::get('accept-terms', [TermsAcceptanceController::class, 'show'])->name('terms.show');
    Route::post('accept-terms', [TermsAcceptanceController::class, 'accept'])->name('terms.accept');
});

Route::group(['prefix' => 'owner', 'as' => 'owner.', 'middleware' => ['auth', 'owner', 'owner.active', 'infra.standing', 'owner.standing', 'terms.accepted']], function () {
    Route::get('/', [DashboardController::class, 'dashboard'])->name('dashboard');
    // Owner Upgrade Advisor — dismiss/snooze a suggestion (server-side).
    Route::post('advisor/dismiss', [\App\Http\Controllers\Owner\AdvisorController::class, 'dismiss'])->name('advisor.dismiss');
    Route::get('top-search', [DashboardController::class, 'topSearch'])->name('top.search');
    Route::get('notification', [DashboardController::class, 'notification'])->name('notification');
    Route::post('tenant/resend-login', [TenantController::class, 'resendLogin'])->name('tenant.resend-login');
    Route::post('tenant/bulk-resend-logins', [TenantController::class, 'bulkResendLogins'])->name('tenant.bulk-resend-logins');
    Route::delete('unit-image/{id}', [PropertyController::class, 'deleteUnitImage'])->name('unit.image.delete');
    Route::get('/wallet',          [OwnerWalletController::class, 'index'])->name('wallet.index');
    Route::post('/wallet/withdraw',[OwnerWalletController::class, 'withdraw'])->name('wallet.withdraw');
    Route::get('wallet/rent-transaction/{transaction}', [OwnerWalletController::class, 'rentTransaction']) ->name('wallet.rent.transaction');   
    
    Route::prefix('sms-credits')->name('sms.credits.')->group(function () {
        Route::get('/',          [SmsCreditsController::class, 'index'])->name('index');
        Route::post('/retry',    [SmsCreditsController::class, 'retryOne'])->name('retry.one');
        Route::post('/retry-all',[SmsCreditsController::class, 'retryAll'])->name('retry.all');
        Route::post('/checkout', [CreditTopUpController::class, 'checkout'])->defaults('bucket', 'sms')->name('checkout');
        Route::match(['GET', 'POST'], '/verify', [CreditTopUpController::class, 'verify'])->defaults('bucket', 'sms')->name('verify');
    });

    // Tenant screening — credit-metered objective lookup on the unified `screening` bucket.
    Route::prefix('screening')->name('screening.')->group(function () {
        Route::get('/',          [\App\Http\Controllers\Owner\OwnerScreeningController::class, 'index'])->name('index');
        Route::post('/lookup',   [\App\Http\Controllers\Owner\OwnerScreeningController::class, 'lookup'])->name('lookup');
        Route::prefix('credits')->name('credits.')->group(function () {
            Route::post('/checkout', [CreditTopUpController::class, 'checkout'])->defaults('bucket', 'screening')->name('checkout');
            Route::match(['GET', 'POST'], '/verify', [CreditTopUpController::class, 'verify'])->defaults('bucket', 'screening')->name('verify');
        });
    });

    // Centresidence — infrastructure financing (distinct from the product shop).
    Route::prefix('financing')->name('financing.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Owner\FinancingController::class, 'index'])->name('index');
        Route::get('module/{moduleId}', [\App\Http\Controllers\Owner\FinancingController::class, 'module'])->name('module');
        Route::get('apply/{partnerModuleId}', [\App\Http\Controllers\Owner\FinancingController::class, 'apply'])->name('apply');
        Route::post('apply', [\App\Http\Controllers\Owner\FinancingController::class, 'store'])->name('store');
        Route::get('mine', [\App\Http\Controllers\Owner\FinancingController::class, 'mine'])->name('mine');
        Route::get('deductions', [\App\Http\Controllers\Owner\FinancingController::class, 'deductions'])->name('deductions');
        Route::post('facilities/{facilityId}/accelerate', [\App\Http\Controllers\Owner\FinancingController::class, 'accelerate'])->name('accelerate');
        Route::post('facilities/{facilityId}/settle-early', [\App\Http\Controllers\Owner\FinancingController::class, 'settleEarly'])->name('settle-early');
        // Self-financing (owner funds the module themselves — no partner).
        Route::get('self-finance/{catalogueItemId}', [\App\Http\Controllers\Owner\FinancingController::class, 'selfFinance'])->name('self-finance');
        Route::post('self-finance', [\App\Http\Controllers\Owner\FinancingController::class, 'selfFinanceStore'])->name('self-finance.store');
        // Field-study workflow — custom installs (e.g. reticulated gas) need a site survey + bespoke quote.
        Route::get('surveys', [\App\Http\Controllers\Owner\FinancingController::class, 'surveys'])->name('surveys');
        Route::post('surveys', [\App\Http\Controllers\Owner\FinancingController::class, 'requestSurvey'])->name('surveys.request');
        Route::post('surveys/{id}/proceed', [\App\Http\Controllers\Owner\FinancingController::class, 'proceedSurvey'])->name('surveys.proceed');
    });

    // Centresidence — installed devices & token economics (read-only infra visibility).
    Route::prefix('devices')->name('devices.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Owner\DeviceController::class, 'index'])->name('index');
        // Owner sets their own retail utility tariff (system-integrity floor enforced; ceiling advisory).
        Route::post('tariff', [\App\Http\Controllers\Owner\UtilityTariffController::class, 'update'])->name('tariff.update');
        Route::get('{device}', [\App\Http\Controllers\Owner\DeviceController::class, 'show'])->name('show');
    });

    // Pay the outstanding module-infrastructure bill (the way OUT of the readonly gate;
    // intentionally NOT in the gated action list).
    Route::post('infrastructure-bill/pay', [\App\Http\Controllers\Owner\InfraBillController::class, 'pay'])->name('infra-bill.pay');

    // Vacancy Storefront share hub — the owner's permanent share links + QR (owner-level +
    // per-property) and the photo-upload nudge for vacant units that have no pictures yet.
    Route::get('vacancy-share', [\App\Http\Controllers\Owner\VacancyShareController::class, 'index'])->name('vacancy.share');
    // Printable QR poster for the premises wall / gate (portfolio-level, or one property with {property}).
    Route::get('vacancy-poster/{property?}', [\App\Http\Controllers\Owner\VacancyShareController::class, 'poster'])
        ->whereNumber('property')->name('vacancy.poster');
    // "Taken? Hide" / "Show again" for one vacant unit on every public listing (self-expiring).
    // Open while paused (EnforceOwnerStanding allow-list): a paused owner can't add the tenant who
    // filled it, so hiding is how they keep their page honest.
    Route::post('vacancy-share/unit/{unit}/listing', [\App\Http\Controllers\Owner\VacancyShareController::class, 'unitListing'])
        ->whereNumber('unit')->name('vacancy.unit-listing');
    // What the property's public page says (features, rules, who to contact). Open while paused:
    // the page stays live then, so the owner must be able to keep it right and hide their number.
    Route::get('vacancy-page/{property}', [\App\Http\Controllers\Owner\VacancyShareController::class, 'pageEdit'])
        ->whereNumber('property')->name('vacancy.page.edit');
    Route::post('vacancy-page/{property}', [\App\Http\Controllers\Owner\VacancyShareController::class, 'pageUpdate'])
        ->whereNumber('property')->name('vacancy.page.update');

    Route::group(['prefix' => 'property', 'as' => 'property.'], function () {
        // Vacancy PHOTO MANAGER — mobile-first building + per-unit photo surface (the "Add photos" nudge target).
        Route::get('photos-overview', [\App\Http\Controllers\Owner\VacancyPhotoController::class, 'overview'])->name('photos-overview');
        Route::get('{property}/photos', [\App\Http\Controllers\Owner\VacancyPhotoController::class, 'index'])->whereNumber('property')->name('photos');
        Route::post('unit-images/store', [\App\Http\Controllers\Owner\VacancyPhotoController::class, 'storeUnitImages'])
            ->middleware('throttle:40,1')->name('unit-image.store');
        // Set/change the ROOM tag on an existing photo (tag bulk-uploaded photos without re-snapping).
        Route::post('unit-image/{id}/category', [\App\Http\Controllers\Owner\VacancyPhotoController::class, 'setUnitImageCategory'])
            ->whereNumber('id')->middleware('throttle:60,1')->name('unit-image.category');
        Route::post('unit-image/{id}/caption', [\App\Http\Controllers\Owner\VacancyPhotoController::class, 'setUnitImageCaption'])
            ->whereNumber('id')->middleware('throttle:60,1')->name('unit-image.caption');
        // Printable per-property tenant onboarding card (QR → get-started).
        Route::get('{property}/onboarding-card', [\App\Http\Controllers\Owner\OnboardingCardController::class, 'show'])->name('onboarding-card');
        Route::get('all-property', [PropertyController::class, 'allProperty'])->name('allProperty');
        Route::get('all-unit', [PropertyController::class, 'allUnit'])->name('allUnit');
        Route::get('own-property', [PropertyController::class, 'ownProperty'])->name('ownProperty');
        Route::get('lease-property', [PropertyController::class, 'leaseProperty'])->name('leaseProperty');
        Route::get('add', [PropertyController::class, 'add'])->name('add');
        Route::get('show/{id}', [PropertyController::class, 'show'])->name('show');
        Route::get('edit/{id}', [PropertyController::class, 'edit'])->name('edit');
        Route::delete('destroy/{id}', [PropertyController::class, 'destroy'])->name('destroy');
        Route::get('delete/{id}', [PropertyController::class, 'destroy'])->name('delete');
        Route::post('property-information/store', [PropertyController::class, 'propertyInformationStore'])->name('property-information.store');
        Route::post('location/store', [PropertyController::class, 'locationStore'])->name('location.store');
        Route::post('unit/store', [PropertyController::class, 'unitStore'])->name('unit.store');
        Route::post('unit/edit', [PropertyController::class, 'unitEdit'])->name('unit.edit');
        Route::get('unit/details/{id}', [PropertyController::class, 'unitDetails'])->name('unit.details');
        Route::delete('unit/delete/{id}', [PropertyController::class, 'unitDelete'])->name('unit.delete');
        Route::post('rent-charge/store', [PropertyController::class, 'rentChargeStore'])->name('rentCharge.store');
        Route::post('image/store/{id?}', [PropertyController::class, 'imageStore'])->name('image.store');
        Route::get('image/delete/{id}', [PropertyController::class, 'imageDelete'])->name('image.delete');
        Route::post('thumbnail-image/update/{id}', [PropertyController::class, 'thumbnailImageUpdate'])->name('thumbnailImage.update');

        Route::get('get-property-information', [PropertyController::class, 'getPropertyInformation'])->name('getPropertyInformation');
        Route::get('get-location', [PropertyController::class, 'getLocation'])->name('getLocation');
        Route::get('get-unit', [PropertyController::class, 'getUnitByPropertyId'])->name('getUnitByPropertyId');
        Route::get('get-unit-by-property-ids', [PropertyController::class, 'getUnitByPropertyIds'])->name('getUnitByPropertyIds');
        Route::get('get-rent-charge', [PropertyController::class, 'getRentCharge'])->name('getRentCharge');
        Route::get('get-property-units', [PropertyController::class, 'getPropertyUnits'])->name('getPropertyUnits');
        Route::get('get-property-with-units-by-id', [PropertyController::class, 'getPropertyWithUnitsById'])->name('getPropertyWithUnitsById');
    });

    Route::group(['prefix' => 'tenant', 'as' => 'tenant.'], function () {
        Route::get('/', [TenantController::class, 'index'])->name('index');
        Route::get('create', [TenantController::class, 'create'])->name('create');
        // Printable scan-to-pay QR card for one tenant (stick it on the unit door).
        Route::get('{tenant}/pay-card', [\App\Http\Controllers\Owner\OnboardingCardController::class, 'payCard'])->name('pay-card');
        Route::get('edit/{id}', [TenantController::class, 'edit'])->name('edit');
        // Requests to add someone who already has an account (claim with consent).
        Route::post('join-requests/{claim}/resend', [\App\Http\Controllers\Owner\TenantJoinRequestController::class, 'resend'])->name('join-request.resend');
        Route::post('join-requests/{claim}/cancel', [\App\Http\Controllers\Owner\TenantJoinRequestController::class, 'cancel'])->name('join-request.cancel');
        Route::get('join-requests/{claim}/first-invoice', [\App\Http\Controllers\Owner\TenantJoinRequestController::class, 'firstInvoicePreview'])->name('join-request.first-invoice.preview');
        Route::post('join-requests/{claim}/first-invoice', [\App\Http\Controllers\Owner\TenantJoinRequestController::class, 'firstInvoiceStore'])->name('join-request.first-invoice.store');
        // In-place unit transfer (move within the same property, no close).
        Route::get('transfer/{id}', [TenantController::class, 'transferForm'])->name('transfer');
        Route::post('transfer/{id}', [TenantController::class, 'transferStore'])->name('transfer.store');
        Route::post('store', [TenantController::class, 'store'])->name('store');
        Route::get('document/delete/{id}', [TenantController::class, 'documentDestroy'])->name('document.destroy');
        Route::get('details/{id}', [TenantController::class, 'details'])->name('details');
        Route::post('close-history-store/{id}', [TenantController::class, 'closeHistoryStore'])->name('close.history.store');
        Route::post('delete', [TenantController::class, 'delete'])->name('delete');

        // Move-in first-invoice modal (invoice-at-assignment): preview amounts + persist the owner's choice.
        Route::get('first-invoice/{id}', [TenantController::class, 'firstInvoicePreview'])->name('first-invoice.preview');
        Route::post('first-invoice/{id}', [TenantController::class, 'firstInvoiceStore'])->name('first-invoice.store');

        // Owner acknowledges a tenant's notice to vacate.
        Route::post('vacation-notice/{id}/acknowledge', [\App\Http\Controllers\Owner\VacationNoticeController::class, 'acknowledge'])->name('vacation-notice.acknowledge');

        // Generate the final pro-rated rent invoice at move-out.
        Route::post('final-invoice/{id}', [TenantController::class, 'finalInvoiceStore'])->name('final-invoice.store');

        // Move-out deposit settlement (statement + record).
        Route::get('deposit-settlement/{id}', [\App\Http\Controllers\Owner\DepositSettlementController::class, 'context'])->name('deposit-settlement.context');
        Route::post('deposit-settlement/{id}', [\App\Http\Controllers\Owner\DepositSettlementController::class, 'store'])->name('deposit-settlement.store');
        // Owner responds to a reported (disputed) settlement.
        Route::post('deposit-settlement/{id}/respond', [\App\Http\Controllers\Owner\DepositSettlementController::class, 'respond'])->name('deposit-settlement.respond');
        Route::post('draft/discard', [TenantController::class, 'discardDraft'])->name('draft.discard');

        // Bulk tenant/unit import (CSV) — upload → validated preview → queued import + progress.
        Route::prefix('import')->name('import.')->group(function () {
            Route::get('/', [TenantImportController::class, 'index'])->name('index');
            Route::get('template', [TenantImportController::class, 'template'])->name('template');
            Route::post('preview', [TenantImportController::class, 'preview'])->name('preview');
            Route::post('{import}/confirm', [TenantImportController::class, 'confirm'])->name('confirm');
            Route::get('{import}/status', [TenantImportController::class, 'status'])->name('status');
            Route::get('{import}/progress', [TenantImportController::class, 'progress'])->name('progress');
            Route::get('{import}/errors', [TenantImportController::class, 'errorsCsv'])->name('errors');
        });
    });

    Route::controller(TenantApplicationController::class) ->prefix('tenant-applications')->name('tenant.applications.')
    ->group(function () {
        Route::get('/',        'index')   ->name('index');
        Route::post('/assign', 'assign')  ->name('assign');
        Route::post('/{id}/screen', 'screen')          ->name('screen');
        Route::post('/{id}/activate', 'activate')      ->name('activate');
        Route::post('/{id}/resend', 'resend')          ->name('resend');
        Route::post('/{id}/extend-hold', 'extendHold') ->name('extend-hold');
        Route::post('/{id}/resend-confirmation', 'resendConfirmation')->name('resend-confirmation');
        Route::delete('/{id}', 'destroy') ->name('destroy');
    });

    // Security deposits held (Model A held-liability register).
    Route::get('deposits', [DepositController::class, 'index'])->name('deposit.index');

    // Rental income tax (Kenya MRI): monthly report from residential rent received — the owner files.
    Route::controller(\App\Http\Controllers\Owner\MriReportController::class)
        ->prefix('tax/rental-income')->name('tax.mri.')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('{month}/download', 'download')->where('month', '\d{4}-\d{2}')->name('download');
            Route::post('settings', 'saveSettings')->name('settings');
            Route::post('{month}/filed', 'markFiled')->where('month', '\d{4}-\d{2}')->name('filed');
            Route::post('{month}/unfiled', 'unmarkFiled')->where('month', '\d{4}-\d{2}')->name('unfiled');
        });

    // Bookings & Deposits (auto-booking G2): the ONE owner-level deposit policy (+ instant-book setup).
    Route::controller(\App\Http\Controllers\Owner\BookingSettingsController::class)
        ->prefix('bookings')->name('booking.')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('deposit-policy/preview', 'previewDepositPolicy')->name('deposit-policy.preview');
            Route::post('deposit-policy', 'saveDepositPolicy')->name('deposit-policy.save');
            Route::post('instant-book/options', 'saveInstantBookOptions')->name('instant-book.options');
            Route::post('instant-book/property/{property}', 'toggleInstantBook')->whereNumber('property')->name('instant-book.toggle');
        });

    Route::group(['prefix' => 'order', 'as' => 'order.'], function () {
        Route::get('/', [ProductOrderController::class, 'index'])->name('index');
        // Route::get('print/{id}', [InvoiceController::class, 'details'])->name('print');
        // Route::get('pay/{id}', [InvoiceController::class, 'pay'])->name('pay');
        // Route::get('get-currency-by-gateway', [InvoiceController::class, 'getCurrencyByGateway'])->name('get.currency');
    });

    Route::post('product-orders/dispatch-setting', [ProductOrderController::class, 'updateDispatchSetting'])->name('productOrder.dispatchSetting');
    Route::post('product-orders/{id}/complete', [ProductOrderController::class, 'markComplete'])->name('productOrder.markComplete');
    Route::post('product-orders/{id}/cancel', [ProductOrderController::class, 'cancel'])->name('productOrder.cancel');
    Route::post('product-orders/{id}/confirm-refund', [ProductOrderController::class, 'confirmRefund'])->name('productOrder.confirmRefund');
    Route::get('product-categories', [ProductCategoryController::class, 'forOwner'])->name('owner.product.categories');

    Route::group(['prefix' => 'information', 'as' => 'information.'], function () {
        Route::get('/', [InformationController::class, 'index'])->name('index');
        Route::post('store', [InformationController::class, 'store'])->name('store');
        Route::get('get-info', [InformationController::class, 'getInfo'])->name('get.info'); // ajax
        Route::get('delete/{id}', [InformationController::class, 'delete'])->name('delete');
    });

    Route::group(['prefix' => 'maintainer', 'as' => 'maintainer.'], function () {
        Route::get('/', [MaintainerController::class, 'index'])->name('index');
        Route::post('store', [MaintainerController::class, 'store'])->name('store');
        Route::get('get-info', [MaintainerController::class, 'getInfo'])->name('get.info'); // ajax
        Route::get('delete/{id}', [MaintainerController::class, 'delete'])->name('delete');
        Route::post('permissions', [MaintainerController::class, 'updatePermissions'])->name('permissions');
    });

    Route::group(['prefix' => 'maintenance-request', 'as' => 'maintenance-request.'], function () {
        Route::get('/', [MaintenanceRequestController::class, 'index'])->name('index');
        Route::post('store', [MaintenanceRequestController::class, 'store'])->name('store');
        Route::get('get-info', [MaintenanceRequestController::class, 'getInfo'])->name('get.info'); // ajax
        Route::post('status-change', [MaintenanceRequestController::class, 'statusChange'])->name('status.change');
        Route::get('delete/{id}', [MaintenanceRequestController::class, 'delete'])->name('delete');
    });

    Route::group(['prefix' => 'notice-board', 'as' => 'noticeboard.'], function () {
        Route::get('/', [NoticeBoardController::class, 'index'])->name('index');
        Route::post('store', [NoticeBoardController::class, 'store'])->name('store');
        Route::get('get-info', [NoticeBoardController::class, 'getInfo'])->name('get.info'); // ajax
        Route::get('delete/{id}', [NoticeBoardController::class, 'delete'])->name('delete');
    });

    Route::group(['prefix' => 'expense', 'as' => 'expense.'], function () {
        Route::get('/', [ExpenseController::class, 'index'])->name('index');
        Route::get('details/{id}', [ExpenseController::class, 'details'])->name('details');
        Route::post('store', [ExpenseController::class, 'store'])->name('store');
        Route::post('update/{id}', [ExpenseController::class, 'update'])->name('update');
        Route::get('destroy/{id}', [ExpenseController::class, 'destroy'])->name('destroy');
        Route::post('new-expense-type', [ExpenseController::class, 'expenseTypeStore'])->name('expenseType.store');
    });

    Route::group(['prefix' => 'documents', 'as' => 'documents.'], function () {
        Route::get('/', [DocumentController::class, 'index'])->name('index');
        Route::get('status/{id}', [DocumentController::class, 'statusChange'])->name('status');
        Route::get('get-info', [DocumentController::class, 'getInfo'])->name('get.info'); // ajax
        Route::post('reject-reason', [DocumentController::class, 'rejectReasonStore'])->name('reject.reason.store');
        Route::get('delete/{id}', [DocumentController::class, 'delete'])->name('delete');
    });

    Route::group(['prefix' => 'invoice', 'as' => 'invoice.'], function () {
        Route::get('/', [InvoiceController::class, 'index'])->name('index');
        Route::get('paid', [InvoiceController::class, 'paidInvoiceIndex'])->name('paid');
        Route::get('pending', [InvoiceController::class, 'pendingInvoiceIndex'])->name('pending');
        Route::get('bank-pending', [InvoiceController::class, 'bankPendingInvoice'])->name('bank.pending');
        Route::get('overdue', [InvoiceController::class, 'overDueInvoiceIndex'])->name('overdue');
        Route::get('details/{id}', [InvoiceController::class, 'details'])->name('details');
        Route::post('store', [InvoiceController::class, 'store'])->name('store');
        Route::put('update/{id}', [InvoiceController::class, 'update'])->name('update');
        Route::get('destroy/{id}', [InvoiceController::class, 'destroy'])->name('destroy');
        Route::get('types', [InvoiceController::class, 'types'])->name('types');
        Route::post('payment/status', [InvoiceController::class, 'paymentStatus'])->name('payment.status');
        Route::get('print/{id}', [InvoiceController::class, 'print'])->name('print');
        Route::post('sendNotification', [InvoiceController::class, 'sendNotification'])->name('send.notification');
        // recurring
        Route::group(['prefix' => 'recurring-setting', 'as' => 'recurring-setting.'], function () {
            Route::get('/', [InvoiceRecurringController::class, 'index'])->name('index');
            Route::post('store', [InvoiceRecurringController::class, 'store'])->name('store');
            Route::get('details/{id}', [InvoiceRecurringController::class, 'details'])->name('details');
            Route::get('destroy/{id}', [InvoiceRecurringController::class, 'destroy'])->name('destroy');
        });
    });

    Route::group(['prefix' => 'location', 'as' => 'location.'], function () {
        Route::get('country-list', [LocationController::class, 'countryList'])->name('country.list');
        Route::get('state-list', [LocationController::class, 'stateList'])->name('state.list');
        Route::get('city-list', [LocationController::class, 'cityList'])->name('city.list');
    });


    Route::group(['prefix' => 'ticket', 'as' => 'ticket.'], function () {
        Route::get('/', [TicketController::class, 'index'])->name('index');
        Route::get('details/{id}', [TicketController::class, 'details'])->name('details');
        Route::post('reply', [TicketController::class, 'reply'])->name('reply');
        Route::get('status-change', [TicketController::class, 'statusChange'])->name('status.change');
    });

    Route::group(['prefix' => 'reports', 'as' => 'reports.'], function () {
        Route::get('earning', [ReportController::class, 'earning'])->name('earning');
        Route::get('loss-profit', [ReportController::class, 'lossProfitByMonth'])->name('loss-profit.by.month');
        Route::get('expenses', [ReportController::class, 'expenses'])->name('expenses');
        Route::get('lease', [ReportController::class, 'lease'])->name('lease');
        Route::get('occupancy', [ReportController::class, 'occupancy'])->name('occupancy');
        Route::get('maintenance', [ReportController::class, 'maintenance'])->name('maintenance');
        Route::get('tenant', [ReportController::class, 'tenant'])->name('tenant');

        // Server-side full-dataset PDF export (no page truncation). {report} is one of
        // tenant|earning|expenses|lease|occupancy|maintenance|loss-profit.
        Route::get('export/{report}', [ReportController::class, 'export'])->name('export');
    });

    // Knowledge Base
    Route::prefix('knowledge-base')->name('kb.')->group(function () {
        Route::get('/', [OwnerKnowledgeBaseController::class, 'index'])->name('index');
        Route::get('/search', [OwnerKnowledgeBaseController::class, 'search'])->name('search');
        Route::get('/category/{category:slug}', [OwnerKnowledgeBaseController::class, 'category'])->name('category');
        Route::get('/article/{article:slug}', [OwnerKnowledgeBaseController::class, 'article'])->name('article');
        Route::get('/document/{article}/download', [OwnerKnowledgeBaseController::class, 'downloadDocument'])->name('document.download');
    });

    // Start:: Setting
    Route::group(['prefix' => 'setting', 'as' => 'setting.'], function () {
        // Platform-wide settings (general/colour/SMTP/.env) are ADMIN-only — the owner copies of those
        // routes wrote global settings and .env for any owner and were removed (2026-12-04).
        Route::get('tax-setting', [SettingController::class, 'taxSetting'])->name('tax-setting');
        Route::post('tax-setting-update', [SettingController::class, 'taxSettingUpdate'])->name('tax-update');
        Route::post('invoice-prefix', [SettingController::class, 'invoicePrefixUpdate'])->name('invoice-prefix.update');

        // Currency settings removed for owners (access-leak sweep 2026-12-06): currencies are a
        // PLATFORM table (one current_currency for everyone, read by payments) — admin-only.

        Route::group(['prefix' => 'gateway', 'as' => 'gateway.'], function () {
            Route::get('/', [GatewayController::class, 'index'])->name('index');
            Route::post('store', [GatewayController::class, 'store'])->name('store');
            // Inline one-field M-Pesa setup used by the dashboard "get paid" checklist step — lets an
            // owner activate their Till/Paybill without leaving the dashboard (the #1 onboarding wall).
            Route::post('quick-mpesa', [GatewayController::class, 'quickMpesa'])->name('quick-mpesa');
            Route::get('get-info', [GatewayController::class, 'getInfo'])->name('get.info');
            Route::get('delete/{gateway}', [GatewayController::class, 'delete'])->name('delete');
        });

        Route::group(['prefix' => 'document-config', 'as' => 'document-config.'], function () {
            Route::get('/', [KycConfigController::class, 'index'])->name('index');
            Route::post('store', [KycConfigController::class, 'store'])->name('store');
            Route::get('get-info', [KycConfigController::class, 'getInfo'])->name('get.info'); // ajax
            Route::delete('delete/{id}', [KycConfigController::class, 'delete'])->name('delete');
        });

        Route::group(['prefix' => 'maintenance-issue', 'as' => 'maintenance-issue.'], function () {
            Route::get('/', [MaintenanceIssueController::class, 'index'])->name('index');
            Route::post('store', [MaintenanceIssueController::class, 'store'])->name('store');
            Route::get('get-info', [MaintenanceIssueController::class, 'getInfo'])->name('get.info'); // ajax
            Route::delete('delete/{id}', [MaintenanceIssueController::class, 'delete'])->name('delete');
        });

        Route::group(['prefix' => 'ticket-topic', 'as' => 'ticket-topic.'], function () {
            Route::get('/', [TicketTopicController::class, 'index'])->name('index');
            Route::post('store', [TicketTopicController::class, 'store'])->name('store');
            Route::delete('destroy/{id}', [TicketTopicController::class, 'destroy'])->name('destroy');
        });

        Route::group(['prefix' => 'expense-type', 'as' => 'expense-type.'], function () {
            Route::get('/', [ExpenseTypeController::class, 'index'])->name('index');
            Route::post('store', [ExpenseTypeController::class, 'store'])->name('store');
            Route::delete('destroy/{id}', [ExpenseTypeController::class, 'destroy'])->name('destroy');
        });

        Route::group(['prefix' => 'invoice-type', 'as' => 'invoice-type.'], function () {
            Route::get('/', [InvoiceTypeController::class, 'index'])->name('index');
            Route::post('store', [InvoiceTypeController::class, 'store'])->name('store');
            Route::delete('destroy/{id}', [InvoiceTypeController::class, 'destroy'])->name('destroy');
        });
    });
    // setting end

    // Tenancy setting
    Route::group(['prefix' => 'domain', 'as' => 'domain.'], function () {
        Route::get('/', [DomainController::class, 'index'])->name('index');
        Route::post('store', [DomainController::class, 'store'])->name('store');
        Route::get('info', [DomainController::class, 'info'])->name('info');
    });

    Route::group(['prefix' => 'products', 'as' => 'products.'], function () {
        Route::get('/', [ProductController::class, 'index'])->name('index');
        Route::get('create', [ProductController::class, 'create'])->name('create');
        Route::post('store', [ProductController::class, 'store'])->name('store');
        Route::get('edit/{product}', [ProductController::class, 'edit'])->name('edit');
        Route::put('update/{product}', [ProductController::class, 'update'])->name('update');
        Route::delete('destroy/{product}', [ProductController::class, 'destroy'])->name('destroy');
    });
});

