<?php

declare(strict_types=1);

namespace App\Actions\Access;

use App\Actions\Auth\NotifyClientsOfLogout;
use App\Models\User;
use App\Services\SsoSessionId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RevokeOtherSessions
{
    public function __construct(
        private readonly SsoSessionId $ssoSessionId,
        private readonly NotifyClientsOfLogout $notifyClients,
        private readonly ForgetRememberedBrowsers $forgetBrowsers,
    ) {}

    /**
     * Deleting the row only ends the session at ID. The apps that session
     * signed in to keep their own sessions until ID tells them, which is what
     * signing out does too.
     *
     * @param  string|null  $sessionId  One session to revoke; null revokes every other one.
     */
    public function handle(User $user, Request $request, ?string $sessionId = null): void
    {
        $sessions = DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('id', '!=', $request->session()->getId())
            ->when($sessionId !== null, fn ($query) => $query->where('id', $sessionId));

        $ssoSessionIds = (clone $sessions)->pluck('payload')
            ->map(fn (mixed $payload): ?string => is_string($payload) ? $this->ssoSessionId->fromStoredPayload($payload) : null)
            ->filter()
            ->unique()
            // An older row of this same browser shares its id; notifying it
            // would sign the user out of the apps they are using right now.
            ->reject(fn (string $id): bool => $id === $this->ssoSessionId->existing($request, $user))
            ->values();

        $sessions->delete();

        // The revoked browser's cookie cannot be ended on its own, so every
        // other remembered browser loses its cookie too and keeps only its live
        // session. Leaving the cookie would let the revoked browser straight
        // back in, which makes the button do nothing.
        $this->forgetBrowsers->handle($user, except: $request);

        foreach ($ssoSessionIds as $ssoSessionId) {
            $this->notifyClients->deliverAfterResponse(
                $this->notifyClients->handle($user, $ssoSessionId),
            );
        }
    }
}
