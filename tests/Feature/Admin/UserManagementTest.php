<?php

use App\Models\AccessAudit;
use App\Models\Application;
use App\Models\User;

it('lets an admin create a user with app access', function () {
    confirmSession();
    $admin = User::factory()->admin()->create();
    $app = Application::create(['name' => 'Tracker', 'slug' => 'tracker']);

    $this->actingAs($admin)
        ->post(route('admin.users.store'), [
            'name' => 'New Person',
            'email' => 'new@example.com',
            'is_admin' => false,
            'applications' => [$app->id],
        ])
        ->assertSessionHasNoErrors();

    $user = User::where('email', 'new@example.com')->firstOrFail();
    expect($user->canAccess($app))->toBeTrue();
});

it('forbids non-admins from the admin area', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('admin.users.index'))
        ->assertForbidden();
});

it('syncs a user\'s application access', function () {
    $admin = User::factory()->admin()->create();
    $tracker = Application::create(['name' => 'Tracker', 'slug' => 'tracker']);
    $zero = Application::create(['name' => 'Zero', 'slug' => 'zero']);

    $user = User::factory()->create();
    $user->applications()->attach($tracker);

    $this->actingAs($admin)
        ->put(route('admin.users.access.update', $user), ['applications' => [$zero->id]])
        ->assertSessionHasNoErrors();

    expect($user->canAccess($zero))->toBeTrue()
        ->and($user->canAccess($tracker))->toBeFalse();
});

it('audits an administrator created from the UI as a promotion', function () {
    confirmSession();
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->post(route('admin.users.store'), [
            'name' => 'New Admin',
            'email' => 'new-admin@example.com',
            'is_admin' => true,
        ])
        ->assertSessionHasNoErrors();

    $created = User::where('email', 'new-admin@example.com')->firstOrFail();

    expect($created->is_admin)->toBeTrue()
        ->and(AccessAudit::where('action', 'admin_promote')->where('subject_user_id', $created->id)->exists())->toBeTrue();
});

it('does not audit a promotion for a user created without the admin role', function () {
    confirmSession();
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->post(route('admin.users.store'), [
            'name' => 'New Person',
            'email' => 'new@example.com',
            'is_admin' => false,
        ])
        ->assertSessionHasNoErrors();

    expect(User::where('email', 'new@example.com')->value('is_admin'))->toBeFalsy()
        ->and(AccessAudit::query()->whereIn('action', ['admin_promote', 'admin_demote'])->exists())->toBeFalse();
});

it('asks a session that has not re-authenticated to confirm before creating a user', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->post(route('admin.users.store'), [
            'name' => 'Attacker',
            'email' => 'attacker@example.com',
            'is_admin' => true,
            'invite' => true,
        ])
        ->assertRedirect(route('reauthenticate.show'));

    expect(User::where('email', 'attacker@example.com')->exists())->toBeFalse();
});
