<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * An opaque per-session identifier. The framework's own session id would do the
 * job, but it rotates on regenerate and leaking it anywhere is a session-fixation
 * risk, so authorization records are keyed on this instead.
 *
 * The session alone does not hold it long enough. A remembered browser outlives
 * its 120-minute session, and the session remember-me restores it into starts
 * out empty, so the apps signed in to before would drop out of the next
 * sign-out. The browser keeps it in a cookie as well, for the remember-me
 * lifetime, and a session that has none picks it up from there.
 *
 * A browser that is not remembered keeps the cookie just as long: its apps can
 * stay signed in after its session at ID ends, and signing in and out again
 * still has to reach them. The cookie signs nobody in.
 */
final class SsoSessionId
{
    public const COOKIE = 'sso_browser';

    private const KEY = 'sso_session_id';

    public function for(Request $request, User $user): string
    {
        $id = $this->existing($request, $user) ?? Str::random(48);

        $request->session()->put(self::KEY, $id);
        $this->keepInBrowser($request, $user, $id);

        return $id;
    }

    public function existing(Request $request, User $user): ?string
    {
        $id = $request->session()->get(self::KEY);

        if (is_string($id) && $id !== '') {
            return $id;
        }

        return $this->fromBrowser($request, $user);
    }

    /**
     * A session remember-me restores starts out without the id, so revoking it
     * from Settings would not know which apps it reached. Copying the browser's
     * id in at sign-in closes that gap without minting one.
     */
    public function adopt(Request $request, User $user): void
    {
        $id = $this->existing($request, $user);

        if ($id !== null) {
            $request->session()->put(self::KEY, $id);
        }
    }

    /**
     * Read from a stored `sessions` row, which belongs to another browser and
     * so cannot be reached through the current request.
     */
    public function fromStoredPayload(string $payload): ?string
    {
        $data = base64_decode($payload, true);

        if ($data === false) {
            return null;
        }

        try {
            if (Config::boolean('session.encrypt')) {
                $data = Crypt::decrypt($data);
            }
        } catch (DecryptException) {
            return null;
        }

        if (! is_string($data)) {
            return null;
        }

        $attributes = Config::string('session.serialization', 'php') === 'json'
            ? json_decode($data, true)
            : @unserialize($data, ['allowed_classes' => false]);

        $id = is_array($attributes) ? ($attributes[self::KEY] ?? null) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function forget(): void
    {
        Cookie::queue(Cookie::forget(self::COOKIE));
    }

    /**
     * Bound to the user, so a browser that changes hands starts a new one
     * rather than filing the next person's apps under the previous person's.
     */
    private function keepInBrowser(Request $request, User $user, string $id): void
    {
        $value = $user->id.'|'.$id;

        if ($request->cookie(self::COOKIE) !== $value) {
            Cookie::queue(self::COOKIE, $value, Config::integer('auth.guards.web.remember', 576000));
        }
    }

    private function fromBrowser(Request $request, User $user): ?string
    {
        $value = $request->cookie(self::COOKIE);

        if (! is_string($value)) {
            return null;
        }

        [$userId, $id] = array_pad(explode('|', $value, 2), 2, '');

        return $userId === (string) $user->id && $id !== '' ? $id : null;
    }
}
