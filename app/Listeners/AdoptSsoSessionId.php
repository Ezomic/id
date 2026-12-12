<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use App\Services\SsoSessionId;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;

class AdoptSsoSessionId
{
    public function __construct(
        private readonly Request $request,
        private readonly SsoSessionId $ssoSessionId,
    ) {}

    public function handle(Login $event): void
    {
        if ($event->user instanceof User && $this->request->hasSession()) {
            $this->ssoSessionId->adopt($this->request, $event->user);
        }
    }
}
