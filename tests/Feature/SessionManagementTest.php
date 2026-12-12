<?php

use App\Models\Application;
use App\Models\AuthorizedClient;
use App\Models\LogoutNotification;
use App\Models\User;
use App\Services\SsoSessionId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\ClientRepository;

function seedSession(string $id, int $userId, string $ua = 'Mozilla/5.0', ?string $ssoSessionId = null): void
{
    DB::table('sessions')->insert([
        'id' => $id,
        'user_id' => $userId,
        'ip_address' => '203.0.113.10',
        'user_agent' => $ua,
        'payload' => $ssoSessionId === null ? 'x' : base64_encode((string) json_encode(['sso_session_id' => $ssoSessionId])),
        'last_activity' => time(),
    ]);
}

it('lists only the current user\'s sessions', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    seedSession('sess-a', $user->id);
    seedSession('sess-b', $user->id);
    seedSession('sess-c', $other->id);

    $this->actingAs($user)
        ->get(route('sessions.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/Sessions')
            ->has('sessions', 2)
        );
});

it('revokes another of your sessions', function () {
    $user = User::factory()->create();
    seedSession('sess-old', $user->id);

    $this->actingAs($user)
        ->delete(route('sessions.destroy', ['id' => 'sess-old']))
        ->assertRedirect();

    expect(DB::table('sessions')->where('id', 'sess-old')->exists())->toBeFalse();
});

it('cannot revoke another user\'s session', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    seedSession('sess-theirs', $other->id);

    $this->actingAs($user)
        ->delete(route('sessions.destroy', ['id' => 'sess-theirs']));

    expect(DB::table('sessions')->where('id', 'sess-theirs')->exists())->toBeTrue();
});

it('signs out other sessions but keeps you signed in', function () {
    $user = User::factory()->create();
    seedSession('other-1', $user->id);
    seedSession('other-2', $user->id);

    $this->actingAs($user)
        ->delete(route('sessions.destroyOthers'))
        ->assertRedirect();

    // The other sessions are gone and the acting user is still authenticated.
    expect(DB::table('sessions')->where('id', 'other-1')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'other-2')->exists())->toBeFalse();
    $this->assertAuthenticatedAs($user);
});

function appSignedInFrom(User $user, string $slug, string $ssoSessionId): Application
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        name: ucfirst($slug),
        redirectUris: ["https://{$slug}.test/auth/sso/callback"],
        confidential: true,
    );

    $application = Application::create([
        'name' => ucfirst($slug),
        'slug' => $slug,
        'oauth_client_id' => $client->getKey(),
        'logout_secret' => Str::random(64),
        'active' => true,
    ]);

    AuthorizedClient::create([
        'user_id' => $user->id,
        'sso_session_id' => $ssoSessionId,
        'oauth_client_id' => $client->getKey(),
    ]);

    return $application;
}

it('tells the apps a revoked session signed in to', function () {
    Http::fake();
    $user = User::factory()->create();
    seedSession('sess-intruder', $user->id, ssoSessionId: 'intruder-browser');
    $billr = appSignedInFrom($user, 'billr', 'intruder-browser');
    appSignedInFrom($user, 'tracker', 'own-browser');

    $this->actingAs($user)
        ->withCookie(SsoSessionId::COOKIE, $user->id.'|own-browser')
        ->delete(route('sessions.destroy', ['id' => 'sess-intruder']))
        ->assertRedirect();

    expect(LogoutNotification::where('user_id', $user->id)->pluck('application_id')->all())->toBe([$billr->id])
        ->and(AuthorizedClient::where('sso_session_id', 'intruder-browser')->exists())->toBeFalse()
        ->and(AuthorizedClient::where('sso_session_id', 'own-browser')->exists())->toBeTrue();
    Http::assertSent(fn ($request) => $request->url() === 'https://billr.test/auth/sso/logout');
});

it('tells the apps of every other session when signing them all out', function () {
    Http::fake();
    $user = User::factory()->create();
    seedSession('sess-phone', $user->id, ssoSessionId: 'phone');
    seedSession('sess-laptop', $user->id, ssoSessionId: 'laptop');
    seedSession('sess-old-tab', $user->id, ssoSessionId: 'own-browser');
    $billr = appSignedInFrom($user, 'billr', 'phone');
    $finance = appSignedInFrom($user, 'finance', 'laptop');
    appSignedInFrom($user, 'tracker', 'own-browser');

    $this->actingAs($user)
        ->withCookie(SsoSessionId::COOKIE, $user->id.'|own-browser')
        ->delete(route('sessions.destroyOthers'))
        ->assertRedirect();

    expect(LogoutNotification::where('user_id', $user->id)->pluck('application_id')->sort()->values()->all())
        ->toBe([$billr->id, $finance->id])
        ->and(AuthorizedClient::where('user_id', $user->id)->pluck('sso_session_id')->all())->toBe(['own-browser']);
});
