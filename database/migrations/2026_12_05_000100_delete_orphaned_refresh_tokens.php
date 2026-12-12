<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * passport:purge used to delete access tokens a week after they expired while
 * their refresh tokens lived 30 days. Revocation finds refresh tokens through
 * their access token, so the ones left behind could no longer be revoked. The
 * purge now keeps access tokens long enough; this removes the strays it left.
 * See ID-131.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('oauth_refresh_tokens')
            ->whereNotIn('access_token_id', DB::table('oauth_access_tokens')->select('id'))
            ->delete();
    }

    public function down(): void {}
};
