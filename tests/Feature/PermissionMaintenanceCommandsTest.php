<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\PermissionCatalog;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesPermissionSchema;
use Tests\TestCase;

/**
 * permissions:prune-stale dan foundation:audit: keduanya memakai katalog yang
 * sama dengan permissions:sync-super-role.
 */
class PermissionMaintenanceCommandsTest extends TestCase
{
    use CreatesPermissionSchema;

    private const SYSTEM_ROLES = ['Super Admin', 'Master Admin', 'Admin Unit', 'Staff Unit', 'User'];

    /**
     * Sebagian baris lama yang dicatat laporan Fase 4.
     */
    private const STALE = [
        'view_any_activity', 'restore_any_activity', 'view_any_permission', 'restore_any_permission',
        'view-any Priority', 'force-delete Priority',
        'View:Dashboard', 'View:HelpdeskMcpSettings', 'View:MyProfile', 'View:MekayaChangePassword',
        'View:AccountWidget', 'View:OverlookWidget', 'View:TicketStatusesChart',
        'View:SlaPerformanceWidget', 'View:SlaPerformanceChart', 'View:SlaLevelChart',
        'DeleteAny:Comment', 'ForceDeleteAny:Comment', 'RestoreAny:Comment', 'Replicate:Comment', 'Reorder:Comment',
        // Katalog dibandingkan persis: beda huruf besar-kecil berarti usang.
        'view:ticket',
    ];

    private const AUDIT_TABLES = [
        'users', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions',
    ];

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPermissionSchema();
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_prune_lists_stale_permissions_with_their_holders_and_deletes_nothing_by_default(): void
    {
        $this->seedRolesWithStaleRows();
        $counts = $this->rowCounts();

        $this->assertSame(0, Artisan::call('permissions:prune-stale'));
        $output = Artisan::output();

        foreach (self::STALE as $name) {
            $this->assertStringContainsString($name, $output);
        }
        // Super Admin (lewat sync) dan Master Admin memegang view_any_activity; satu user memegangnya langsung.
        $this->assertMatchesRegularExpression('/\| view_any_activity\s+\| 2\s+\| 1\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| View:Dashboard\s+\| 1\s+\| 0\s+\|/', $output);
        $this->assertStringContainsString(
            count(self::STALE).' permission usang ditemukan. Jalankan dengan --force untuk menghapusnya.',
            $output,
        );
        // Kunci yang ditawarkan tetapi tidak diperiksa kode ada di katalog, jadi bukan usang.
        foreach (['Create:Role', 'Reorder:Role', 'Replicate:Integration', 'View:Horizon', 'Impersonate:User'] as $name) {
            $this->assertStringNotContainsString($name, $output);
        }
        $this->assertStringNotContainsString('dihapus', $output);
        $this->assertSame($counts, $this->rowCounts());
    }

    public function test_prune_with_force_deletes_exactly_the_stale_rows_and_keeps_the_catalog(): void
    {
        $this->seedRolesWithStaleRows();
        $catalog = collect(PermissionCatalog::names())->sort()->values()->all();
        $before = collect(self::SYSTEM_ROLES)
            ->mapWithKeys(fn (string $name): array => [$name => array_values(array_intersect($this->permissionNames($name), $catalog))])
            ->all();
        $this->assertContains('view_any_activity', $this->permissionNames('Master Admin'));

        $this->artisan('permissions:prune-stale', ['--force' => true])
            ->expectsOutputToContain(count(self::STALE).' permission usang dihapus.')
            ->assertSuccessful();

        $this->assertSame($catalog, Permission::query()->where('guard_name', 'web')->orderBy('name')->pluck('name')->sort()->values()->all());
        foreach ($before as $name => $permissions) {
            $this->assertSame($permissions, $this->permissionNames($name), $name);
        }
        $this->assertSame($catalog, $this->permissionNames('Super Admin'));

        // Guard lain tidak disentuh, dan tidak ada baris pivot yang tertinggal.
        $this->assertSame(['view_any_activity', 'View:Ticket'], Permission::query()->where('guard_name', 'api')->orderBy('id')->pluck('name')->all());
        $ids = Permission::query()->pluck('id');
        $this->assertSame(0, DB::table('role_has_permissions')->whereNotIn('permission_id', $ids)->count());
        $this->assertSame(0, DB::table('model_has_permissions')->whereNotIn('permission_id', $ids)->count());
        $this->assertSame(1, DB::table('model_has_permissions')->count(), 'Permission katalog yang dipegang langsung tetap ada.');

        $this->artisan('permissions:prune-stale', ['--force' => true])
            ->expectsOutputToContain('Tidak ada permission usang.')
            ->assertSuccessful();
        $this->artisan('permissions:prune-stale')
            ->expectsOutputToContain('Tidak ada permission usang.')
            ->assertSuccessful();

        // Sinkron sesudahnya tidak membuat atau memasang apa pun.
        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 permission dibuat, 0 permission dipasang ke role Super Admin.')
            ->assertSuccessful();

        // Role disimpan tanpa perubahan: permission-nya tetap.
        $this->actingAs($this->makeUser('Super Admin'));
        foreach (self::SYSTEM_ROLES as $name) {
            $permissions = $this->permissionNames($name);

            Livewire::test(EditRole::class, ['record' => Role::findByName($name)->getKey()])
                ->call('save')
                ->assertHasNoFormErrors();

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->assertSame($permissions, $this->permissionNames($name), $name);
        }
        $this->assertSame($catalog, $this->permissionNames('Super Admin'));
    }

    public function test_commands_read_the_shield_config_file_when_config_is_cached(): void
    {
        Role::create(['name' => 'Super Admin', 'guard_name' => 'web']);
        $fromFile = array_keys((require config_path('filament-shield.php'))['custom_permissions']);
        $this->assertContains('View:Horizon', $fromFile);

        // Config cache rilis sebelumnya: belum mengenal custom permission rilis ini.
        config(['filament-shield.custom_permissions' => ['Lama:Sekali' => 'Lama']]);
        $this->app->instance('config_loaded_from_cache', true);
        $this->assertTrue($this->app->configurationIsCached());

        $this->artisan('permissions:sync-super-role')->assertSuccessful();

        $names = Permission::query()->pluck('name')->all();
        foreach ($fromFile as $name) {
            $this->assertContains($name, $names);
        }
        $this->assertNotContains('Lama:Sekali', $names);

        config(['filament-shield.custom_permissions' => ['Lama:Sekali' => 'Lama']]);
        $this->artisan('permissions:prune-stale', ['--force' => true])
            ->expectsOutputToContain('Tidak ada permission usang.')
            ->assertSuccessful();
        $this->assertSame(count($names), Permission::query()->count());
    }

    public function test_catalog_uses_the_loaded_config_when_config_is_not_cached(): void
    {
        $this->assertFalse($this->app->configurationIsCached());
        config(['filament-shield.custom_permissions' => ['Lama:Sekali' => 'Lama']]);

        $names = PermissionCatalog::names();

        $this->assertContains('Lama:Sekali', $names);
        $this->assertNotContains('View:Horizon', $names);
        $this->assertSame('web', PermissionCatalog::guard());
    }

    public function test_sync_renames_a_case_variant_in_place_and_keeps_its_grants(): void
    {
        Role::create(['name' => 'Super Admin', 'guard_name' => 'web']);
        $this->assertSame(0, Artisan::call('permissions:sync-super-role'));
        $masterAdmin = Role::create(['name' => 'Master Admin', 'guard_name' => 'web']);

        // Nama katalog hanya ada dengan huruf berbeda, seperti baris lama di
        // MySQL. Kembarannya (hanya mungkin pada collation case-sensitive)
        // ikut dipegang role dan user.
        $keeperId = Permission::findByName('View:Ticket')->id;
        DB::table('permissions')->where('id', $keeperId)->update(['name' => 'view:ticket']);
        $twinId = DB::table('permissions')->insertGetId(['name' => 'VIEW:TICKET', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert([
            ['permission_id' => $keeperId, 'role_id' => $masterAdmin->id],
            ['permission_id' => $twinId, 'role_id' => $masterAdmin->id],
        ]);
        DB::table('model_has_permissions')->insert(['permission_id' => $twinId, 'model_type' => User::class, 'model_id' => 99]);
        $permissionCount = Permission::query()->count();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('1 permission diganti namanya agar sama persis dengan katalog.')
            ->expectsOutputToContain('0 permission dibuat, 0 permission dipasang ke role Super Admin.')
            ->assertSuccessful();

        $this->assertSame([$keeperId], DB::table('permissions')->whereRaw('lower(name) = ?', ['view:ticket'])->pluck('id')->all());
        $this->assertSame('View:Ticket', DB::table('permissions')->where('id', $keeperId)->value('name'));
        $this->assertSame($permissionCount - 1, Permission::query()->count());
        $this->assertTrue(Role::findByName('Super Admin')->hasPermissionTo('View:Ticket'));
        $this->assertSame([$keeperId], DB::table('role_has_permissions')->where('role_id', $masterAdmin->id)->pluck('permission_id')->all());
        $this->assertSame([$keeperId], DB::table('model_has_permissions')->where('model_id', 99)->pluck('permission_id')->all());

        $this->artisan('permissions:sync-super-role')
            ->doesntExpectOutputToContain('diganti namanya')
            ->expectsOutputToContain('0 permission dibuat, 0 permission dipasang ke role Super Admin.')
            ->assertSuccessful();
    }

    public function test_audit_prints_every_block_and_writes_nothing(): void
    {
        $this->seedRolesWithStaleRows();
        $superAdmin = $this->makeUser('Super Admin');
        $this->makeUser('Staff Unit');
        // Akun aktif tanpa role, akun nonaktif tanpa role, dan akun terhapus tanpa role.
        $this->makeUser(null);
        $this->makeUser(null, ['is_active' => false]);
        $this->makeUser(null)->delete();
        $direct = User::query()->where('name', 'Pemegang Langsung')->firstOrFail();
        Role::findByName('Master Admin')->givePermissionTo(['Update:Role', 'View:Horizon']);
        $direct->givePermissionTo('Impersonate:User');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Cache::flush();

        Queue::fake();
        Bus::fake();
        $counts = $this->rowCounts();
        DB::enableQueryLog();

        $this->assertSame(0, Artisan::call('foundation:audit'));
        $output = Artisan::output();

        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        foreach ([
            'Lingkungan (APP_ENV)',
            'Cache, antrean, dan prefix',
            'Role super dan jumlah pemegangnya',
            'Pemegang role Super Admin',
            'Role selain Super Admin yang memegang permission *:Role',
            'Pemegang permission observability dan impersonate',
            'Baris permission usang',
            'Role pemegang View:User',
            'QUEUE_CONNECTION dan ketersediaan Redis (hanya config)',
            'User aktif tanpa role',
            'Role pemegang ViewAny:Role, Update:Role, Create:Role, Delete:Role',
            'Role sistem',
            'Dicek manual di server',
            '/filament-impersonate/leave',
        ] as $title) {
            $this->assertStringContainsString($title, $output);
        }

        $this->assertStringNotContainsString('dilewati', $output);
        $this->assertStringContainsString('testing', $output);
        $this->assertMatchesRegularExpression('/\| Super Admin\s+\| web\s+\| 1\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| '.$superAdmin->id.'\s+\| '.$superAdmin->name.'\s+\| aktif\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| Master Admin\s+\| [A-Za-z:, ]*Update:Role/', $output);
        $this->assertMatchesRegularExpression('/\| View:Horizon\s+\| Master Admin, Super Admin\s+\| -\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| Impersonate:User\s+\| Super Admin\s+\| '.$direct->id.' Pemegang Langsung\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| Update:Role\s+\| Master Admin, Super Admin\s+\|/', $output);
        $this->assertStringContainsString(count(self::STALE).' baris', $output);
        // Pemegang Langsung (tanpa role) dan satu akun aktif tanpa role.
        $this->assertStringContainsString('2 user (migrasi backfill', $output);
        $this->assertMatchesRegularExpression('/\| Staff Unit\s+\| ya\s+\| web\s+\|/', $output);

        // Tidak ada data pribadi selain id dan nama.
        $this->assertStringNotContainsString('@example.test', $output);
        $this->assertStringNotContainsString('62812', $output);

        $this->assertSame($counts, $this->rowCounts());
        foreach ($queries as $query) {
            $this->assertMatchesRegularExpression('/^\s*(select|pragma)\b/i', $query, 'foundation:audit hanya boleh membaca.');
        }
        $this->assertFalse(Cache::store(config('permission.cache.store') === 'default' ? null : config('permission.cache.store'))
            ->has(config('permission.cache.key')), 'foundation:audit tidak boleh mengisi cache permission.');
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
        Bus::assertNothingBatched();
    }

    public function test_audit_skips_a_block_whose_table_is_missing_and_marks_missing_system_roles(): void
    {
        Role::create(['name' => 'Super Admin', 'guard_name' => 'web']);
        Schema::drop('model_has_permissions');

        $this->assertSame(0, Artisan::call('foundation:audit'));
        $output = Artisan::output();

        $this->assertStringContainsString('dilewati: tabel model_has_permissions tidak ada', $output);
        $this->assertSame(1, substr_count($output, 'dilewati'));
        $this->assertMatchesRegularExpression('/\| Super Admin\s+\| ya\s+\| web\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| Master Admin\s+\| tidak\s+\| -\s+\|/', $output);
        $this->assertStringContainsString('0 baris', $output);
    }

    /**
     * Role dan permission seperti hasil `db:seed`, lalu baris lama yang masih
     * ada di database produksi, sebagian dipegang role dan user.
     */
    private function seedRolesWithStaleRows(): void
    {
        Role::create(['name' => 'Super Admin', 'guard_name' => 'web']);
        $this->assertSame(0, Artisan::call('permissions:sync-super-role'));
        $this->seed(RoleSeeder::class);

        foreach (self::STALE as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }
        Permission::create(['name' => 'view_any_activity', 'guard_name' => 'api']);
        Permission::create(['name' => 'View:Ticket', 'guard_name' => 'api']);

        // Sinkron memasang baris usang ke Super Admin, seperti di server.
        $this->assertSame(0, Artisan::call('permissions:sync-super-role'));
        Role::findByName('Master Admin')->givePermissionTo(['view_any_activity', 'Reorder:Comment']);

        $user = $this->makeUser(null, ['name' => 'Pemegang Langsung']);
        $user->givePermissionTo(['view_any_activity', 'View:Ticket']);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @return array<string, int>
     */
    private function rowCounts(): array
    {
        return collect(self::AUDIT_TABLES)
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])
            ->all();
    }

    /**
     * @return list<string>
     */
    private function permissionNames(string $role): array
    {
        return Role::findByName($role)->permissions()->pluck('name')->sort()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeUser(?string $role, array $attributes = []): User
    {
        $this->sequence++;

        $user = User::create([
            'name' => ($role ?? 'Tanpa Role').' '.$this->sequence,
            'email' => 'maintenance-'.$this->sequence.'@example.test',
            'email_verified_at' => now(),
            'email_verified_via' => 'admin',
            'password' => 'secret-'.$this->sequence,
            'phone' => sprintf('62812008%05d', $this->sequence),
            'is_active' => true,
            ...$attributes,
        ]);

        if ($role === null) {
            // User::created memberi role 'User'; akun ini sengaja tanpa role.
            DB::table('model_has_roles')->where('model_id', $user->id)->delete();
        } else {
            $user->syncRoles([$role]);
        }

        return $user->fresh();
    }
}
