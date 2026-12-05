<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Models\User;

class CreateUser
{
    public function __construct(private readonly SetAdminRole $setAdminRole) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data): User
    {
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'is_admin' => false,
        ]);

        if (filter_var($data['is_admin'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->setAdminRole->handle($user, true);
        }

        $user->applications()->sync(array_values(array_map(fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, is_array($data['applications'] ?? null) ? $data['applications'] : [])));

        return $user;
    }
}
