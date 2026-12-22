<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * @param  array<string, mixed>  $extra
 */
function signInWithPasskey(User $user, OpenSSLAsymmetricKey $key, array $extra = []): TestResponse
{
    return passkeyCeremony($user, $key, route('passkey.login-options'), route('passkey.login'), $extra);
}

it('hands the passkey client the page the sign-in began at', function () {
    [$user, $key] = passkeyHolder();

    $authorize = url('/oauth/authorize?client_id=tracker&response_type=code');

    $this->withSession(['url.intended' => $authorize]);

    signInWithPasskey($user, $key)
        ->assertOk()
        ->assertExactJson(['redirect' => $authorize]);
});
