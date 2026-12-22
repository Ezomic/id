<?php

declare(strict_types=1);

namespace App\Listeners;

use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

class DropLeftoverRememberCookie
{
    public function __construct(private readonly Request $request) {}

    /**
     * A remember-me cookie that no longer works, because the user was signed
     * out from elsewhere, stays in the browser. ForgetRememberedBrowsers takes
     * a cookie to mean the browser is kept signed in and renews it, so after a
     * sign-in without "Keep me signed in" the old one has to go.
     *
     * A session restored from the cookie fires Login too, with remember set.
     */
    public function handle(Login $event): void
    {
        $name = Auth::guard('web')->getRecallerName();

        if (! $event->remember && $this->request->cookies->has($name)) {
            Cookie::queue(Cookie::forget($name));
        }
    }
}
