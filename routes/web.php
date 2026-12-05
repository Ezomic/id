<?php

use App\Http\Controllers\AccessRequestController;
use App\Http\Controllers\Admin\AccessAuditController;
use App\Http\Controllers\Admin\AccessRequestController as AdminAccessRequestController;
use App\Http\Controllers\Admin\ApplicationController;
use App\Http\Controllers\Admin\FailedSignInController;
use App\Http\Controllers\Admin\GroupController;
use App\Http\Controllers\Admin\LogoutDeliveryController;
use App\Http\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Api\OidcDiscoveryController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\LoginCodeController;
use App\Http\Controllers\Auth\QrApprovalController;
use App\Http\Controllers\Auth\QrLoginController;
use App\Http\Controllers\Auth\ReauthenticateController;
use App\Http\Controllers\Auth\RecoveryCodeController;
use App\Http\Controllers\Auth\SignOutController;
use App\Http\Controllers\BookmarkController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\SchedulerHealthController;
use App\Models\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'applications' => Application::where('active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Application $app) => [
                'name' => $app->name,
                'slug' => $app->slug,
                'initials' => $app->glyph(),
                'accent' => $app->accent,
                'launch_url' => $app->launch_url,
                'category' => $app->category,
            ]),
    ]);
})->name('home');

Route::get('health/scheduler', SchedulerHealthController::class)->name('health.scheduler');

// Standard discovery beside the bespoke userinfo contract, not instead of it:
// seven apps depend on the latter.
Route::get('.well-known/openid-configuration', [OidcDiscoveryController::class, 'configuration'])->name('oidc.configuration');
Route::get('.well-known/jwks.json', [OidcDiscoveryController::class, 'jwks'])->name('oidc.jwks');

// Signing in with a QR code. Switched off together by the admin setting, and
// each route is throttled on its own.
Route::middleware(['qr.enabled', 'qr.private'])->group(function () {
    Route::middleware('guest')->group(function () {
        Route::post('qr-login', [QrLoginController::class, 'create'])->middleware('throttle:qr-create')->name('qr.create');
        Route::post('qr-login/redeem', [QrLoginController::class, 'redeem'])->middleware('throttle:qr-redeem')->name('qr.redeem');
        Route::post('qr/{credential}/claim', [QrApprovalController::class, 'claim'])->middleware('throttle:qr-code')->name('qr.claim');
    });

    Route::get('qr-login/status', [QrLoginController::class, 'status'])->middleware('throttle:qr-poll')->name('qr.status');
    Route::post('qr-login/code', [QrLoginController::class, 'code'])->middleware('throttle:qr-code')->name('qr.code');
    Route::get('qr/{credential}', [QrApprovalController::class, 'show'])->middleware('throttle:qr-code')->name('qr.show');

    Route::middleware(['auth', 'throttle:qr-approve'])->group(function () {
        Route::post('qr/{credential}/approve', [QrApprovalController::class, 'approve'])->name('qr.approve');
        Route::post('qr/{credential}/deny', [QrApprovalController::class, 'deny'])->name('qr.deny');
    });
});

Route::middleware('guest')->group(function () {
    Route::post('login/code', [LoginCodeController::class, 'send'])
        ->middleware('throttle:login')
        ->name('login.code.send');

    Route::post('login/code/verify', [LoginCodeController::class, 'verify'])
        ->middleware('throttle:login')
        ->name('login.code.verify');

    Route::post('login/recovery-code', [RecoveryCodeController::class, 'redeem'])
        ->middleware('throttle:login')
        ->name('login.recovery-code');

    Route::get('invitations/{token}', [InvitationController::class, 'accept'])
        ->middleware('throttle:login')
        ->name('invitations.accept');
});

Route::middleware(['auth'])->group(function () {
    // Same method, path and name as Fortify's sign-out, so it takes that
    // route's place: the one registered last wins.
    Route::post('logout', SignOutController::class)->name('logout');

    Route::get('reauthenticate', [ReauthenticateController::class, 'show'])->name('reauthenticate.show');
    Route::post('reauthenticate', [ReauthenticateController::class, 'confirm'])
        ->middleware('throttle:login')
        ->name('reauthenticate.confirm');

    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('portal/launch/{application}', [PortalController::class, 'launch'])->name('portal.launch');
    Route::patch('portal/order', [PortalController::class, 'reorder'])->name('portal.reorder');
    Route::patch('portal/pin', [PortalController::class, 'pin'])->name('portal.pin');

    Route::get('bookmarks', [BookmarkController::class, 'index'])->name('bookmarks.index');
    Route::post('bookmarks', [BookmarkController::class, 'store'])->name('bookmarks.store');
    Route::put('bookmarks/{bookmark}', [BookmarkController::class, 'update'])->name('bookmarks.update');
    Route::delete('bookmarks/{bookmark}', [BookmarkController::class, 'destroy'])->name('bookmarks.destroy');

    Route::post('access-requests', [AccessRequestController::class, 'store'])->name('access-requests.store');
});

Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::post('users', [UserController::class, 'store'])->middleware('reauth')->name('users.store');
    Route::post('users/{user}/invite', [UserController::class, 'invite'])->name('users.invite');
    Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
    Route::put('users/{user}/access', [UserController::class, 'updateAccess'])->name('users.access.update');
    Route::put('users/{user}/role', [UserController::class, 'updateRole'])->middleware('reauth')->name('users.role.update');
    Route::post('users/{user}/sign-out', [UserController::class, 'signOutEverywhere'])->middleware('reauth')->name('users.sign-out');

    Route::get('applications', [ApplicationController::class, 'index'])->name('applications.index');
    Route::post('applications', [ApplicationController::class, 'store'])->name('applications.store');
    Route::put('applications/{application}', [ApplicationController::class, 'update'])->middleware('reauth')->name('applications.update');
    Route::post('applications/{application}/check', [ApplicationController::class, 'check'])->name('applications.check');
    Route::post('applications/{application}/rotate-secret', [ApplicationController::class, 'rotateSecret'])->middleware('reauth')->name('applications.rotate-secret');

    Route::get('access-requests', [AdminAccessRequestController::class, 'index'])->name('access-requests.index');
    Route::post('access-requests/{accessRequest}/approve', [AdminAccessRequestController::class, 'approve'])->name('access-requests.approve');
    Route::post('access-requests/{accessRequest}/deny', [AdminAccessRequestController::class, 'deny'])->name('access-requests.deny');

    Route::get('groups', [GroupController::class, 'index'])->name('groups.index');
    Route::post('groups', [GroupController::class, 'store'])->name('groups.store');
    Route::put('groups/{group}', [GroupController::class, 'update'])->name('groups.update');
    Route::delete('groups/{group}', [GroupController::class, 'destroy'])->name('groups.destroy');

    Route::get('access-audit', [AccessAuditController::class, 'index'])->name('access-audit.index');

    Route::get('settings', [AdminSettingsController::class, 'edit'])->name('settings.edit');
    Route::put('settings', [AdminSettingsController::class, 'update'])->middleware('reauth')->name('settings.update');

    Route::get('failed-sign-ins', [FailedSignInController::class, 'index'])->name('failed-sign-ins.index');

    Route::get('logout-deliveries', [LogoutDeliveryController::class, 'index'])->name('logout-deliveries.index');
    Route::post('logout-deliveries/{logoutNotification}/retry', [LogoutDeliveryController::class, 'retry'])->name('logout-deliveries.retry');
});

require __DIR__.'/settings.php';
