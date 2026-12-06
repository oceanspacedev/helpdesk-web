<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Horizon dan Log Viewer dijaga permission Shield (lihat
     * App\Support\ObservabilityAccess). Hanya Super Admin yang mendapatkannya
     * secara default; Master Admin tidak, walau punya akses tiket global.
     */
    private const PERMISSIONS = [
        'View:Horizon',
        'View:LogViewer',
        'Download:LogViewer',
        'Delete:LogViewer',
    ];

    public function up(): void
    {
        $tables = config('permission.table_names');
        $columns = config('permission.column_names');
        $permissionKey = $columns['permission_pivot_key'] ?? 'permission_id';
        $roleKey = $columns['role_pivot_key'] ?? 'role_id';

        if (! Schema::hasTable($tables['permissions'])
            || ! Schema::hasTable($tables['roles'])
            || ! Schema::hasTable($tables['role_has_permissions'])) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $now = now();
        foreach (self::PERMISSIONS as $name) {
            DB::table($tables['permissions'])->insertOrIgnore([
                'name' => $name,
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $permissionIds = DB::table($tables['permissions'])
            ->whereIn('name', self::PERMISSIONS)
            ->where('guard_name', 'web')
            ->pluck('id');
        $roleIds = DB::table($tables['roles'])
            ->where('name', 'Super Admin')
            ->where('guard_name', 'web')
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                DB::table($tables['role_has_permissions'])->insertOrIgnore([
                    $permissionKey => $permissionId,
                    $roleKey => $roleId,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $tables = config('permission.table_names');
        $columns = config('permission.column_names');
        $permissionKey = $columns['permission_pivot_key'] ?? 'permission_id';

        if (! Schema::hasTable($tables['permissions'])) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissionIds = DB::table($tables['permissions'])
            ->whereIn('name', self::PERMISSIONS)
            ->where('guard_name', 'web')
            ->pluck('id');

        foreach ([$tables['role_has_permissions'], $tables['model_has_permissions']] as $pivot) {
            if (Schema::hasTable($pivot)) {
                DB::table($pivot)->whereIn($permissionKey, $permissionIds)->delete();
            }
        }

        DB::table($tables['permissions'])->whereIn('id', $permissionIds)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
