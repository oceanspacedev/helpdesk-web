<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
     *
     * Baris yang hanya berbeda huruf besar-kecil dari nama katalog (misalnya
     * `view:ticket` untuk `View:Ticket`) diganti namanya di tempat, karena
     * collation MySQL `utf8mb4_unicode_ci` menolak baris baru dengan nama itu.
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
        $permissionsTable = $permissionClass::query()->getModel()->getTable();
        $rowsByLowerName = DB::table($permissionsTable)
            ->where('guard_name', $guard)
            ->orderBy('id')
            ->get(['id', 'name'])
            ->groupBy(fn (object $row): string => strtolower((string) $row->name));

        $created = 0;
        $normalized = 0;

        foreach ($catalog as $name) {
            $variants = $rowsByLowerName->get(strtolower($name), collect());

            if ($variants->containsStrict('name', $name)) {
                continue;
            }

            if ($variants->isEmpty()) {
                $permissionClass::create(['name' => $name, 'guard_name' => $guard]);
                $created++;

                continue;
            }

            $this->renameCaseVariants($permissionsTable, $variants, $name);
            $normalized++;
        }

        $registrar->forgetCachedPermissions();

        $unattached = $permissionClass::query()
            ->where('guard_name', $guard)
            ->whereNotIn('id', $superAdmin->permissions()->pluck('id'))
            ->get();

        if ($unattached->isNotEmpty()) {
            $superAdmin->givePermissionTo($unattached);
        }

        $registrar->forgetCachedPermissions();

        if ($normalized > 0) {
            $this->info(sprintf('%d permission diganti namanya agar sama persis dengan katalog.', $normalized));
        }

        $this->info(sprintf(
            '%d permission dibuat, %d permission dipasang ke role %s.',
            $created,
            $unattached->count(),
            $superAdmin->name,
        ));

        return self::SUCCESS;
    }

    /**
     * Baris pertama dipertahankan (id dan grant-nya tetap) lalu diganti
     * namanya. Grant milik baris kembaran dipindah ke baris itu sebelum
     * kembarannya dihapus.
     *
     * @param  Collection<int, object{id: int, name: string}>  $variants
     */
    private function renameCaseVariants(string $permissionsTable, Collection $variants, string $name): void
    {
        $permissionKey = config('permission.column_names.permission_pivot_key') ?? 'permission_id';
        $pivotTables = [
            config('permission.table_names.role_has_permissions'),
            config('permission.table_names.model_has_permissions'),
        ];
        $keeperId = $variants->first()->id;
        $duplicateIds = $variants->skip(1)->pluck('id')->all();

        DB::transaction(function () use ($permissionsTable, $permissionKey, $pivotTables, $keeperId, $duplicateIds, $name): void {
            if ($duplicateIds !== []) {
                foreach ($pivotTables as $pivotTable) {
                    $grants = DB::table($pivotTable)
                        ->whereIn($permissionKey, $duplicateIds)
                        ->get()
                        ->map(fn (object $grant): array => [...(array) $grant, $permissionKey => $keeperId])
                        ->all();

                    if ($grants !== []) {
                        DB::table($pivotTable)->insertOrIgnore($grants);
                    }

                    DB::table($pivotTable)->whereIn($permissionKey, $duplicateIds)->delete();
                }

                DB::table($permissionsTable)->whereIn('id', $duplicateIds)->delete();
            }

            DB::table($permissionsTable)->where('id', $keeperId)->update(['name' => $name]);
        });
    }
}
