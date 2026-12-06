<?php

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

        $hasSuperAdmin = DB::table($tables['roles'])
            ->where('name', config('filament-shield.super_admin.name', 'Super Admin'))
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
