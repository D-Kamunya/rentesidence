<?php

use App\Http\Controllers\SmsMail\MailController;
use App\Http\Controllers\SmsMail\SmsController;
use Illuminate\Support\Facades\Route;

Route::group(['prefix' => 'sms-mail', 'as' => 'sms-mail.', 'middleware' => ['auth', 'owner.standing']], function () {
    Route::get('sms', [SmsController::class, 'index'])->name('sms');
    Route::post('sms-send', [SmsController::class, 'send'])->name('sms.send');
    Route::post('sms-test-send', [SmsController::class, 'testSend'])->name('sms.test.send');

    Route::get('mail', [MailController::class, 'index'])->name('mail');
    Route::post('mail-send', [MailController::class, 'send'])->name('mail.send');

    // Email templates retired (2026-11-28): all system mail is CS-styled; owners no longer
    // author template content that would go out under the platform's name.
});
