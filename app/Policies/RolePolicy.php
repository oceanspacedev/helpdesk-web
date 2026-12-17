<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;
use Spatie\Permission\Models\Role;

/**
 * Melihat role diatur permission. Membuat, mengubah, dan menghapus role hanya
 * untuk Super Admin: siapa pun yang bisa mengubah role bisa mencentang
 * permission apa saja, termasuk untuk role-nya sendiri. Jalankan
 * `shield:generate` dengan `--ignore-existing-policies` agar file ini tidak
 * tertimpa.
 */
class RolePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Role');
    }

    public function view(AuthUser $authUser, Role $role): bool
    {
        return $authUser->can('View:Role');
    }

    public function create(AuthUser $authUser): bool
    {
        return $this->isSuperAdmin($authUser);
    }

    public function update(AuthUser $authUser, Role $role): bool
    {
        return $this->isSuperAdmin($authUser);
    }

    public function delete(AuthUser $authUser, Role $role): bool
    {
        return $this->isSuperAdmin($authUser);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $this->isSuperAdmin($authUser);
    }

    private function isSuperAdmin(AuthUser $authUser): bool
    {
        return $authUser instanceof User && $authUser->isSuperAdmin();
    }
}
