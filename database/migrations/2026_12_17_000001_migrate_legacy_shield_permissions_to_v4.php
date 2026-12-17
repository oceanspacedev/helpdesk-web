<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const ACTION_PREFIXES = [
        'force_delete_any_' => 'ForceDeleteAny',
        'force_delete_' => 'ForceDelete',
        'delete_any_' => 'DeleteAny',
        'delete_' => 'Delete',
        'restore_any_' => 'RestoreAny',
        'restore_' => 'Restore',
        'view_any_' => 'ViewAny',
        'view_' => 'View',
        'create_' => 'Create',
        'update_' => 'Update',
        'replicate_' => 'Replicate',
        'reorder_' => 'Reorder',
    ];

    private const SUBJECTS = [
        'business::entity' => 'BusinessEntity',
        'comment' => 'Comment',
        'exception' => 'Exception',
        'integration' => 'Integration',
        'problem::category' => 'ProblemCategory',
        'role' => 'Role',
        'ticket' => 'Ticket',
        'ticket::status' => 'TicketStatus',
        'unit' => 'Unit',
        'unit::sla' => 'UnitSla',
        'user' => 'User',
    ];

    /**
     * Permission komentar yang diperiksa CommentPolicy.
     */
    private const COMMENT_PERMISSIONS = [
        'ViewAny:Comment',
        'View:Comment',
        'Create:Comment',
        'Update:Comment',
        'Delete:Comment',
    ];

    /**
     * Role RoleSeeder yang menulis komentar walaupun grant tiketnya hanya baca.
     */
    private const INTERACTIVE_ROLES = [
        'Super Admin',
        'Master Admin',
        'Admin Unit',
        'Staff Unit',
        'User',
    ];

    private const COMMENT_MODERATOR_ROLES = [
        'Super Admin',
        'Master Admin',
        'Admin Unit',
        'Staff Unit',
    ];

    /**
     * Memigrasikan grant permission Shield v3 (snake_case) pada database yang
     * sudah ada ke penamaan Shield v4 (Action:Subject) tanpa menghapus baris
     * lama (dibiarkan untuk ditinjau lewat `permissions:prune-stale`).
     *
     * Role atau model yang sudah memegang permission Shield v4 (Action:Subject)
     * sebelum migrasi ini berjalan dianggap sudah diatur di Shield v4 dan tidak
     * disentuh, supaya grant v4 yang sengaja dicabut tidak muncul lagi dari
     * baris lama. Grant setiap role (terjemahan dan komentar) ditulis dalam
     * satu INSERT, jadi role yang gagal di tengah jalan tetap belum termigrasi
     * dan dikerjakan utuh saat migrasi diulang.
     */
    public function up(): void
    {
        $tables = config('permission.table_names');
        $columns = config('permission.column_names');
        $permissionKey = $columns['permission_pivot_key'] ?? 'permission_id';
        $roleKey = $columns['role_pivot_key'] ?? 'role_id';
        $modelKey = ($columns['model_morph_key'] ?? '') ?: 'model_id';

        if (! Schema::hasTable($tables['permissions'])
            || ! Schema::hasTable($tables['roles'])
            || ! Schema::hasTable($tables['role_has_permissions'])
            || ! Schema::hasTable($tables['model_has_permissions'])) {
            return;
        }

        $guard = 'web';
        $allPermissions = DB::table($tables['permissions'])
            ->where('guard_name', $guard)
            ->pluck('name', 'id');
        $legacyNames = $allPermissions->filter(fn (string $name): bool => $this->translateLegacyName($name) !== null);

        if ($legacyNames->isEmpty()) {
            return;
        }

        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $v4PermIds = $allPermissions
            ->filter(fn (string $name): bool => $this->isV4Name($name))
            ->keys();
        $alreadyMigratedRoleIds = DB::table($tables['role_has_permissions'])
            ->whereIn($permissionKey, $v4PermIds)
            ->pluck($roleKey)
            ->flip();
        $alreadyMigratedDirectModels = DB::table($tables['model_has_permissions'])
            ->whereIn($permissionKey, $v4PermIds)
            ->get(['model_type', $modelKey])
            ->mapWithKeys(fn (object $grant): array => [$grant->model_type.'#'.$grant->{$modelKey} => true]);

        $v4Ids = $this->ensurePermissions(
            $tables['permissions'],
            $guard,
            $legacyNames->map(fn (string $name): string => $this->translateLegacyName($name))
                ->merge(self::COMMENT_PERMISSIONS)
                ->unique()
                ->values()
                ->all(),
        );
        $v4IdFor = fn (string $v4Name): int => $v4Ids[strtolower($v4Name)];

        $roleGrants = DB::table($tables['role_has_permissions'])
            ->whereIn($permissionKey, $legacyNames->keys())
            ->orderBy($roleKey)
            ->get([$roleKey, $permissionKey])
            ->reject(fn (object $grant): bool => isset($alreadyMigratedRoleIds[$grant->{$roleKey}]))
            ->groupBy($roleKey);
        $roleNames = DB::table($tables['roles'])
            ->whereIn('id', $roleGrants->keys())
            ->pluck('name', 'id');

        foreach ($roleGrants as $roleId => $grants) {
            $heldLegacyNames = $grants->map(fn (object $grant): string => $legacyNames[$grant->{$permissionKey}]);
            $grantNames = $heldLegacyNames
                ->map(fn (string $name): string => $this->translateLegacyName($name))
                ->merge($this->commentPermissionsFor((string) ($roleNames[$roleId] ?? ''), $heldLegacyNames))
                ->unique();

            DB::table($tables['role_has_permissions'])->insertOrIgnore(
                $grantNames
                    ->map(fn (string $name): array => [$permissionKey => $v4IdFor($name), $roleKey => $roleId])
                    ->values()
                    ->all(),
            );
        }

        $directGrants = DB::table($tables['model_has_permissions'])
            ->whereIn($permissionKey, $legacyNames->keys())
            ->orderBy('model_type')
            ->orderBy($modelKey)
            ->get([$permissionKey, 'model_type', $modelKey])
            ->reject(fn (object $grant): bool => isset($alreadyMigratedDirectModels[$grant->model_type.'#'.$grant->{$modelKey}]))
            ->groupBy(fn (object $grant): string => $grant->model_type.'#'.$grant->{$modelKey});

        foreach ($directGrants as $grants) {
            DB::table($tables['model_has_permissions'])->insertOrIgnore(
                $grants
                    ->map(fn (object $grant): array => [
                        $permissionKey => $v4IdFor($this->translateLegacyName($legacyNames[$grant->{$permissionKey}])),
                        $modelKey => $grant->{$modelKey},
                        'model_type' => $grant->model_type,
                    ])
                    ->values()
                    ->all(),
            );
        }

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Tidak ada yang dikembalikan supaya grant aktif tidak hilang saat rollback.
    }

    private function translateLegacyName(string $legacyName): ?string
    {
        foreach (self::ACTION_PREFIXES as $prefix => $action) {
            if (! str_starts_with($legacyName, $prefix)) {
                continue;
            }

            $subject = substr($legacyName, strlen($prefix));
            if (isset(self::SUBJECTS[$subject])) {
                return $action.':'.self::SUBJECTS[$subject];
            }

            return null;
        }

        return null;
    }

    /**
     * Shield v4 memakai format `Action:Subject` (satu titik dua), sedangkan v3
     * memakai snake_case, spasi/tanda hubung, atau dua titik dua (`business::entity`).
     */
    private function isV4Name(string $name): bool
    {
        return preg_match('/\A[A-Za-z0-9]+:[A-Za-z0-9]+\z/', $name) === 1;
    }

    /**
     * Di Shield v3 komentar mengikuti grant tiket. Role yang bisa membuat atau
     * mengubah tiket (atau role bawaan RoleSeeder) ikut menulis komentar; role
     * yang hanya melihat tiket hanya melihat komentar.
     *
     * @param  Collection<int, string>  $heldLegacyNames
     * @return list<string>
     */
    private function commentPermissionsFor(string $roleName, Collection $heldLegacyNames): array
    {
        if (! $heldLegacyNames->contains('view_ticket')) {
            return [];
        }

        $isInteractive = in_array($roleName, self::INTERACTIVE_ROLES, true)
            || $heldLegacyNames->contains('create_ticket')
            || $heldLegacyNames->contains('update_ticket');

        if (! $isInteractive) {
            return ['ViewAny:Comment', 'View:Comment'];
        }

        $names = ['ViewAny:Comment', 'View:Comment', 'Create:Comment', 'Update:Comment'];
        if (in_array($roleName, self::COMMENT_MODERATOR_ROLES, true)) {
            $names[] = 'Delete:Comment';
        }

        return $names;
    }

    /**
     * Kuncinya huruf kecil: pada collation MySQL `utf8mb4_unicode_ci` baris
     * yang sudah ada bisa berbeda huruf besar-kecil dari nama yang diminta.
     *
     * @param  list<string>  $names
     * @return array<string, int>
     */
    private function ensurePermissions(string $permissionsTable, string $guard, array $names): array
    {
        $now = now();

        DB::table($permissionsTable)->insertOrIgnore(array_map(fn (string $name): array => [
            'name' => $name,
            'guard_name' => $guard,
            'created_at' => $now,
            'updated_at' => $now,
        ], $names));

        return DB::table($permissionsTable)
            ->where('guard_name', $guard)
            ->whereIn('name', $names)
            ->get(['id', 'name'])
            ->mapWithKeys(fn (object $row): array => [strtolower($row->name) => (int) $row->id])
            ->all();
    }
};
