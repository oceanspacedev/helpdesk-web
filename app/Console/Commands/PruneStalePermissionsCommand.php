<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

class PruneStalePermissionsCommand extends Command
{
    protected $signature = 'permissions:prune-stale {--force : Hapus baris yang terdaftar}';

    protected $description = 'Daftar permission yang tidak lagi dikenal aplikasi; hapus hanya dengan --force';

    /**
     * Permission usang: baris guard panel yang tidak ada di katalog yang
     * dibuat permissions:sync-super-role (sisa penamaan Shield lama atau
     * policy yang sudah dihapus). Tanpa --force perintah ini hanya membaca.
     * Sengaja tidak dipanggil dari migrasi, seeder, atau perintah sinkron:
     * daftarnya harus dibaca orang dulu.
     */
    public function handle(): int
    {
        $registrar = app(PermissionRegistrar::class);
        $stale = PermissionCatalog::stalePermissions();

        if ($stale->isEmpty()) {
            $this->info('Tidak ada permission usang.');

            return self::SUCCESS;
        }

        $tables = config('permission.table_names');
        $ids = $stale->modelKeys();
        $roleCounts = DB::table($tables['role_has_permissions'])
            ->whereIn($registrar->pivotPermission, $ids)
            ->selectRaw($registrar->pivotPermission.' as permission_id, count(*) as total')
            ->groupBy($registrar->pivotPermission)
            ->pluck('total', 'permission_id');
        $userCounts = DB::table($tables['model_has_permissions'])
            ->whereIn($registrar->pivotPermission, $ids)
            ->where('model_type', (new User)->getMorphClass())
            ->selectRaw($registrar->pivotPermission.' as permission_id, count(*) as total')
            ->groupBy($registrar->pivotPermission)
            ->pluck('total', 'permission_id');

        $this->table(
            ['Permission', 'Role pemegang', 'User pemegang langsung'],
            $stale->map(fn ($permission): array => [
                $permission->name,
                (int) ($roleCounts[$permission->getKey()] ?? 0),
                (int) ($userCounts[$permission->getKey()] ?? 0),
            ])->all(),
        );

        if (! $this->option('force')) {
            $this->line($stale->count().' permission usang ditemukan. Jalankan dengan --force untuk menghapusnya.');

            return self::SUCCESS;
        }

        // Lewat model: baris pivot role dan user ikut dilepas.
        DB::transaction(fn () => $stale->each->delete());
        $registrar->forgetCachedPermissions();

        $this->info($stale->count().' permission usang dihapus.');

        return self::SUCCESS;
    }
}
