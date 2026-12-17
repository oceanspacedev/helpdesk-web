<?php

use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Super Admin harus memegang semua permission yang ada, supaya halaman
     * Roles menampilkan keadaan sebenarnya dan deploy yang hanya menjalankan
     * `migrate` ikut mendapatkannya. Instalasi baru belum punya role: di sana
     * seeder yang membuatnya.
     */
    public function up(): void
    {
        $tables = config('permission.table_names');

        if (! Schema::hasTable($tables['permissions'])
            || ! Schema::hasTable($tables['roles'])
            || ! Schema::hasTable($tables['role_has_permissions'])) {
            return;
        }

        // Guard dibaca lebih dulu: PermissionCatalog memuat ulang config Shield
        // dari file bila config di-cache, dan nama role ikut config itu.
        $guard = PermissionCatalog::guard();
        $hasSuperAdmin = DB::table($tables['roles'])
            ->where('name', User::superAdminRoleName())
            ->where('guard_name', $guard)
            ->exists();

        if (! $hasSuperAdmin) {
            return;
        }

        if (Artisan::call('permissions:sync-super-role') !== 0) {
            throw new RuntimeException('permissions:sync-super-role gagal: '.trim(Artisan::output()));
        }
    }

    public function down(): void
    {
        // Tidak ada yang dikembalikan: permission dan grant lama tidak dicatat.
    }
};
