<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Fitur panel_user Shield hanya memberi role 'User' pada akun yang dibuat
     * lewat request web dan mencabutnya saat akun dihapus, jadi akun dari
     * perintah konsol, antrean, atau yang pernah dipulihkan bisa tanpa role.
     * Akun aktif tanpa role sama sekali diberi role 'User'.
     */
    public function up(): void
    {
        $tables = config('permission.table_names');
        $columns = config('permission.column_names');
        $roleKey = $columns['role_pivot_key'] ?? 'role_id';
        $modelKey = $columns['model_morph_key'] ?? 'model_id';

        if (! Schema::hasTable('users')
            || ! Schema::hasTable($tables['roles'])
            || ! Schema::hasTable($tables['model_has_roles'])) {
            return;
        }

        $roleId = DB::table($tables['roles'])
            ->where('name', User::DEFAULT_ROLE)
            ->where('guard_name', 'web')
            ->value('id');

        if ($roleId === null) {
            return;
        }

        $modelType = (new User)->getMorphClass();

        DB::table('users')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereNotExists(fn ($query) => $query
                ->from($tables['model_has_roles'])
                ->whereColumn($tables['model_has_roles'].'.'.$modelKey, 'users.id')
                ->where($tables['model_has_roles'].'.model_type', $modelType))
            ->orderBy('id')
            ->pluck('id')
            ->chunk(500)
            ->each(function ($userIds) use ($tables, $roleKey, $modelKey, $roleId, $modelType): void {
                DB::table($tables['model_has_roles'])->insertOrIgnore(
                    $userIds->map(fn ($userId): array => [
                        $roleKey => $roleId,
                        'model_type' => $modelType,
                        $modelKey => $userId,
                    ])->all(),
                );
            });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Tidak dikembalikan: akun yang diisi di sini tidak dicatat terpisah.
    }
};
