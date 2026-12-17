<?php

use Illuminate\Database\Migrations\Migration;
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

        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $guard = 'web';
        $now = now();
        $legacyRows = DB::table($tables['permissions'])
            ->where('guard_name', $guard)
            ->get(['id', 'name']);

        $viewTicketLegacyId = null;

        foreach ($legacyRows as $legacy) {
            $v4Name = $this->translateLegacyName((string) $legacy->name);
            if ($v4Name === null) {
                continue;
            }

            if ($legacy->name === 'view_ticket') {
                $viewTicketLegacyId = (int) $legacy->id;
            }

            DB::table($tables['permissions'])->insertOrIgnore([
                'name' => $v4Name,
                'guard_name' => $guard,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $v4Id = DB::table($tables['permissions'])
                ->where('name', $v4Name)
                ->where('guard_name', $guard)
                ->value('id');

            if ($v4Id === null) {
                continue;
            }

            $roleIds = DB::table($tables['role_has_permissions'])
                ->where($permissionKey, $legacy->id)
                ->pluck($roleKey);

            foreach ($roleIds as $roleId) {
                DB::table($tables['role_has_permissions'])->insertOrIgnore([
                    $permissionKey => $v4Id,
                    $roleKey => $roleId,
                ]);
            }

            $directGrants = DB::table($tables['model_has_permissions'])
                ->where($permissionKey, $legacy->id)
                ->get([$modelKey, 'model_type']);

            foreach ($directGrants as $grant) {
                DB::table($tables['model_has_permissions'])->insertOrIgnore([
                    $permissionKey => $v4Id,
                    $modelKey => $grant->{$modelKey},
                    'model_type' => $grant->model_type,
                ]);
            }
        }

        if ($viewTicketLegacyId !== null) {
            $this->backfillCommentPermissions($tables, $permissionKey, $roleKey, $guard, $viewTicketLegacyId, $now);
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
     * @param  array<string, string>  $tables
     */
    private function backfillCommentPermissions(
        array $tables,
        string $permissionKey,
        string $roleKey,
        string $guard,
        int $viewTicketLegacyId,
        mixed $now,
    ): void {
        $commentPerms = [
            'ViewAny:Comment',
            'View:Comment',
            'Create:Comment',
            'Update:Comment',
            'Delete:Comment',
        ];

        foreach ($commentPerms as $permName) {
            DB::table($tables['permissions'])->insertOrIgnore([
                'name' => $permName,
                'guard_name' => $guard,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $permIds = DB::table($tables['permissions'])
            ->whereIn('name', $commentPerms)
            ->where('guard_name', $guard)
            ->pluck('id', 'name');

        $allCommentPermIds = DB::table($tables['permissions'])
            ->where('guard_name', $guard)
            ->where('name', 'like', '%:Comment')
            ->pluck('id');

        $ticketViewerRoleIds = DB::table($tables['role_has_permissions'])
            ->where($permissionKey, $viewTicketLegacyId)
            ->pluck($roleKey);

        if ($ticketViewerRoleIds->isEmpty()) {
            return;
        }

        $roles = DB::table($tables['roles'])
            ->whereIn('id', $ticketViewerRoleIds)
            ->where('guard_name', $guard)
            ->get(['id', 'name']);

        foreach ($roles as $role) {
            $hasAnyCommentPerm = DB::table($tables['role_has_permissions'])
                ->where($roleKey, $role->id)
                ->whereIn($permissionKey, $allCommentPermIds)
                ->exists();

            if ($hasAnyCommentPerm) {
                continue;
            }

            $grantNames = ['ViewAny:Comment', 'View:Comment', 'Create:Comment', 'Update:Comment'];
            if (in_array($role->name, self::COMMENT_MODERATOR_ROLES, true)) {
                $grantNames[] = 'Delete:Comment';
            }

            foreach ($grantNames as $grantName) {
                if (isset($permIds[$grantName])) {
                    DB::table($tables['role_has_permissions'])->insertOrIgnore([
                        $permissionKey => $permIds[$grantName],
                        $roleKey => $role->id,
                    ]);
                }
            }
        }
    }
};
