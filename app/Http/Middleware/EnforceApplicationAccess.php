<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Application;
use App\Models\User;
use App\Services\AuthorizeErrorResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceApplicationAccess
{
    public function __construct(private readonly AuthorizeErrorResponse $errors) {}

    /**
     * A stock OIDC client trusts the ID token and never calls /api/userinfo,
     * which is the only other place access is checked. Without this, every
     * signed-in user could sign in to every application, inactive ones too.
     *
     * canLaunch rather than canAccess: an admin's first sign-in to a newly
     * registered app is what grants them access, at userinfo. See ID-80.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs('passport.authorizations.authorize')) {
            return $next($request);
        }

        $user = $request->user();
        $clientId = $request->query('client_id');

        if (! $user instanceof User || ! is_string($clientId) || $clientId === '') {
            return $next($request);
        }

        $application = Application::where('oauth_client_id', $clientId)->first();

        if ($application instanceof Application && (! $application->active || ! $user->canLaunch($application))) {
            return $this->errors->for($request, 'access_denied', 'You do not have access to this application.', Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
