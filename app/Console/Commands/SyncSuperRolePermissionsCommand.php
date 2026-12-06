<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Console\Command;
use Spatie\Permission\PermissionRegistrar;

class SyncSuperRolePermissionsCommand extends Command
{
    protected $signature = 'permissions:sync-super-role';

    protected $description = 'Buat permission yang dikenal aplikasi dan pastikan role Super Admin memegang semuanya';

    /**
     * Daftar permission diambil dari katalog Shield (yang juga dipakai halaman
     * Roles), lalu barisnya dibuat di sini. shield:generate sengaja tidak
     * dipanggil: perintah itu bisa menulis policy (UserPolicy dan RolePolicy
     * diubah dengan tangan) dan membuat role Super Admin bila belum ada. Role
     * lain tidak disentuh dan tidak ada permission yang dilepas.
     */
    public function handle(): int
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        // Katalog dan guard dibaca lebih dulu: PermissionCatalog memuat ulang
        // config Shield dari file bila config di-cache, dan nama role di
        // bawah ikut config itu.
        $catalog = PermissionCatalog::names();
        $guard = PermissionCatalog::guard();
        $superAdmin = $registrar->getRoleClass()::query()
            ->where('name', User::superAdminRoleName())
            ->where('guard_name', $guard)
            ->first();

        if ($superAdmin === null) {
            $this->error('Role '.User::superAdminRoleName().' tidak ditemukan. Tidak ada yang diubah.');

            return self::FAILURE;
        }

        $permissionClass = $registrar->getPermissionClass();
        $existing = $permissionClass::query()->where('guard_name', $guard)->pluck('name')->all();
        $missing = array_values(array_diff($catalog, $existing));

        foreach ($missing as $name) {
            $permissionClass::create(['name' => $name, 'guard_name' => $guard]);
        }

        $unattached = $permissionClass::query()
            ->where('guard_name', $guard)
            ->whereNotIn('id', $superAdmin->permissions()->pluck('id'))
            ->get();

        if ($unattached->isNotEmpty()) {
            $superAdmin->givePermissionTo($unattached);
        }

        $registrar->forgetCachedPermissions();

        $this->info(sprintf(
            '%d permission dibuat, %d permission dipasang ke role %s.',
            count($missing),
            $unattached->count(),
            $superAdmin->name,
        ));

        return self::SUCCESS;
    }
}
