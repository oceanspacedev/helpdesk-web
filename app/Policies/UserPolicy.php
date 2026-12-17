<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Dibuat Shield, lalu ditambah aturan untuk akun Super Admin. Jalankan
 * `shield:generate` dengan `--ignore-existing-policies` agar file ini tidak
 * tertimpa.
 */
class UserPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:User');
    }

    public function view(AuthUser $authUser): bool
    {
        return $authUser->can('View:User');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:User');
    }

    public function update(AuthUser $authUser, ?User $user = null): bool
    {
        return $authUser->can('Update:User') && ! $this->isSuperAdmin($user);
    }

    public function delete(AuthUser $authUser, ?User $user = null): bool
    {
        return $authUser->can('Delete:User') && ! $this->isSuperAdmin($user);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:User');
    }

    public function restore(AuthUser $authUser, ?User $user = null): bool
    {
        return $authUser->can('Restore:User') && ! $this->isSuperAdmin($user);
    }

    public function forceDelete(AuthUser $authUser, ?User $user = null): bool
    {
        return $authUser->can('ForceDelete:User') && ! $this->isSuperAdmin($user);
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:User');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:User');
    }

    public function replicate(AuthUser $authUser): bool
    {
        return $authUser->can('Replicate:User');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:User');
    }

    /**
     * "Masuk sebagai" (filament-impersonate). Siapa yang bisa dimasuki diatur
     * User::canBeImpersonated().
     */
    public function impersonate(AuthUser $authUser): bool
    {
        return $authUser->can('Impersonate:User');
    }

    /**
     * Akun Super Admin hanya bisa diubah, dihapus, atau dipulihkan oleh Super
     * Admin (lolos lewat Gate::before). Tanpa aturan ini pemegang Update:User
     * bisa mengganti password, email, atau nomor HP Super Admin lalu masuk
     * sebagai dia.
     */
    private function isSuperAdmin(?User $user): bool
    {
        return $user?->isSuperAdmin() ?? false;
    }
}
