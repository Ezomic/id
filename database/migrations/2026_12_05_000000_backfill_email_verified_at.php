<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Signing in with a code never marked the email verified, so apps on id-client
 * 0.4.2+ refused to provision or link these accounts. A successful code
 * sign-in proved the inbox. A passkey sign-in counts too: an account's first
 * sign-in is always a code or an invitation, and a passkey is only added once
 * signed in, so its code sign-in may just have aged out of the history. An email only
 * changes through ConfirmEmailChange, which verifies it, so these events
 * always belong to the current address. See ID-129.
 */
return new class extends Migration
{
    public function up(): void
    {
        $firstProof = DB::table('sign_in_events')
            ->join('users', 'users.id', '=', 'sign_in_events.user_id')
            ->whereNull('users.email_verified_at')
            ->where('sign_in_events.outcome', 'success')
            ->whereIn('sign_in_events.method', ['email_code', 'passkey'])
            ->orderBy('sign_in_events.created_at')
            ->get(['sign_in_events.user_id', 'sign_in_events.created_at'])
            ->unique('user_id');

        foreach ($firstProof as $event) {
            DB::table('users')
                ->where('id', $event->user_id)
                ->whereNull('email_verified_at')
                ->update(['email_verified_at' => $event->created_at]);
        }
    }

    /**
     * Backfilled values are indistinguishable from ones set at sign-in since,
     * so reversing this would discard real data.
     */
    public function down(): void {}
};
