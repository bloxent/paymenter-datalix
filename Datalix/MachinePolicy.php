<?php

namespace Paymenter\Extensions\Servers\Datalix;

use App\Models\User;

/** Who may see services in the admin area may see the list, who may change them may change it. */
class MachinePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('admin.services.viewAny');
    }

    public function view(User $user): bool
    {
        return $user->hasPermission('admin.services.viewAny');
    }

    public function update(User $user): bool
    {
        return $user->hasPermission('admin.services.update');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user): bool
    {
        return false;
    }
}
