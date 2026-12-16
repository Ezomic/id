<?php

declare(strict_types=1);

use App\Actions\Auth\GenerateRecoveryCodes;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Inertia\Testing\AssertableInertia;

/*
 * Fortify registers passkeys behind RequirePassword, which reads the same
 * confirmation the reauth middleware sets and which every sign-in clears. An
 * account that signed in with an emailed code therefore has to confirm before
 * its first passkey, and the only factor it has for that is a recovery code.
 */

it('tells an unconfirmed session the passkey ceremony needs a confirmation first', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('security.edit'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('passkeyNeedsConfirmation', true));
});

it('lets a freshly confirmed session add a passkey directly', function () {
    $this->actingAs(User::factory()->create());
    session(['auth.password_confirmed_at' => Date::now()->unix()]);

    $this->get(route('security.edit'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('passkeyNeedsConfirmation', false));

    $this->getJson(route('passkey.registration-options'))->assertOk();
});

it('refuses the passkey ceremony on an unconfirmed session', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('passkey.registration-options'))
        ->assertStatus(423);
});

it('confirms with a recovery code and comes back to security settings', function () {
    $user = User::factory()->create();
    $codes = app(GenerateRecoveryCodes::class)->handle($user);

    $this->actingAs($user)
        ->get(route('security.passkeys.confirm'))
        ->assertRedirect(route('reauthenticate.show'));

    $this->post(route('reauthenticate.confirm'), ['code' => $codes[0]])
        ->assertRedirect(route('security.passkeys.confirm'));

    $this->get(route('security.passkeys.confirm'))->assertRedirect(route('security.edit'));

    $this->getJson(route('passkey.registration-options'))->assertOk();
});

it('sends the password confirmation fortify asks for to the step-up page', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('password.confirm'))
        ->assertRedirect(route('reauthenticate.show'));
});

it('points an account with no passkey to security settings from the step-up page', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('reauthenticate.show'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/Reauthenticate')
            ->where('hasPasskeys', false));
});
