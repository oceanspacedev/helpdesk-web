<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Filament\Resources\UserResource\RelationManagers\RolesRelationManager;
use App\Models\Unit;
use App\Models\User;
use App\Services\Integrations\HelpdeskReporterRegistrationService;
use App\Services\TalentaEmployeeSync;
use Database\Seeders\RoleSeeder;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesHelpdeskIntegrationSchema;
use Tests\TestCase;

/**
 * Akun Super Admin hanya bisa diubah Super Admin. Siapa pun yang bisa
 * mengganti password, email, atau nomor HP-nya bisa masuk sebagai dia dan
 * memegang semua hak lewat Gate::before.
 */
class SuperAdminAccountProtectionTest extends TestCase
{
    use CreatesHelpdeskIntegrationSchema;

    private const SKIPPED = 'Akun Super Admin tidak disinkron dari file.';

    private Unit $it;

    private int $sequence = 0;

    private string $employeeFile;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['user_entities', 'role_has_permissions', 'model_has_permissions', 'permissions'] as $table) {
            Schema::dropIfExists($table);
        }

        $this->createTestSchema();
        Schema::create('permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name')->default('web');
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });
        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->primary(['permission_id', 'model_id', 'model_type']);
        });
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['permission_id', 'role_id']);
        });
        Schema::create('user_entities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->morphs('entity');
            $table->timestamps();
            $table->unique(['user_id', 'entity_id', 'entity_type']);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach ([
            'ViewAny:User', 'View:User', 'Create:User', 'Update:User', 'Delete:User',
            'DeleteAny:User', 'Restore:User', 'RestoreAny:User', 'ForceDelete:User', 'ForceDeleteAny:User',
            'ViewAny:Role',
        ] as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }
        $this->seed(RoleSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->employeeFile = sys_get_temp_dir().'/talenta-test-'.uniqid('', true).'/talenta-list-employee.json';
        config()->set('services.talenta.employee_file', $this->employeeFile);

        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->it = Unit::create(['name' => 'IT']);
    }

    protected function tearDown(): void
    {
        if (isset($this->employeeFile)) {
            File::deleteDirectory(dirname($this->employeeFile));
        }

        parent::tearDown();
    }

    public function test_master_admin_cannot_open_or_change_a_super_admin_account(): void
    {
        // Izin pulihkan dan hapus permanen diberikan supaya penolakan di bawah
        // hanya bisa datang dari aturan target Super Admin.
        Role::findByName('Master Admin', 'web')->givePermissionTo(['Restore:User', 'ForceDelete:User']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);
        $masterAdmin = $this->makeUser('Master Admin');

        $this->actingAs($masterAdmin);

        foreach (['update', 'delete', 'restore', 'forceDelete'] as $ability) {
            $this->assertFalse($masterAdmin->can($ability, $superAdmin), $ability.' Super Admin');
            $this->assertTrue($masterAdmin->can($ability, $staff), $ability.' staff');
        }

        // Halaman Edit adalah tempat password, email, dan nomor HP diganti.
        Livewire::test(EditUser::class, ['record' => $superAdmin->getRouteKey()])
            ->assertForbidden();

        Livewire::test(ViewUser::class, ['record' => $superAdmin->getRouteKey()])
            ->assertOk()
            ->assertActionHidden('edit');

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$superAdmin, $staff])
            ->assertActionHidden(TestAction::make('edit')->table($superAdmin))
            ->assertActionVisible(TestAction::make('edit')->table($staff));

        $fresh = $superAdmin->fresh();
        $this->assertSame($superAdmin->password, $fresh->password);
        $this->assertSame($superAdmin->email, $fresh->email);
        $this->assertSame($superAdmin->phone, $fresh->phone);
        $this->assertTrue($fresh->is_active);
    }

    public function test_master_admin_still_edits_and_deletes_other_accounts(): void
    {
        $staff = $this->makeUser('Staff Unit', unit: $this->it);
        $masterAdmin = $this->makeUser('Master Admin');

        $this->actingAs($masterAdmin);

        Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
            ->assertOk()
            ->fillForm(['name' => 'Staff IT Baru'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Staff IT Baru', $staff->fresh()->name);
        $this->assertTrue($masterAdmin->can('update', $masterAdmin));
        $this->assertTrue($masterAdmin->can('delete', $staff));

        Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
            ->callAction('delete');

        $this->assertTrue($staff->fresh()->trashed());
    }

    public function test_super_admin_still_manages_other_super_admins(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $otherSuperAdmin = $this->makeUser('Super Admin');

        $this->actingAs($superAdmin);

        Livewire::test(EditUser::class, ['record' => $otherSuperAdmin->getRouteKey()])
            ->assertOk()
            ->fillForm(['name' => 'Super Admin Baru'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Super Admin Baru', $otherSuperAdmin->fresh()->name);

        foreach (['update', 'delete', 'restore', 'forceDelete'] as $ability) {
            $this->assertTrue($superAdmin->can($ability, $otherSuperAdmin), $ability.' Super Admin lain');
        }
    }

    public function test_super_admin_updates_a_talenta_synced_super_admin_in_the_form(): void
    {
        $finance = Unit::create(['name' => 'FINANCE']);

        // Dulu ikut sinkron Talenta, lalu dijadikan Super Admin. Sinkron kini
        // melewatinya, jadi form tidak boleh ikut mengunci datanya.
        $syncedSuperAdmin = $this->makeTalentaUser('Super Admin', '2010.01.01.01');
        $syncedStaff = $this->makeTalentaUser('Staff Unit', '2024.01.01.42');

        $this->actingAs($this->makeUser('Super Admin'));

        Livewire::test(EditUser::class, ['record' => $syncedSuperAdmin->getRouteKey()])
            ->assertFormFieldEnabled('name')
            ->assertFormFieldEnabled('unit_id')
            ->assertFormFieldEnabled('job_title')
            ->assertFormFieldEnabled('email')
            ->assertDontSee('Ubah di Talenta lalu import ulang JSON Talenta.')
            ->fillForm([
                'email' => 'pindah@example.test',
                'unit_id' => $finance->id,
                'job_title' => 'MANAGER FINANCE',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $syncedSuperAdmin->fresh();
        $this->assertSame('pindah@example.test', $fresh->email);
        $this->assertSame($finance->id, (int) $fresh->unit_id);
        $this->assertSame('MANAGER FINANCE', $fresh->job_title);
        // Alamat baru belum terverifikasi sampai pemiliknya membuktikannya.
        $this->assertNull($fresh->email_verified_via);

        // Akun karyawan lain tetap mengikuti Talenta, siapa pun yang mengedit.
        Livewire::test(EditUser::class, ['record' => $syncedStaff->getRouteKey()])
            ->assertFormFieldDisabled('name')
            ->assertFormFieldDisabled('unit_id')
            ->assertFormFieldDisabled('job_title')
            ->assertFormFieldDisabled('email')
            ->assertSee('Ubah di Talenta lalu import ulang JSON Talenta.');
    }

    public function test_bulk_actions_skip_super_admin_accounts(): void
    {
        // Peran bawaan Master Admin tidak punya izin massal. Diberikan di sini
        // untuk memastikan baris Super Admin tetap dilewati bila izin itu
        // suatu saat ditambahkan lewat Shield.
        Role::findByName('Master Admin', 'web')->givePermissionTo([
            'DeleteAny:User', 'Restore:User', 'RestoreAny:User', 'ForceDelete:User', 'ForceDeleteAny:User',
        ]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);
        $deletedSuperAdmin = $this->makeUser('Super Admin');
        $deletedSuperAdmin->delete();
        $deletedStaff = $this->makeUser('Staff Unit', unit: $this->it);
        $deletedStaff->delete();

        $this->actingAs($this->makeUser('Master Admin'));

        Livewire::test(ListUsers::class)
            ->selectTableRecords([$superAdmin->getKey(), $staff->getKey()])
            ->callAction(TestAction::make('delete')->table()->bulk());

        $this->assertFalse($superAdmin->fresh()->trashed());
        $this->assertTrue($staff->fresh()->trashed());

        Livewire::test(ListUsers::class)
            ->filterTable('trashed', true)
            ->selectTableRecords([$deletedSuperAdmin->getKey(), $deletedStaff->getKey()])
            ->callAction(TestAction::make('restore')->table()->bulk());

        $this->assertTrue($deletedSuperAdmin->fresh()->trashed());
        $this->assertFalse($deletedStaff->fresh()->trashed());

        Livewire::test(ListUsers::class)
            ->filterTable('trashed', true)
            ->selectTableRecords([$deletedSuperAdmin->getKey(), $staff->getKey()])
            ->callAction(TestAction::make('forceDelete')->table()->bulk());

        $this->assertNotNull(User::withTrashed()->find($deletedSuperAdmin->getKey()));
        $this->assertNull(User::withTrashed()->find($staff->getKey()));
    }

    public function test_talenta_import_by_master_admin_leaves_super_admin_accounts_alone(): void
    {
        $matchedByPhone = $this->makeUser('Super Admin');
        $matchedByNik = $this->makeUser('Super Admin', identity: '2010.01.01.01');

        $this->actingAs($this->makeUser('Master Admin'));

        // Nomor HP Super Admin terlihat oleh Master Admin, jadi file bisa
        // dibuat untuk menimpa emailnya lalu masuk lewat OTP email.
        $json = $this->talentaJson([
            $this->employee('2099.01.01.01', 'PENYUSUP', $matchedByPhone->phone, email: 'attacker@example.test'),
            $this->employee('2010.01.01.01', 'PENYUSUP DUA', '6281299990001', email: 'attacker-2@example.test'),
            $this->employee('2024.01.01.40', 'ANDI', '6281299990002'),
        ]);

        Livewire::test(ListUsers::class)
            ->callAction('importTalenta', data: [
                'file' => UploadedFile::fake()->createWithContent('talenta.json', $json),
                'apply' => true,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('Sinkron Talenta disimpan.');

        foreach ([$matchedByPhone, $matchedByNik] as $superAdmin) {
            $fresh = $superAdmin->fresh();
            $this->assertSame($superAdmin->email, $fresh->email);
            $this->assertSame('admin', $fresh->email_verified_via);
            $this->assertSame($superAdmin->identity, $fresh->identity);
            $this->assertSame($superAdmin->name, $fresh->name);
            $this->assertNull($fresh->talenta_synced_at);
            $this->assertTrue($fresh->is_active);
        }

        // Baris lain di file yang sama tetap diproses.
        $this->assertTrue(User::query()->where('identity', '2024.01.01.40')->exists());
    }

    public function test_sync_reports_super_admin_rows_as_skipped(): void
    {
        $superAdmin = $this->makeUser('Super Admin', identity: '2010.01.01.01');

        $report = app(TalentaEmployeeSync::class)->run([
            $this->employee('2010.01.01.01', 'ADMIN', $superAdmin->phone, email: 'attacker@example.test'),
        ], apply: true);

        $this->assertSame([self::SKIPPED], array_values($report['users_skipped']));
        $this->assertSame([], $report['users_updated']);
        $this->assertSame(0, $report['users_unchanged']);
        $this->assertSame($superAdmin->email, $superAdmin->fresh()->email);
    }

    public function test_public_form_profile_completion_leaves_super_admin_accounts_alone(): void
    {
        // Super Admin tanpa NIK dan pelapor biasa sama-sama belum lengkap.
        $superAdmin = $this->makeUser('Super Admin');
        $reporter = $this->makeUser('User');

        // File direktori yang diunggah lewat impor memuat nomor Super Admin.
        TalentaEmployeeSync::storeEmployeeFile($this->talentaJson([
            $this->employee('2099.01.01.01', 'PENYUSUP', $superAdmin->phone, email: 'attacker@example.test'),
            $this->employee('2024.01.01.41', 'RINA', $reporter->phone),
        ]));

        $service = app(HelpdeskReporterRegistrationService::class);

        $this->assertFalse($service->completeFromTalenta($superAdmin));
        $fresh = $superAdmin->fresh();
        $this->assertSame($superAdmin->email, $fresh->email);
        $this->assertSame('admin', $fresh->email_verified_via);
        $this->assertNull($fresh->identity);
        $this->assertNull($fresh->talenta_synced_at);

        // Direktori yang sama tetap melengkapi pelapor biasa.
        $this->assertTrue($service->completeFromTalenta($reporter));
        $this->assertSame('2024.01.01.41', $reporter->fresh()->identity);
    }

    public function test_only_super_admin_attaches_or_detaches_roles(): void
    {
        // Peran bawaan Master Admin tidak bisa melihat peran. Diberikan di sini
        // untuk memastikan izin itu saja tidak cukup untuk menambah peran.
        Role::findByName('Master Admin', 'web')->givePermissionTo('ViewAny:Role');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $superAdminRole = Role::findByName('Super Admin', 'web');
        $masterAdminRole = Role::findByName('Master Admin', 'web');
        $masterAdmin = $this->makeUser('Master Admin');

        $this->actingAs($masterAdmin);
        $roles = ['ownerRecord' => $masterAdmin, 'pageClass' => EditUser::class];

        Livewire::test(RolesRelationManager::class, $roles)
            ->assertOk()
            ->assertCanSeeTableRecords([$masterAdminRole])
            ->assertActionHidden(TestAction::make('attach')->table())
            ->assertActionHidden(TestAction::make('detach')->table($masterAdminRole))
            ->assertActionHidden(TestAction::make('detach')->table()->bulk());

        // Panggilan palsu lewat Livewire juga ditolak.
        Livewire::test(RolesRelationManager::class, $roles)
            ->call('mountAction', 'attach', [], ['table' => true])
            ->assertSet('mountedActions', [])
            ->set('selectedTableRecords', [(string) $masterAdminRole->getKey()])
            ->call('mountAction', 'detach', [], ['table' => true, 'bulk' => true])
            ->assertSet('mountedActions', []);

        try {
            Livewire::test(RolesRelationManager::class, $roles)
                ->set('mountedActions', [[
                    'name' => 'attach',
                    'arguments' => [],
                    'context' => ['table' => true],
                    'data' => ['recordId' => (string) $superAdminRole->getKey()],
                ]])
                ->call('callMountedAction');
        } catch (ActionNotResolvableException) {
            // Filament menolak aksi yang tersembunyi.
        }

        $this->assertFalse($masterAdmin->fresh()->isSuperAdmin());
        $this->assertTrue($masterAdmin->fresh()->hasRole('Master Admin'));

        $staff = $this->makeUser('Staff Unit', unit: $this->it);
        $this->actingAs($this->makeUser('Super Admin'));

        Livewire::test(RolesRelationManager::class, ['ownerRecord' => $staff, 'pageClass' => EditUser::class])
            ->assertActionVisible(TestAction::make('detach')->table()->bulk())
            ->assertActionVisible(TestAction::make('attach')->table())
            ->callAction(TestAction::make('attach')->table(), data: [
                'recordId' => Role::findByName('Admin Unit', 'web')->getKey(),
            ])
            ->assertHasNoActionErrors();

        $this->assertTrue($staff->fresh()->hasRole('Admin Unit'));
    }

    private function makeUser(string $role, ?Unit $unit = null, ?string $identity = null): User
    {
        $this->sequence++;

        $user = User::create([
            'name' => $role.' '.$this->sequence,
            'email' => 'protect-'.$this->sequence.'@example.test',
            'email_verified_at' => now(),
            'email_verified_via' => 'admin',
            'password' => 'secret-'.$this->sequence,
            'phone' => sprintf('62812008%05d', $this->sequence),
            'identity' => $identity,
            'unit_id' => $unit?->id,
            'is_active' => true,
        ]);
        $user->ensurePrimaryUnitMembership();
        $user->assignRole($role);

        return $user->fresh();
    }

    /**
     * Akun yang data kontrak dan emailnya pernah diisi sinkron Talenta.
     */
    private function makeTalentaUser(string $role, string $identity): User
    {
        $user = $this->makeUser($role, unit: $this->it, identity: $identity);
        $user->forceFill([
            'job_title' => 'STAFF IT',
            'email_verified_via' => User::EMAIL_VERIFIED_VIA_TALENTA,
            'talenta_synced_at' => now(),
        ])->save();

        $this->assertTrue($user->hasTalentaEmail());

        return $user->fresh();
    }

    /**
     * @param  list<array<string, mixed>>  $employees
     */
    private function talentaJson(array $employees): string
    {
        return (string) json_encode(['data' => ['data' => $employees]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function employee(string $nik, string $name, string $phone, ?string $email = null): array
    {
        return [
            'id_employee' => $nik,
            'first_name' => $name,
            'last_name' => '',
            'email' => $email,
            'mobile_phone' => $phone,
            'phone' => null,
            'branch' => 'PT Media Selular Indonesia',
            'organization' => 'IT',
            'job' => 'STAFF IT',
            'title' => 'STAFF',
        ];
    }
}
