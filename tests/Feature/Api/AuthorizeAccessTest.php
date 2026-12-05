<?php

use App\Models\Application;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;

/**
 * @return array{0: Application, 1: Client}
 */
function accessApp(bool $active = true): array
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        name: 'Zero',
        redirectUris: ['https://zero.test/auth/sso/callback'],
        confidential: true,
    );

    $application = Application::create([
        'name' => 'Zero',
        'slug' => 'zero',
        'oauth_client_id' => $client->getKey(),
        'active' => $active,
    ]);

    return [$application, $client];
}

/**
 * @param  array<string, string>  $extra
 */
function authorizeUrl(Client $client, array $extra = []): string
{
    return '/oauth/authorize?'.http_build_query(array_merge([
        'client_id' => $client->getKey(),
        'redirect_uri' => $client->redirect_uris[0],
        'response_type' => 'code',
        'scope' => 'openid',
        'state' => 'st-123',
        'code_challenge' => strtr(rtrim(base64_encode(hash('sha256', str_repeat('v', 64), true)), '='), '+/', '-_'),
        'code_challenge_method' => 'S256',
    ], $extra));
}

/**
 * @return array<string, mixed>
 */
function redirectQuery(TestResponse $response): array
{
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    return $query;
}

it('issues a code to a user who has access', function () {
    [$application, $client] = accessApp();
    $user = User::factory()->create();
    $user->applications()->attach($application);

    $response = $this->actingAs($user)->get(authorizeUrl($client));

    expect(redirectQuery($response))->toHaveKey('code');
});

it('sends access_denied back to the app for a user without access', function () {
    [, $client] = accessApp();

    $response = $this->actingAs(User::factory()->create())->get(authorizeUrl($client));

    expect((string) $response->headers->get('Location'))->toStartWith('https://zero.test/auth/sso/callback?')
        ->and(redirectQuery($response))->toMatchArray(['error' => 'access_denied', 'state' => 'st-123'])
        ->and(redirectQuery($response))->not->toHaveKey('code');
});

it('denies an inactive application even to a user who was granted it', function () {
    [$application, $client] = accessApp(active: false);
    $user = User::factory()->create();
    $user->applications()->attach($application);

    $response = $this->actingAs($user)->get(authorizeUrl($client));

    expect(redirectQuery($response))->toMatchArray(['error' => 'access_denied']);
});

it('lets an admin through to a new active app, which userinfo then grants', function () {
    [, $client] = accessApp();

    $response = $this->actingAs(User::factory()->admin()->create())->get(authorizeUrl($client));

    expect(redirectQuery($response))->toHaveKey('code');
});

it('denies an admin an inactive app', function () {
    [, $client] = accessApp(active: false);

    $response = $this->actingAs(User::factory()->admin()->create())->get(authorizeUrl($client));

    expect(redirectQuery($response))->toMatchArray(['error' => 'access_denied']);
});

it('answers 403 rather than redirecting to a redirect uri the client never registered', function () {
    [, $client] = accessApp();

    $this->actingAs(User::factory()->create())
        ->get(authorizeUrl($client, ['redirect_uri' => 'https://evil.example/callback']))
        ->assertForbidden();
});
