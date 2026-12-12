<?php

use App\Models\SignInEvent;
use App\Models\User;

function runEmailVerifiedBackfill(): void
{
    $migration = require database_path('migrations/2026_12_05_000000_backfill_email_verified_at.php');
    $migration->up();
}

function signedInWith(User $user, string $method, string $outcome = SignInEvent::SUCCESS): SignInEvent
{
    return SignInEvent::create([
        'user_id' => $user->id,
        'method' => $method,
        'outcome' => $outcome,
        'ip_address' => '203.0.113.10',
        'user_agent' => 'Mozilla/5.0',
        'device_fingerprint' => 'laptop',
    ]);
}

it('marks accounts that signed in with a code or a passkey as verified', function (string $method) {
    $user = User::factory()->unverified()->create();
    $this->travel(-3)->days();
    $event = signedInWith($user, $method);
    $this->travelBack();
    signedInWith($user, $method);

    runEmailVerifiedBackfill();

    expect($user->fresh()->email_verified_at?->equalTo($event->created_at))->toBeTrue();
})->with(['email_code', 'passkey']);

it('leaves accounts that never proved their email unverified', function (string $method, string $outcome) {
    $user = User::factory()->unverified()->create();
    signedInWith($user, $method, $outcome);

    runEmailVerifiedBackfill();

    expect($user->fresh()->email_verified_at)->toBeNull();
})->with([
    'failed code' => ['email_code', SignInEvent::FAILURE],
    'recovery code' => ['recovery_code', SignInEvent::SUCCESS],
    'qr' => ['qr', SignInEvent::SUCCESS],
]);

it('keeps an existing verification time', function () {
    $verifiedAt = now()->subYear()->startOfSecond();
    $user = User::factory()->create(['email_verified_at' => $verifiedAt]);
    signedInWith($user, 'email_code');

    runEmailVerifiedBackfill();

    expect($user->fresh()->email_verified_at->equalTo($verifiedAt))->toBeTrue();
});
