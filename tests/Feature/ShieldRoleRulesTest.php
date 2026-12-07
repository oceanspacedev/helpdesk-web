<?php

namespace Tests\Feature;

use App\Models\Priority;
use App\Models\User;
use App\Policies\RolePolicy;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\CreateRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ListRoles;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Database\Seeders\RoleSeeder;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use ReflectionClass;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\CreatesPermissionSchema;
use Tests\TestCase;

/**
 * Aturan Shield helpdesk: katalog permission sama dengan yang diperiksa kode,
 * Super Admin memegang semua permission, hanya Super Admin yang mengatur
 * role, dan role sistem tidak bisa dihapus atau diganti namanya.
 */
class ShieldRoleRulesTest extends TestCase
{
    use CreatesPermissionSchema;

    private const SYSTEM_ROLES = ['Super Admin', 'Master Admin', 'Admin Unit', 'Staff Unit', 'User'];

    /**
     * Ditawarkan di halaman Roles tetapi tidak diperiksa kode. Shield
     * menggabungkan policies.methods ke setiap resource (policies.merge), jadi
     * kotaknya tidak bisa dihilangkan per resource tanpa mengubah semua
     * resource lain.
     */
    private const OFFERED_BUT_NOT_ENFORCED = [
        // RolePolicy: selain melihat, role hanya diatur Super Admin (Gate::before).
        'Create:Role', 'Update:Role', 'Delete:Role', 'DeleteAny:Role', 'Restore:Role', 'ForceDelete:Role',
        'ForceDeleteAny:Role', 'RestoreAny:Role', 'Replicate:Role', 'Reorder:Role',
        // IntegrationPolicy tidak punya method ini: integrasi tidak bisa
        // dipulihkan, dihapus massal, diduplikasi, atau diurutkan.
        'DeleteAny:Integration', 'Restore:Integration', 'ForceDelete:Integration', 'ForceDeleteAny:Integration',
        'RestoreAny:Integration', 'Replicate:Integration', 'Reorder:Integration',
    ];

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPermissionSchema();
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_every_permission_the_code_checks_is_offered_on_the_roles_page(): void
    {
        $offered = FilamentShield::getEntitiesPermissions();

        foreach ([...$this->keysCheckedByCode(), ...$this->keysGrantedByRoleSeeder()] as $key) {
            $this->assertTrue(in_array($key, $offered, true), $key.' diperiksa kode atau diberikan seeder, tetapi tidak ada di halaman Roles.');
        }
    }

    public function test_every_permission_offered_on_the_roles_page_is_checked_by_the_code(): void
    {
        $offered = FilamentShield::getEntitiesPermissions();
        $checked = $this->keysCheckedByCode();

        $this->assertSame(count($offered), count(array_unique($offered)));

        foreach ($offered as $key) {
            $this->assertTrue(
                in_array($key, $checked, true) || in_array($key, self::OFFERED_BUT_NOT_ENFORCED, true),
                $key.' ditawarkan di halaman Roles, tetapi tidak diperiksa kode.',
            );
        }

        foreach (self::OFFERED_BUT_NOT_ENFORCED as $key) {
            $this->assertTrue(in_array($key, $offered, true), $key.' sudah tidak ditawarkan; hapus dari daftar pengecualian.');
            $this->assertFalse(in_array($key, $checked, true), $key.' sekarang diperiksa kode; hapus dari daftar pengecualian.');
        }
    }

    public function test_catalog_has_no_page_or_widget_permissions_and_keeps_custom_keys_as_written(): void
    {
        $this->assertFalse(config('filament-shield.permissions.format_custom_permission_keys'));
        $this->assertSame(
            array_keys(config('filament-shield.custom_permissions')),
            array_keys(FilamentShield::getCustomPermissions()),
        );

        // Tab halaman dan widget mati, jadi permission-nya akan terlepas setiap role disimpan.
        $this->assertSame([], FilamentShield::getPages());
        $this->assertSame([], FilamentShield::getWidgets());

        foreach (FilamentShield::getEntitiesPermissions() as $key) {
            $this->assertStringStartsNotWith('View:Sla', $key);
        }
    }

    public function test_saving_each_system_role_unchanged_keeps_its_permissions(): void
    {
        $this->seedRoles();
        $this->actingAs($this->makeUser('Super Admin'));

        foreach (self::SYSTEM_ROLES as $name) {
            $before = $this->permissionNames($name);
            $this->assertNotSame([], $before, $name);

            Livewire::test(EditRole::class, ['record' => Role::findByName($name)->getKey()])
                ->call('save')
                ->assertHasNoFormErrors();

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->assertSame($before, $this->permissionNames($name), $name);
        }

        $this->assertSame(Permission::query()->count(), count($this->permissionNames('Super Admin')));
    }

    public function test_sync_command_gives_super_admin_every_permission_and_touches_nothing_else(): void
    {
        Role::create(['name' => 'Super Admin', 'guard_name' => 'web']);
        $masterAdmin = Role::create(['name' => 'Master Admin', 'guard_name' => 'web']);
        // Baris lama yang sudah tidak ada di katalog dan permission guard lain.
        $stale = Permission::create(['name' => 'view_any_activity', 'guard_name' => 'web']);
        Permission::create(['name' => 'View:Ticket', 'guard_name' => 'api']);
        $masterAdmin->givePermissionTo($stale);
        $policies = $this->policyFiles();

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('132 permission dibuat, 133 permission dipasang ke role Super Admin.')
            ->assertSuccessful();

        $catalog = FilamentShield::getEntitiesPermissions();
        $webPermissions = Permission::query()->where('guard_name', 'web')->pluck('name')->sort()->values()->all();
        $this->assertSame(collect([...$catalog, 'view_any_activity'])->sort()->values()->all(), $webPermissions);
        $this->assertSame($webPermissions, $this->permissionNames('Super Admin'));
        $this->assertSame(['view_any_activity'], $this->permissionNames('Master Admin'));
        $this->assertSame(1, Permission::query()->where('guard_name', 'api')->count());

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 permission dibuat, 0 permission dipasang ke role Super Admin.')
            ->assertSuccessful();
        $this->assertSame($webPermissions, $this->permissionNames('Super Admin'));

        // Permission yang dilepas dari Super Admin di halaman Roles kembali.
        Role::findByName('Super Admin')->revokePermissionTo(['Update:User', 'Impersonate:User']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertCount(131, $this->permissionNames('Super Admin'));

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('0 permission dibuat, 2 permission dipasang ke role Super Admin.')
            ->assertSuccessful();

        $this->assertSame($webPermissions, $this->permissionNames('Super Admin'));
        $this->assertSame(['view_any_activity'], $this->permissionNames('Master Admin'));
        $this->assertSame(['Master Admin', 'Super Admin'], Role::query()->orderBy('name')->pluck('name')->all());
        $this->assertSame($policies, $this->policyFiles(), 'Perintah sinkron tidak boleh menulis policy.');
    }

    public function test_sync_command_fails_without_the_super_admin_role_and_changes_nothing(): void
    {
        Role::create(['name' => 'Master Admin', 'guard_name' => 'web']);

        $this->artisan('permissions:sync-super-role')
            ->expectsOutputToContain('Role Super Admin tidak ditemukan.')
            ->assertFailed();

        $this->assertSame(0, Permission::query()->count());
        $this->assertSame(['Master Admin'], Role::query()->pluck('name')->all());
    }

    public function test_sync_migration_runs_the_command_and_skips_a_database_without_the_role(): void
    {
        $migration = require database_path('migrations/2026_12_06_000003_sync_super_role_permissions.php');
        $policies = $this->policyFiles();

        $migration->up();
        $this->assertSame(0, Permission::query()->count());
        $this->assertSame(0, Role::query()->count());

        $this->seedRoles();
        Role::findByName('Super Admin')->syncPermissions([]);
        Permission::query()->where('name', 'like', '%:Ticket')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $others = collect(self::SYSTEM_ROLES)->skip(1)->mapWithKeys(fn (string $name): array => [$name => $this->permissionNames($name)])->all();

        $migration->up();
        $migration->up();

        $this->assertSame(
            collect(FilamentShield::getEntitiesPermissions())->sort()->values()->all(),
            $this->permissionNames('Super Admin'),
        );
        foreach ($others as $name => $permissions) {
            $this->assertSame($permissions, $this->permissionNames($name), $name);
        }
        $this->assertSame($policies, $this->policyFiles());
    }

    public function test_only_super_admin_creates_updates_and_deletes_roles(): void
    {
        $this->seedRoles();
        $custom = Role::create(['name' => 'Auditor', 'guard_name' => 'web']);
        // Semua kotak Role dicentang: tetap tidak cukup untuk mengatur role.
        Role::findByName('Master Admin')->givePermissionTo(Permission::query()->where('name', 'like', '%:Role')->get());
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $masterAdmin = $this->makeUser('Master Admin');
        $this->actingAs($masterAdmin);

        $this->assertTrue($masterAdmin->can('viewAny', Role::class));
        $this->assertTrue($masterAdmin->can('view', $custom));
        $this->assertFalse($masterAdmin->can('create', Role::class));
        $this->assertFalse($masterAdmin->can('deleteAny', Role::class));
        foreach (['update', 'delete', 'restore', 'forceDelete', 'replicate'] as $ability) {
            $this->assertFalse($masterAdmin->can($ability, $custom), $ability);
            $this->assertFalse($masterAdmin->can($ability, Role::findByName('Master Admin')), $ability.' role sendiri');
        }

        Livewire::test(ListRoles::class)->assertOk();
        Livewire::test(CreateRole::class)->assertForbidden();
        Livewire::test(EditRole::class, ['record' => $custom->getKey()])->assertForbidden();
        Livewire::test(EditRole::class, ['record' => Role::findByName('Master Admin')->getKey()])->assertForbidden();

        $staff = $this->makeUser('Staff Unit');
        $this->actingAs($staff);
        $this->assertFalse($staff->can('viewAny', Role::class));
        $this->assertFalse($staff->can('update', $custom));

        $superAdmin = $this->makeUser('Super Admin');
        $this->actingAs($superAdmin);

        $this->assertTrue($superAdmin->can('create', Role::class));
        $this->assertTrue($superAdmin->can('update', $custom));
        $this->assertTrue($superAdmin->can('delete', $custom));

        Livewire::test(CreateRole::class)->assertOk();
        Livewire::test(EditRole::class, ['record' => $custom->getKey()])
            ->fillForm(['name' => 'Auditor Internal'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Auditor Internal', $custom->fresh()->name);

        Livewire::test(EditRole::class, ['record' => $custom->getKey()])
            ->callAction(DeleteAction::class);
        $this->assertNull(Role::query()->find($custom->getKey()));
    }

    public function test_role_policy_is_the_one_registered_for_the_shield_role_resource(): void
    {
        $this->assertSame(Role::class, RoleResource::getModel());
        $this->assertInstanceOf(RolePolicy::class, Gate::getPolicyFor(Role::class));
        $this->assertTrue(config('filament-shield.register_role_policy'));
    }

    public function test_system_roles_cannot_be_deleted_or_renamed(): void
    {
        $this->seedRoles();
        $this->assertSame(self::SYSTEM_ROLES, User::systemRoleNames());
        $this->assertSame('Super Admin', User::superAdminRoleName());
        $this->actingAs($this->makeUser('Super Admin'));

        foreach (self::SYSTEM_ROLES as $name) {
            $role = Role::findByName($name);
            $permissions = $this->permissionNames($name);

            $this->assertFalse($role->delete(), $name);

            try {
                $role->update(['name' => $name.' Baru']);
                $this->fail($name.' tidak boleh diganti namanya.');
            } catch (ValidationException $exception) {
                $this->assertSame(
                    ['data.name' => ['Nama role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.']],
                    $exception->errors(),
                );
            }

            Livewire::test(EditRole::class, ['record' => $role->getKey()])
                ->fillForm(['name' => $name.' Baru'])
                ->call('save')
                ->assertHasFormErrors(['name']);

            Livewire::test(EditRole::class, ['record' => $role->getKey()])
                ->callAction(DeleteAction::class)
                ->assertNotified('Data tidak dapat dihapus');

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->assertSame($name, Role::query()->findOrFail($role->getKey())->name);
            $this->assertSame($permissions, $this->permissionNames($name), $name);
        }

        // Permission role sistem tetap bisa diubah, dan role lain tetap bebas.
        Role::findByName('Staff Unit')->givePermissionTo('Delete:Ticket');
        $this->assertTrue(Role::findByName('Staff Unit')->hasPermissionTo('Delete:Ticket'));

        $custom = Role::create(['name' => 'Auditor', 'guard_name' => 'web']);
        $custom->update(['name' => 'Auditor Internal']);
        $this->assertTrue($custom->delete());
    }

    public function test_system_roles_cannot_leave_the_web_guard(): void
    {
        $this->seedRoles();
        $this->actingAs($this->makeUser('Super Admin'));

        foreach (self::SYSTEM_ROLES as $name) {
            $role = Role::findByName($name);
            $permissions = $this->permissionNames($name);

            try {
                $role->update(['guard_name' => 'api']);
                $this->fail('Guard '.$name.' tidak boleh diubah.');
            } catch (ValidationException $exception) {
                $this->assertSame(
                    ['data.guard_name' => ['Guard role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.']],
                    $exception->errors(),
                );
            }

            Livewire::test(EditRole::class, ['record' => $role->getKey()])
                ->fillForm(['guard_name' => 'api'])
                ->call('save')
                ->assertHasFormErrors(['guard_name']);

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->assertSame('web', Role::query()->findOrFail($role->getKey())->guard_name, $name);
            $this->assertSame($permissions, $this->permissionNames($name), $name);
        }

        // Role lain tetap bebas.
        $custom = Role::create(['name' => 'Auditor', 'guard_name' => 'web']);
        $custom->update(['guard_name' => 'api']);
        $this->assertSame('api', $custom->fresh()->guard_name);
    }

    public function test_super_admin_passes_every_gate_even_without_the_permission_rows(): void
    {
        $this->seedRoles();
        Role::findByName('Super Admin')->syncPermissions([]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $superAdmin = $this->makeUser('Super Admin');

        $this->assertTrue($superAdmin->isSuperAdmin());
        $this->assertTrue($superAdmin->hasGlobalTicketAccess());
        foreach (['ViewAny:User', 'Delete:Ticket', 'Impersonate:User', 'Update:Role'] as $permission) {
            $this->assertTrue($superAdmin->can($permission), $permission);
        }
        $this->assertTrue($superAdmin->can('update', Role::findByName('Admin Unit')));

        $masterAdmin = $this->makeUser('Master Admin');
        $this->assertFalse($masterAdmin->isSuperAdmin());
        $this->assertTrue($masterAdmin->hasGlobalTicketAccess());
        $this->assertFalse($this->makeUser('Admin Unit')->hasGlobalTicketAccess());
        $this->assertSame(['Super Admin', 'Master Admin'], User::globalTicketAccessRoleNames());
    }

    public function test_dead_policies_and_the_unused_role_model_are_gone(): void
    {
        foreach (['Policies/ActivityPolicy.php', 'Policies/PermissionPolicy.php', 'Policies/PriorityPolicy.php', 'Models/Role.php'] as $file) {
            $this->assertFileDoesNotExist(app_path($file));
        }

        $this->assertNull(Gate::getPolicyFor(Permission::class));
        $this->assertNull(Gate::getPolicyFor(Priority::class));
    }

    /**
     * Role dan permission seperti hasil `db:seed`: katalog Shield lalu RoleSeeder.
     */
    private function seedRoles(): void
    {
        Role::create(['name' => 'Super Admin', 'guard_name' => 'web']);
        $this->assertSame(0, Artisan::call('permissions:sync-super-role'));
        $this->seed(RoleSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @return list<string>
     */
    private function permissionNames(string $role): array
    {
        return Role::findByName($role)->permissions()->pluck('name')->sort()->values()->all();
    }

    /**
     * String berbentuk key permission ('Aksi:Subjek') di app/ dan routes/:
     * policy, ObservabilityAccess, dan pemeriksaan can() lain.
     *
     * @return list<string>
     */
    private function keysCheckedByCode(): array
    {
        $keys = [];

        foreach (Finder::create()->files()->name('*.php')->in([app_path(), base_path('routes')]) as $file) {
            preg_match_all('/[\'"]([A-Z][A-Za-z]*:[A-Z][A-Za-z]*)[\'"]/', $file->getContents(), $matches);
            $keys = [...$keys, ...$matches[1]];
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return list<string>
     */
    private function keysGrantedByRoleSeeder(): array
    {
        preg_match_all(
            '/\'([A-Z][A-Za-z]*:[A-Z][A-Za-z]*)\'/',
            File::get((new ReflectionClass(RoleSeeder::class))->getFileName()),
            $matches,
        );

        $this->assertNotSame([], $matches[1]);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return array<string, string>
     */
    private function policyFiles(): array
    {
        return collect(File::allFiles(app_path('Policies')))
            ->mapWithKeys(fn ($file): array => [$file->getRelativePathname() => hash_file('sha256', $file->getPathname())])
            ->sortKeys()
            ->all();
    }

    private function makeUser(string $role): User
    {
        $this->sequence++;

        $user = User::create([
            'name' => $role.' '.$this->sequence,
            'email' => 'shield-'.$this->sequence.'@example.test',
            'email_verified_at' => now(),
            'email_verified_via' => 'admin',
            'password' => 'secret-'.$this->sequence,
            'phone' => sprintf('62812009%05d', $this->sequence),
            'is_active' => true,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }
}
