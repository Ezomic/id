<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OAuthClient;
use Illuminate\Http\Request;
use Laravel\Passport\ClientRepository;
use Symfony\Component\HttpFoundation\Response;

final class AuthorizeErrorResponse
{
    public function __construct(private readonly ClientRepository $clients) {}

    /**
     * Errors go back to the app only when both the client and the redirect URI
     * are ones ID registered. Otherwise this would be an open redirect for
     * anyone who can type a query string, so those get a plain error page with
     * the given status instead.
     */
    public function for(Request $request, string $error, string $description, int $fallbackStatus): Response
    {
        $redirectUri = $this->registeredRedirectUri($request);

        abort_if($redirectUri === null, $fallbackStatus, $description);

        $query = ['error' => $error, 'error_description' => $description];
        $state = $request->query('state');

        if (is_string($state) && $state !== '') {
            $query['state'] = $state;
        }

        return redirect()->away($redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').http_build_query($query));
    }

    private function registeredRedirectUri(Request $request): ?string
    {
        $clientId = $request->query('client_id');
        $redirectUri = $request->query('redirect_uri');

        if (! is_string($clientId) || $clientId === '' || ! is_string($redirectUri) || $redirectUri === '') {
            return null;
        }

        $client = $this->clients->findActive($clientId);

        return $client instanceof OAuthClient && in_array($redirectUri, $client->redirect_uris, true)
            ? $redirectUri
            : null;
    }
}
