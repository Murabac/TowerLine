<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canTask('users.manage');
    }

    public function view(User $user, User $model): bool
    {
        return $user->canTask('users.manage') || $user->is($model);
    }

    public function create(User $user): bool
    {
        return $user->canTask('users.manage');
    }

    public function update(User $user, User $model): bool
    {
        // Editing includes setting the password, so nobody edits an account that can do more than theirs.
        return $user->canTask('users.manage') && $user->canGrantRole($model->role);
    }

    public function delete(User $user, User $model): bool
    {
        return $this->update($user, $model)
            && ! $user->is($model)
            && ! $model->isDeactivated()
            && ! $model->isLastActiveAdmin();
    }
}
