<?php

namespace Tests\Feature;

use App\Models\User;
use BezhanSalleh\FilamentExceptions\Models\Exception as StoredExceptionRecord;
use BezhanSalleh\FilamentExceptions\StoredException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\CreatesPermissionSchema;
use Tests\TestCase;

/**
 * Migrasi upgrade 2026_12_17: grant Shield v3 ke penamaan v4, dan tabel
 * filament_exceptions_table ke skema serta format trace v4.
 */
class ShieldAndExceptionsV4MigrationTest extends TestCase
{
    use CreatesPermissionSchema;

    private const ALL_COMMENT = ['Create:Comment', 'Delete:Comment', 'Update:Comment', 'View:Comment', 'ViewAny:Comment'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPermissionSchema();
    }

    public function test_pure_v3_database_gets_translated_grants_and_comment_permissions(): void
    {
        $staff = $this->role('Staff Unit', ['view_any_ticket', 'view_ticket', 'create_ticket', 'update_ticket', 'view_user']);
        $reporter = $this->role('User', ['view_ticket', 'create_ticket', 'view_any_activity']);
        $this->directGrant(7, ['view_any_user', 'update_user']);
        $legacyCount = DB::table('permissions')->count();

        $this->migrateShield();
        $this->migrateShield();

        $this->assertSame(
            $this->sorted(['ViewAny:Ticket', 'View:Ticket', 'Create:Ticket', 'Update:Ticket', 'View:User', ...self::ALL_COMMENT]),
            $this->v4Names($this->rolePermissions($staff)),
        );
        $this->assertSame(
            $this->sorted(['View:Ticket', 'Create:Ticket', 'ViewAny:Comment', 'View:Comment', 'Create:Comment', 'Update:Comment']),
            $this->v4Names($this->rolePermissions($reporter)),
        );
        $this->assertSame(['Update:User', 'ViewAny:User'], $this->v4Names($this->directPermissions(7)));

        // Baris lama tetap ada untuk ditinjau permissions:prune-stale.
        $this->assertContains('view_ticket', $this->rolePermissions($staff));
        $this->assertContains('view_any_activity', $this->rolePermissions($reporter));
        $this->assertSame($legacyCount, DB::table('permissions')->where('name', 'not like', '%:%')->count());
    }

    public function test_role_and_user_already_on_v4_keep_revoked_permissions_revoked(): void
    {
        // Update:User dan Delete:User sudah dicabut di halaman Roles v4, baris lamanya masih terpasang.
        $managed = $this->role('Master Admin', ['view_user', 'update_user', 'delete_user', 'ViewAny:User', 'View:User']);
        $legacy = $this->role('Admin Unit', ['update_user']);
        $this->directGrant(1, ['update_user', 'View:User']);
        $this->directGrant(2, ['update_user']);
        $managedBefore = $this->rolePermissions($managed);

        $this->migrateShield();

        $this->assertSame($managedBefore, $this->rolePermissions($managed));
        $this->assertSame(['Update:User'], $this->v4Names($this->rolePermissions($legacy)));
        $this->assertSame(['View:User'], $this->v4Names($this->directPermissions(1)));
        $this->assertSame(['Update:User'], $this->v4Names($this->directPermissions(2)));
    }

    public function test_role_and_user_holding_impersonate_permission_do_not_regain_revoked_legacy_grants(): void
    {
        $impersonatorRole = $this->role('Support Agent', ['update_user', 'Impersonate:User']);
        $roleHolder = User::create([
            'name' => 'Role Holder',
            'email' => 'role-holder@example.test',
            'phone' => '6281200000011',
            'is_active' => true,
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => $impersonatorRole,
            'model_type' => User::class,
            'model_id' => $roleHolder->id,
        ]);

        $directHolder = User::create([
            'name' => 'Direct Holder',
            'email' => 'direct-holder@example.test',
            'phone' => '6281200000012',
            'is_active' => true,
        ]);
        $this->directGrant($directHolder->id, ['update_user', 'Impersonate:User']);

        $targetUser = User::create([
            'name' => 'Target User',
            'email' => 'target@example.test',
            'phone' => '6281200000013',
            'is_active' => true,
        ]);

        $this->migrateShield();

        $this->assertSame(['Impersonate:User'], $this->v4Names($this->rolePermissions($impersonatorRole)));
        $this->assertSame(['Impersonate:User'], $this->v4Names($this->directPermissions($directHolder->id)));
        $this->assertFalse($roleHolder->fresh()->can('update', $targetUser));
        $this->assertFalse($directHolder->fresh()->can('update', $targetUser));
    }

    public function test_role_and_user_holding_excluded_v4_page_or_widget_permissions_do_not_regain_revoked_legacy_grants(): void
    {
        $widgetRole = $this->role('Widget Viewer', ['update_user', 'View:SlaPerformanceWidget']);
        $pageRole = $this->role('Dashboard Viewer', ['update_user', 'View:Dashboard']);
        $widgetHolder = User::create([
            'name' => 'Widget Role Holder',
            'email' => 'widget-role-holder@example.test',
            'phone' => '6281200000021',
            'is_active' => true,
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => $widgetRole,
            'model_type' => User::class,
            'model_id' => $widgetHolder->id,
        ]);

        $pageHolder = User::create([
            'name' => 'Page Role Holder',
            'email' => 'page-role-holder@example.test',
            'phone' => '6281200000022',
            'is_active' => true,
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => $pageRole,
            'model_type' => User::class,
            'model_id' => $pageHolder->id,
        ]);

        $directHolder = User::create([
            'name' => 'Direct Widget Holder',
            'email' => 'direct-widget-holder@example.test',
            'phone' => '6281200000023',
            'is_active' => true,
        ]);
        $this->directGrant($directHolder->id, ['update_user', 'View:SlaPerformanceWidget', 'View:FilamentInfoWidget']);

        $targetUser = User::create([
            'name' => 'Target User Excluded V4',
            'email' => 'target-excluded-v4@example.test',
            'phone' => '6281200000024',
            'is_active' => true,
        ]);

        $this->assertFalse($widgetHolder->can('update', $targetUser));
        $this->assertFalse($pageHolder->can('update', $targetUser));
        $this->assertFalse($directHolder->can('update', $targetUser));

        $this->migrateShield();

        $this->assertSame(['View:SlaPerformanceWidget'], $this->v4Names($this->rolePermissions($widgetRole)));
        $this->assertSame(['View:Dashboard'], $this->v4Names($this->rolePermissions($pageRole)));
        $this->assertSame(['View:FilamentInfoWidget', 'View:SlaPerformanceWidget'], $this->v4Names($this->directPermissions($directHolder->id)));
        $this->assertFalse($widgetHolder->fresh()->can('update', $targetUser));
        $this->assertFalse($pageHolder->fresh()->can('update', $targetUser));
        $this->assertFalse($directHolder->fresh()->can('update', $targetUser));
    }

    public function test_role_that_only_viewed_tickets_only_views_comments(): void
    {
        $auditor = $this->role('Auditor', ['view_any_ticket', 'view_ticket']);
        $operator = $this->role('Operator', ['view_ticket', 'update_ticket']);

        $this->migrateShield();

        $this->assertSame(
            ['View:Comment', 'View:Ticket', 'ViewAny:Comment', 'ViewAny:Ticket'],
            $this->v4Names($this->rolePermissions($auditor)),
        );
        $this->assertSame(
            $this->sorted(['View:Ticket', 'Update:Ticket', 'ViewAny:Comment', 'View:Comment', 'Create:Comment', 'Update:Comment']),
            $this->v4Names($this->rolePermissions($operator)),
        );
    }

    public function test_stale_comment_grant_does_not_block_backfill_and_a_failed_run_resumes_cleanly(): void
    {
        $admin = $this->role('Admin Unit', ['view_ticket', 'delete_any_comment']);
        $viewer = $this->role('Pengamat', ['view_ticket', 'view_comment']);

        // Run pertama gagal tepat saat menulis grant role kedua.
        DB::statement("CREATE TRIGGER fail_viewer_grants BEFORE INSERT ON role_has_permissions WHEN NEW.role_id = {$viewer} BEGIN SELECT RAISE(ABORT, 'simulated failure'); END");

        try {
            $this->migrateShield();
            $this->fail('Run pertama seharusnya gagal.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('simulated failure', $exception->getMessage());
        }

        $this->assertSame(
            $this->sorted(['View:Ticket', 'DeleteAny:Comment', ...self::ALL_COMMENT]),
            $this->v4Names($this->rolePermissions($admin)),
        );
        $this->assertSame([], $this->v4Names($this->rolePermissions($viewer)));

        // Di antara dua run, Delete:Comment dicabut dari role yang sudah selesai.
        DB::table('role_has_permissions')
            ->where('role_id', $admin)
            ->where('permission_id', $this->permissionId('Delete:Comment'))
            ->delete();
        DB::statement('DROP TRIGGER fail_viewer_grants');

        $this->migrateShield();

        $this->assertSame(
            $this->sorted(['View:Ticket', 'DeleteAny:Comment', 'ViewAny:Comment', 'View:Comment', 'Create:Comment', 'Update:Comment']),
            $this->v4Names($this->rolePermissions($admin)),
        );
        $this->assertSame(
            ['View:Comment', 'View:Ticket', 'ViewAny:Comment'],
            $this->v4Names($this->rolePermissions($viewer)),
        );
    }

    public function test_legacy_exceptions_table_becomes_readable_and_writable_by_v4(): void
    {
        Schema::dropIfExists('filament_exceptions_table');
        (require database_path('migrations/2024_06_15_090158_create_filament_exceptions_table.php'))->up();

        $legacyTrace = implode("\n", [
            "#0 /var/www/app/Services/Example.php(30): App\\Services\\Example->run(42, 'hello, world an...', Object(App\\Models\\Ticket), Array, NULL, true, 1.5)",
            '#1 [internal function]: App\\Http\\Kernel->{closure:App\\Http\\Kernel::handle():12}()',
            '#2 /var/www/vendor/laravel/helpers.php(8): helper()',
            'custom stack line',
            '#3 {main}',
        ]);
        $id = DB::table('filament_exceptions_table')->insertGetId([
            'type' => 'RuntimeException',
            'code' => '0',
            'message' => 'Gagal',
            'file' => '/var/www/app/Services/Example.php',
            'line' => 12,
            'trace' => $legacyTrace,
            'method' => 'GET',
            'path' => 'admin/tickets',
            'query' => '[]',
            'body' => '',
            'cookies' => '[]',
            'headers' => '[]',
            'ip' => '127.0.0.1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (require database_path('migrations/2026_12_17_000002_upgrade_filament_exceptions_table_to_v4.php'))->up();

        $row = DB::table('filament_exceptions_table')->find($id);
        $this->assertNull($row->body);
        $this->assertSame([
            $this->frame('/var/www/app/Services/Example.php', 12),
            $this->frame('/var/www/app/Services/Example.php', 30, 'App\\Services\\Example', '->', 'run', [
                ['integer', 42],
                ['string', "'hello, world an...'"],
                ['object', 'App\\Models\\Ticket'],
                ['array', []],
                ['null', null],
                ['boolean', true],
                ['float', 1.5],
            ]),
            $this->frame('[internal function]', 0, 'App\\Http\\Kernel', '->', '{closure:App\\Http\\Kernel::handle():12}'),
            $this->frame('/var/www/vendor/laravel/helpers.php', 8, null, null, 'helper'),
            $this->frame('custom stack line', 0),
            $this->frame('{main}', 0),
        ], json_decode($row->trace, true, flags: JSON_THROW_ON_ERROR));

        $frames = (new StoredException(StoredExceptionRecord::query()->findOrFail($id)))->frames();
        $this->assertCount(6, $frames);
        $this->assertSame('run', $frames[1]->callable());
        $this->assertSame(['integer', 'string', 'object(App\\Models\\Ticket)', 'array', 'null', 'boolean', 'float'], $frames[1]->args());
        $this->assertSame('custom stack line', $frames[4]->file());

        foreach (['route_context', 'route_parameters', 'markdown'] as $column) {
            $this->assertTrue(Schema::hasColumn('filament_exceptions_table', $column), $column);
        }

        $record = StoredExceptionRecord::query()->create([
            'type' => 'RuntimeException',
            'code' => '0',
            'message' => 'Dari konsol',
            'file' => '/var/www/artisan',
            'line' => 3,
            'trace' => [$this->frame('/var/www/artisan', 3)],
            'method' => 'GET',
            'path' => '/',
            'ip' => null,
            'query' => [],
            'headers' => [],
            'body' => null,
            'cookies' => null,
            'route_context' => null,
            'route_parameters' => null,
            'markdown' => null,
        ]);
        $this->assertNull($record->fresh()->body);
    }

    private function migrateShield(): void
    {
        (require database_path('migrations/2026_12_17_000001_migrate_legacy_shield_permissions_to_v4.php'))->up();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function role(string $name, array $permissions): int
    {
        $roleId = DB::table('roles')->insertGetId(['name' => $name, 'guard_name' => 'web']);

        foreach ($permissions as $permission) {
            DB::table('role_has_permissions')->insert(['role_id' => $roleId, 'permission_id' => $this->permissionId($permission)]);
        }

        return $roleId;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function directGrant(int $userId, array $permissions): void
    {
        foreach ($permissions as $permission) {
            DB::table('model_has_permissions')->insert([
                'permission_id' => $this->permissionId($permission),
                'model_type' => User::class,
                'model_id' => $userId,
            ]);
        }
    }

    private function permissionId(string $name): int
    {
        DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web']);

        return (int) DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
    }

    /**
     * @return list<string>
     */
    private function rolePermissions(int $roleId): array
    {
        return DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('role_id', $roleId)
            ->orderBy('name')
            ->pluck('name')
            ->all();
    }

    /**
     * @return list<string>
     */
    private function directPermissions(int $userId): array
    {
        return DB::table('model_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'model_has_permissions.permission_id')
            ->where('model_type', User::class)
            ->where('model_id', $userId)
            ->orderBy('name')
            ->pluck('name')
            ->all();
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function v4Names(array $names): array
    {
        return array_values(array_filter($names, fn (string $name): bool => str_contains($name, ':')));
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    /**
     * @param  list<array{0: string, 1: mixed}>  $args
     * @return array{file: string, line: int, class: ?string, type: ?string, function: ?string, args: list<array{0: string, 1: mixed}>}
     */
    private function frame(string $file, int $line, ?string $class = null, ?string $type = null, ?string $function = null, array $args = []): array
    {
        return ['file' => $file, 'line' => $line, 'class' => $class, 'type' => $type, 'function' => $function, 'args' => $args];
    }
}
