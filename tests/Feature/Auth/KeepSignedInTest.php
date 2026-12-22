<?php

declare(strict_types=1);

use App\Actions\Admin\InviteUser;
use App\Actions\Auth\GenerateRecoveryCodes;
use App\Models\Application;
use App\Models\AuthorizedClient;
use App\Models\LogoutNotification;
use App\Models\QrLogin;
use App\Models\User;
use App\Services\SsoSessionId;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;

/*
 * These run on the database session driver, as production does, and carry the
 * browser's cookies by hand: the lifetime of a session is what is under test,
 * and the array driver's outlives nothing.
 */
beforeEach(function () {
    Notification::fake();
    config(['session.driver' => 'database', 'session.lifetime' => 120]);
    app('session')->forgetDrivers();
    $this->browser = [];
});

/**
 * One request from the browser under test, which then keeps whatever cookies
 * the response set or expired.
 *
 * @param  array<string, mixed>  $data
 */
function browse(string $method, string $url, array $data = [], bool $json = false): TestResponse
{
    $test = test();

    // The test app outlives a request, and with it the session, the guard that
    // holds it and the queued cookies. A browser brings only its cookies.
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('auth')->forgetGuards();
    app('cookie')->flushQueuedCookies();

    // The raw, encrypted values, sent back as a browser would.
    $response = $test->call($method, $url, $data, $test->browser, server: $json ? ['HTTP_ACCEPT' => 'application/json'] : []);

    $browser = $test->browser;

    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->isCleared()) {
            unset($browser[$cookie->getName()]);
        } else {
            $browser[$cookie->getName()] = (string) $cookie->getValue();
        }
    }

    $test->browser = $browser;

    return $response;
}

function keepsRememberCookie(): bool
{
    return array_key_exists(Auth::guard('web')->getRecallerName(), test()->browser);
}

/**
 * @param  array<string, mixed>  $choice
 */
function signInByCode(User $user, array $choice = []): TestResponse
{
    $user->refresh()->forceFill([
        'login_code_hash' => Hash::make('123456'),
        'login_code_expires_at' => now()->addMinutes(10),
    ])->save();

    return browse('POST', route('login.code.verify'), ['email' => $user->email, 'code' => '123456', ...$choice]);
}

/**
 * Every way in that asks. Each signs the browser in and returns its user.
 */
dataset('ways in', [
    'email code' => [function (array $choice): User {
        $user = User::factory()->create();
        signInByCode($user, $choice)->assertRedirect();

        return $user;
    }],
    'recovery code' => [function (array $choice): User {
        $user = User::factory()->create();
        $codes = app(GenerateRecoveryCodes::class)->handle($user);
        browse('POST', route('login.recovery-code'), ['email' => $user->email, 'code' => $codes[0], ...$choice])->assertRedirect();

        return $user;
    }],
    'QR code shown on this browser' => [function (array $choice): User {
        $user = User::factory()->create();
        browse('POST', route('qr.create'), json: true)->assertOk();
        QrLogin::sole()->forceFill(['status' => QrLogin::APPROVED, 'approver_user_id' => $user->id])->save();
        browse('POST', route('qr.redeem'), $choice, json: true)->assertOk();

        return $user;
    }],
]);

it('is signed out after two idle hours without the choice', function (Closure $signIn, array $choice) {
    $user = $signIn($choice);
    $token = $user->fresh()->remember_token;

    expect(keepsRememberCookie())->toBeFalse();
    browse('GET', route('dashboard'))->assertOk();

    // Activity moves the end along.
    $this->travel(119)->minutes();
    browse('GET', route('dashboard'))->assertOk();
    $this->travel(119)->minutes();
    browse('GET', route('dashboard'))->assertOk();

    $this->travel(121)->minutes();
    browse('GET', route('dashboard'))->assertRedirect(route('login'));

    // Cycling it would sign out every browser that is kept signed in.
    expect($user->fresh()->remember_token)->toBe($token);
})->with('ways in')->with([
    'left out' => [[]],
    'turned off' => [['remember' => '0']],
]);

it('stays signed in past the session with the choice', function (Closure $signIn) {
    $signIn(['remember' => '1']);

    expect(keepsRememberCookie())->toBeTrue();

    $this->travel(30)->days();
    browse('GET', route('dashboard'))->assertOk();
})->with('ways in');

it('follows the choice for a passkey, in the body or in the URL', function (array $body, string $query, bool $kept) {
    [$user, $key] = passkeyHolder();

    // The ceremony keeps its challenge in the session of the test client.
    config(['session.driver' => 'array']);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');

    $response = passkeyCeremony($user, $key, route('passkey.login-options'), route('passkey.login').$query, $body)->assertOk();

    $this->assertAuthenticatedAs($user);
    $kept
        ? $response->assertCookieNotExpired(Auth::guard('web')->getRecallerName())
        : $response->assertCookieMissing(Auth::guard('web')->getRecallerName());
})->with([
    'left out' => [[], '', false],
    'off, from autofill' => [['remember' => false], '', false],
    'on, from autofill' => [['remember' => true], '', true],
    'on, from the button' => [[], '?remember=1', true],
]);

it('does not keep a browser signed in that opened an invitation', function () {
    $invitee = User::factory()->create();
    $token = app(InviteUser::class)->handle($invitee, User::factory()->admin()->create());

    browse('GET', route('invitations.accept', ['token' => $token]))->assertRedirect(route('dashboard'));
    expect(keepsRememberCookie())->toBeFalse();
    browse('GET', route('dashboard'))->assertOk();

    $this->travel(121)->minutes();
    browse('GET', route('dashboard'))->assertRedirect(route('login'));
});

it('leaves a kept browser signed in when another one times out', function () {
    $user = User::factory()->create();
    signInByCode($user, ['remember' => '1']);
    $laptop = $this->browser;

    $this->browser = [];
    signInByCode($user);
    $this->travel(121)->minutes();
    browse('GET', route('dashboard'))->assertRedirect(route('login'));

    $this->browser = $laptop;
    browse('GET', route('dashboard'))->assertOk();
});

it('drops the remember cookie an earlier sign-in left behind', function () {
    $user = User::factory()->create();
    signInByCode($user, ['remember' => '1']);

    // Signed out from elsewhere: the cookie stays in the browser but no
    // longer works.
    DB::table('sessions')->delete();
    $user->fresh()->forceFill(['remember_token' => Str::random(60)])->save();
    browse('GET', route('dashboard'))->assertRedirect(route('login'));
    expect(keepsRememberCookie())->toBeTrue();

    signInByCode($user);
    expect(keepsRememberCookie())->toBeFalse();

    // Signing out the others renews the cookie of a browser that has one.
    browse('DELETE', route('sessions.destroyOthers'))->assertRedirect();
    expect(keepsRememberCookie())->toBeFalse();
    browse('GET', route('dashboard'))->assertOk();
});

it('ends a browser that is not kept signed in when another one signs out the rest', function () {
    $user = User::factory()->create();
    signInByCode($user);
    $shared = $this->browser;

    $this->browser = [];
    signInByCode($user, ['remember' => '1']);
    browse('DELETE', route('sessions.destroyOthers'))->assertRedirect();
    expect(keepsRememberCookie())->toBeTrue();
    browse('GET', route('dashboard'))->assertOk();

    $this->browser = $shared;
    browse('GET', route('dashboard'))->assertRedirect(route('login'));
});

it('still tells the apps from before an idle sign-out when the browser signs out later', function () {
    Http::fake();
    $user = User::factory()->create();
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Tracker', ['https://tracker.test/auth/sso/callback']);
    Application::create([
        'name' => 'Tracker', 'slug' => 'tracker', 'oauth_client_id' => $client->id,
        'logout_secret' => Str::random(64), 'active' => true,
    ]);

    signInByCode($user);
    // What RecordAuthorizedClient leaves behind after an app sign-in.
    $this->browser[SsoSessionId::COOKIE] = Crypt::encryptString(
        CookieValuePrefix::create(SsoSessionId::COOKIE, Crypt::getKey()).$user->id.'|this-browser',
    );
    AuthorizedClient::create(['user_id' => $user->id, 'sso_session_id' => 'this-browser', 'oauth_client_id' => $client->id]);

    $this->travel(121)->minutes();
    browse('GET', route('dashboard'))->assertRedirect(route('login'));
    expect(AuthorizedClient::count())->toBe(1);

    signInByCode($user);
    browse('POST', route('logout'))->assertRedirect();

    expect(LogoutNotification::where('user_id', $user->id)->count())->toBe(1)
        ->and(AuthorizedClient::count())->toBe(0);
});
