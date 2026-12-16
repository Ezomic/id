<?php

use App\Http\Controllers\Settings\ConnectionController;
use App\Http\Controllers\Settings\EmailChangeController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\RecoveryCodeController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SessionController;
use App\Http\Controllers\Settings\SignInAnotherDeviceController;
use App\Http\Controllers\Settings\SignInHistoryController;
use App\Http\Controllers\Settings\TrustedDeviceController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->middleware('reauth')->name('profile.destroy');

    Route::get('settings/profile/email/{token}', [EmailChangeController::class, 'confirm'])->middleware('reauth')->name('profile.email.confirm');
    Route::delete('settings/profile/email', [EmailChangeController::class, 'cancel'])->name('profile.email.cancel');

    Route::get('settings/security', [SecurityController::class, 'edit'])->name('security.edit');
    Route::get('settings/security/passkeys/confirm', [SecurityController::class, 'confirmForPasskey'])->middleware('reauth')->name('security.passkeys.confirm');
    Route::delete('settings/security/passkey-prompt', [SecurityController::class, 'dismissPasskeyPrompt'])->name('security.passkey-prompt.dismiss');
    Route::post('settings/recovery-codes', [RecoveryCodeController::class, 'regenerate'])->middleware('reauth')->name('recovery-codes.regenerate');
    Route::delete('settings/recovery-codes', [RecoveryCodeController::class, 'acknowledge'])->name('recovery-codes.acknowledge');
    Route::delete('settings/connections/{application}', [ConnectionController::class, 'destroy'])->name('connections.destroy');

    Route::get('settings/sessions', [SessionController::class, 'index'])->name('sessions.edit');
    Route::delete('settings/sessions/others', [SessionController::class, 'destroyOthers'])->name('sessions.destroyOthers');
    Route::delete('settings/sessions/{id}', [SessionController::class, 'destroy'])->name('sessions.destroy');

    Route::middleware('qr.enabled')->group(function () {
        Route::get('settings/sign-in-another-device', [SignInAnotherDeviceController::class, 'edit'])->name('sign-in-another-device.edit');
        Route::post('settings/sign-in-another-device', [SignInAnotherDeviceController::class, 'store'])->middleware('throttle:qr-create')->name('sign-in-another-device.store');
    });

    Route::get('settings/sign-in-history', [SignInHistoryController::class, 'index'])->name('sign-in-history.edit');
    Route::post('settings/trusted-devices', [TrustedDeviceController::class, 'store'])->name('trusted-devices.store');
    Route::delete('settings/trusted-devices/{trustedDevice}', [TrustedDeviceController::class, 'destroy'])->name('trusted-devices.destroy');

    Route::get('settings/appearance', fn () => Inertia::render('settings/Appearance'))->name('appearance.edit');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
