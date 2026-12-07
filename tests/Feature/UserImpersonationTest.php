<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Models\Priority;
use App\Models\ProblemCategory;
use App\Models\Ticket;
use App\Models\TicketStatus;
use App\Models\Unit;
use App\Models\User;
use App\Support\AuditedImpersonateManager;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Database\Seeders\RoleSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use Mockery\Matcher\Closure as ClosureMatcher;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\Events\LeaveImpersonation;
use STS\FilamentImpersonate\Facades\Impersonation;
use Tests\Concerns\CreatesHelpdeskIntegrationSchema;
use Tests\TestCase;

/**
 * "Masuk sebagai" hanya untuk pemegang permission Impersonate:User (bawaan:
 * Super Admin saja). Super Admin tidak bisa dimasuki: siapa pun yang masuk
 * sebagai Super Admin memegang semua hak lewat Gate::before. Pelaku lain hanya
 * bisa memasuki akun yang jangkauan data dan permission-nya tidak melebihi
 * miliknya.
 */
class UserImpersonationTest extends TestCase
{
    use CreatesHelpdeskIntegrationSchema;

    private const PERMISSION = 'Impersonate:User';

    private Unit $it;

    private Unit $hr;

    private int $sequence = 0;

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
            'ViewAny:User', 'View:User', 'Create:User', 'Update:User', 'Delete:User', self::PERMISSION,
            'ViewAny:Role', 'View:Role', 'Update:Role',
        ] as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }
        $this->seed(RoleSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        // Lokal bisa memakai APP_LOCALE=en; yang diuji adalah teks produksi.
        app()->setLocale('id');
        $this->it = Unit::create(['name' => 'IT']);
        $this->hr = Unit::create(['name' => 'HR']);
    }

    public function test_shield_offers_the_permission_under_the_user_resource(): void
    {
        $userResource = collect(FilamentShield::getResources())
            ->firstWhere('resourceFqcn', UserResource::class);

        $this->assertSame(self::PERMISSION, $userResource['permissions']['impersonate']['key']);
        $this->assertSame('Masuk sebagai akun lain', $userResource['permissions']['impersonate']['label']);

        app()->setLocale('en');
        $this->assertSame('Sign in as another account', FilamentShield::getAffixLabel('impersonate'));

        // Method tambahan ini hanya untuk resource User.
        foreach (FilamentShield::getResources() as $resource) {
            if ($resource['resourceFqcn'] !== UserResource::class) {
                $this->assertArrayNotHasKey('impersonate', $resource['permissions'], $resource['resourceFqcn']);
            }
        }
    }

    public function test_seeder_gives_the_permission_to_super_admin_only(): void
    {
        $this->assertTrue(Role::findByName('Super Admin')->hasPermissionTo(self::PERMISSION));

        foreach (['Master Admin', 'Admin Unit', 'Staff Unit', 'User'] as $role) {
            $this->assertFalse(Role::findByName($role)->hasPermissionTo(self::PERMISSION), $role);
        }
    }

    public function test_migration_creates_the_permission_and_grants_it_to_super_admin_only(): void
    {
        Permission::query()->where('name', self::PERMISSION)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $migration = require database_path('migrations/2026_12_06_000002_grant_impersonate_permission.php');
        $migration->up();
        $migration->up();

        $this->assertSame(1, Permission::query()->where('name', self::PERMISSION)->where('guard_name', 'web')->count());
        $this->assertTrue(Role::findByName('Super Admin')->hasPermissionTo(self::PERMISSION));

        foreach (['Master Admin', 'Admin Unit', 'Staff Unit', 'User'] as $role) {
            $this->assertFalse(Role::findByName($role)->hasPermissionTo(self::PERMISSION), $role);
            $this->assertFalse($this->makeUser($role)->canImpersonate(), $role);
        }

        $migration->down();

        $this->assertSame(0, Permission::query()->where('name', self::PERMISSION)->count());
        $this->assertSame(0, Role::findByName('Super Admin')->permissions()->where('name', self::PERMISSION)->count());
    }

    public function test_saving_a_role_on_the_roles_page_keeps_the_permission(): void
    {
        $masterAdmin = Role::findByName('Master Admin');
        $masterAdmin->givePermissionTo(self::PERMISSION);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->makeUser('Super Admin'));

        foreach (['Super Admin', 'Master Admin', 'Admin Unit'] as $name) {
            Livewire::test(EditRole::class, ['record' => Role::findByName($name)->getKey()])
                ->call('save')
                ->assertHasNoFormErrors();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertTrue(Role::findByName('Super Admin')->hasPermissionTo(self::PERMISSION));
        $this->assertTrue(Role::findByName('Master Admin')->hasPermissionTo(self::PERMISSION));
        $this->assertFalse(Role::findByName('Admin Unit')->hasPermissionTo(self::PERMISSION));
    }

    public function test_package_manager_is_the_audited_one(): void
    {
        $this->assertInstanceOf(AuditedImpersonateManager::class, Impersonation::getFacadeRoot());
    }

    public function test_shared_texts_in_indonesian_and_english(): void
    {
        $this->assertSame('Masuk sebagai', __('filament-impersonate::action.label'));
        $this->assertSame('Kembali ke akun saya', __('filament-impersonate::banner.leave'));

        app()->setLocale('en');

        $this->assertSame('Sign in as', __('filament-impersonate::action.label'));
        $this->assertSame('Back to my account', __('filament-impersonate::banner.leave'));
    }

    public function test_only_super_admin_may_impersonate_by_default(): void
    {
        $this->assertTrue($this->makeUser('Super Admin')->canImpersonate());

        foreach (['Master Admin', 'Admin Unit', 'Staff Unit', 'User'] as $role) {
            $this->assertFalse($this->makeUser($role)->canImpersonate(), $role.' tidak boleh masuk sebagai user lain.');
            $this->assertTrue($this->makeUser($role, permissions: [self::PERMISSION])->canImpersonate(), $role.' dengan permission.');
        }
    }

    public function test_super_admins_and_inactive_or_deleted_users_cannot_be_impersonated(): void
    {
        $this->actingAs($this->makeUser('Super Admin'));

        foreach (['Master Admin', 'Admin Unit', 'Staff Unit', 'User'] as $role) {
            $this->assertTrue($this->makeUser($role)->canBeImpersonated(), $role.' yang aktif boleh dimasuki.');
        }

        $this->assertFalse($this->makeUser('Super Admin')->canBeImpersonated());
        $this->assertFalse($this->makeUser('Staff Unit', active: false)->canBeImpersonated());

        $deleted = $this->makeUser('Staff Unit');
        $deleted->delete();
        $this->assertFalse($deleted->canBeImpersonated());
    }

    public function test_nobody_can_be_impersonated_without_a_signed_in_impersonator(): void
    {
        $this->assertFalse($this->makeUser('Staff Unit', unit: $this->it)->canBeImpersonated());
    }

    public function test_super_admin_is_never_a_target_even_for_an_account_with_every_permission(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $everything = $this->makeUser('Master Admin', permissions: Permission::pluck('name')->all());

        $this->actingAs($everything);

        $this->assertTrue($everything->canImpersonate());
        $this->assertFalse($superAdmin->canBeImpersonated());
    }

    public function test_inactive_target_is_refused_for_a_permitted_impersonator(): void
    {
        $this->actingAs($this->makeUser('Master Admin', permissions: [self::PERMISSION]));

        $this->assertTrue($this->makeUser('Staff Unit', unit: $this->it)->canBeImpersonated());
        $this->assertFalse($this->makeUser('Staff Unit', active: false, unit: $this->it)->canBeImpersonated());
    }

    public function test_unit_scoped_impersonator_cannot_enter_an_account_with_global_ticket_access(): void
    {
        // Permission pelaku mencakup milik Master Admin, supaya penolakan hanya
        // bisa datang dari aturan jangkauan.
        $unitAdmin = $this->makeUser('Admin Unit', unit: $this->it, permissions: [
            self::PERMISSION, 'Create:User', 'Update:User', 'Delete:User',
        ]);
        $masterAdmin = $this->makeUser('Master Admin', unit: $this->it);

        $this->actingAs($unitAdmin);

        $this->assertTrue($masterAdmin->getAllPermissions()->pluck('name')->diff($unitAdmin->getAllPermissions()->pluck('name'))->isEmpty());
        $this->assertFalse($masterAdmin->canBeImpersonated());

        // Kebalikannya boleh: jangkauan global mencakup semua divisi.
        $this->actingAs($this->makeUser('Master Admin', permissions: [self::PERMISSION]));
        $this->assertTrue($this->makeUser('Admin Unit', unit: $this->hr)->canBeImpersonated());
    }

    public function test_unit_scoped_impersonator_enters_only_accounts_inside_their_units(): void
    {
        $unitAdmin = $this->makeUser('Admin Unit', unit: $this->it, permissions: [self::PERMISSION]);
        $sameUnit = $this->makeUser('Staff Unit', unit: $this->it);
        $sameUnitAdmin = $this->makeUser('Admin Unit', unit: $this->it);
        $otherUnit = $this->makeUser('Staff Unit', unit: $this->hr);
        $bothUnits = $this->makeUser('Staff Unit', unit: $this->it);
        $bothUnits->units()->syncWithoutDetaching([$this->hr->id]);
        $bothUnits = $bothUnits->fresh();
        $noUnit = $this->makeUser('User');

        $this->actingAs($unitAdmin);

        $this->assertTrue($sameUnit->canBeImpersonated());
        $this->assertTrue($sameUnitAdmin->canBeImpersonated());
        $this->assertFalse($otherUnit->canBeImpersonated(), 'Divisi lain.');
        $this->assertFalse($bothUnits->canBeImpersonated(), 'Menangani divisi di luar jangkauan pelaku.');
        $this->assertFalse($noUnit->canBeImpersonated(), 'Tanpa divisi.');
    }

    public function test_unit_scoped_impersonator_cannot_enter_an_account_that_sees_tickets_beyond_their_reach(): void
    {
        $unitAdmin = $this->makeUser('Admin Unit', unit: $this->it, permissions: [self::PERMISSION]);
        $reportsToHr = $this->makeUser('Staff Unit', unit: $this->it);
        $reportsToIt = $this->makeUser('Staff Unit', unit: $this->it);
        $deletedReportToHr = $this->makeUser('Staff Unit', unit: $this->it);
        $submitsToHr = $this->makeUser('Staff Unit', unit: $this->it);
        $submitsToIt = $this->makeUser('Staff Unit', unit: $this->it);

        // Tiket terlihat oleh pengirimnya, ke unit mana pun tujuannya (Ticket::visibleTo()).
        $this->makeTicket($reportsToHr, $this->hr);
        $this->makeTicket($reportsToIt, $this->it);
        $this->makeTicket($deletedReportToHr, $this->hr)->delete();
        $this->makeExternalSubmission($submitsToHr, $this->hr);
        $this->makeExternalSubmission($submitsToIt, $this->it);

        $this->actingAs($unitAdmin);

        $this->assertFalse($reportsToHr->canBeImpersonated(), 'Tiket miliknya ditujukan ke divisi lain.');
        $this->assertTrue($reportsToIt->canBeImpersonated(), 'Tiket miliknya masuk ke divisi pelaku.');
        $this->assertFalse($deletedReportToHr->canBeImpersonated(), 'Tiket terhapus ke divisi lain.');
        $this->assertFalse($submitsToHr->canBeImpersonated(), 'Pengajuan eksternal ke divisi lain.');
        $this->assertTrue($submitsToIt->canBeImpersonated(), 'Pengajuan eksternal ke divisi pelaku.');

        // Pelaku dengan akses tiket global melihat semua tiket itu.
        $this->actingAs($this->makeUser('Master Admin', permissions: [self::PERMISSION, 'ViewAny:User', 'View:User']));

        $this->assertTrue($reportsToHr->fresh()->canBeImpersonated());
    }

    public function test_forged_call_cannot_enter_an_account_that_sees_tickets_beyond_the_impersonators_reach(): void
    {
        $unitAdmin = $this->makeUser('Admin Unit', unit: $this->it, permissions: [self::PERMISSION]);
        $target = $this->makeUser('Staff Unit', unit: $this->it);
        $this->makeTicket($target, $this->hr);

        $this->actingAs($unitAdmin);

        $this->forgeTableAction(Livewire::test(ListUsers::class), $target);

        $this->assertSame($unitAdmin->getKey(), Filament::auth()->id());
        $this->assertFalse(Impersonation::isImpersonating());
    }

    public function test_unit_staff_cannot_enter_the_admin_of_their_unit(): void
    {
        // Wewenang Admin Unit melekat pada nama role, bukan pada permission.
        $staff = $this->makeUser('Staff Unit', unit: $this->it, permissions: [
            self::PERMISSION, 'ViewAny:User', 'View:User',
        ]);
        $unitAdmin = $this->makeUser('Admin Unit', unit: $this->it);

        $this->actingAs($staff);

        $this->assertTrue($unitAdmin->getAllPermissions()->pluck('name')->diff($staff->getAllPermissions()->pluck('name'))->isEmpty());
        $this->assertFalse($unitAdmin->canBeImpersonated());
        $this->assertTrue($this->makeUser('Staff Unit', unit: $this->it)->canBeImpersonated());
    }

    public function test_target_with_a_permission_the_impersonator_lacks_is_refused(): void
    {
        $masterAdmin = $this->makeUser('Master Admin', permissions: [self::PERMISSION]);
        $viaRole = $this->makeUser('Staff Unit', unit: $this->it);
        $direct = $this->makeUser('Staff Unit', unit: $this->it, permissions: ['ViewAny:Role']);

        Role::create(['name' => 'Auditor', 'guard_name' => 'web'])->givePermissionTo('View:Role');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $viaRole->assignRole('Auditor');
        $viaRole = $viaRole->fresh();

        // Dibuat setelah seeder, jadi role Super Admin pun tidak memegangnya.
        Permission::create(['name' => 'ViewAny:Unit', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $unseeded = $this->makeUser('Staff Unit', unit: $this->it, permissions: ['ViewAny:Unit']);

        $this->actingAs($masterAdmin);

        $this->assertTrue($this->makeUser('Master Admin')->canBeImpersonated(), 'Permission sama.');
        $this->assertTrue($this->makeUser('Staff Unit', unit: $this->it)->canBeImpersonated(), 'Permission lebih sedikit.');
        $this->assertFalse($direct->canBeImpersonated(), 'Permission langsung yang tidak dimiliki pelaku.');
        $this->assertFalse($viaRole->canBeImpersonated(), 'Permission lewat role yang tidak dimiliki pelaku.');
        $this->assertFalse($unseeded->canBeImpersonated());

        // Super Admin lolos semua pemeriksaan lewat Gate::before, jadi aturan
        // ini tidak berlaku baginya.
        $this->actingAs($this->makeUser('Super Admin'));
        $this->assertTrue($direct->canBeImpersonated());
        $this->assertTrue($viaRole->canBeImpersonated());
        $this->assertTrue($unseeded->canBeImpersonated());
    }

    public function test_super_admin_enters_an_active_user_from_the_table(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        Log::spy();
        $this->actingAs($superAdmin);
        // Panel memakai SPA, tetapi mode itu baru aktif saat panel di-boot.
        FilamentView::spa();
        $this->assertTrue(FilamentView::hasSpaMode(Filament::getUrl()));

        $table = Livewire::test(ListUsers::class)
            ->assertActionVisible(TestAction::make('impersonate')->table($staff))
            ->assertActionHasLabel(TestAction::make('impersonate')->table($staff), 'Masuk sebagai')
            ->callAction(TestAction::make('impersonate')->table($staff))
            ->assertRedirect(Filament::getUrl());

        // Pindah akun harus memuat ulang halaman penuh.
        $this->assertArrayNotHasKey('redirectUsingNavigate', $table->effects);

        $this->assertTrue(Impersonation::isImpersonating());
        $this->assertSame($superAdmin->getKey(), session('impersonated_by'));
        $this->assertSame($superAdmin->getKey(), Impersonation::getImpersonatorId());
        $this->assertSame($staff->getKey(), Filament::auth()->id());
        $this->assertSame(UserResource::getUrl('index'), session('impersonate.back_to'));

        Log::shouldHaveReceived('info')->with('Impersonation started.', $this->logContext($superAdmin, $staff))->once();
    }

    public function test_super_admin_cannot_enter_another_super_admin_an_inactive_user_or_themself(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $otherSuperAdmin = $this->makeUser('Super Admin');
        $inactive = $this->makeUser('Staff Unit', active: false);

        $this->actingAs($superAdmin);

        // Tombol tersembunyi, dan panggilan palsu lewat Livewire juga tidak
        // menjalankannya. Baris harus tampil di tabel lebih dulu supaya
        // penolakan tidak terjadi hanya karena record tidak ditemukan.
        $table = Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$otherSuperAdmin, $inactive])
            ->assertActionHidden(TestAction::make('impersonate')->table($otherSuperAdmin))
            ->assertActionHidden(TestAction::make('impersonate')->table($inactive))
            ->assertActionHidden(TestAction::make('impersonate')->table($superAdmin));
        $this->forgeTableAction($table, $otherSuperAdmin)->assertNoRedirect();
        $this->forgeTableAction($table, $inactive)->assertNoRedirect();

        foreach ([$otherSuperAdmin, $inactive] as $target) {
            $this->forgeHeaderAction(
                Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
                    ->assertActionHidden('impersonate')
            )->assertNoRedirect();
        }

        // Aksi paket juga memeriksa ulang aturannya sebelum masuk.
        $this->assertFalse((new Impersonate('impersonate'))->impersonate($otherSuperAdmin));
        $this->assertFalse((new Impersonate('impersonate'))->impersonate($inactive));
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($superAdmin->getKey(), Filament::auth()->id());
    }

    public function test_edit_page_offers_super_admin_the_action_and_the_view_page_does_not(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->actingAs($superAdmin);
        FilamentView::spa();

        Livewire::test(ViewUser::class, ['record' => $staff->getRouteKey()])
            ->assertActionDoesNotExist('impersonate')
            ->assertDontSee('Masuk sebagai');

        // Panggilan Livewire mentah yang sama dipakai tes penolakan; di sini
        // terbukti panggilan itu memang menjalankan aksi bila diizinkan.
        $page = $this->forgeHeaderAction(
            Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
                ->assertActionVisible('impersonate')
                ->assertActionHasLabel('impersonate', 'Masuk sebagai')
                ->mountAction('impersonate')
                ->assertMountedActionModalSee([
                    'Masuk sebagai '.$staff->name.'?',
                    'Semua tindakan selama sesi ini tercatat atas nama akun tersebut.',
                ])
                ->unmountAction()
        );
        $page->assertRedirect(Filament::getUrl());

        $this->assertArrayNotHasKey('redirectUsingNavigate', $page->effects);
        $this->assertSame($superAdmin->getKey(), Impersonation::getImpersonatorId());
        $this->assertSame($staff->getKey(), Filament::auth()->id());
        $this->assertSame(UserResource::getUrl('index'), session('impersonate.back_to'));
    }

    public function test_forged_table_call_enters_when_the_rules_allow_it(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->actingAs($superAdmin);

        $this->forgeTableAction(Livewire::test(ListUsers::class), $staff)
            ->assertRedirect(Filament::getUrl());

        $this->assertSame($staff->getKey(), Filament::auth()->id());
    }

    public function test_master_admin_cannot_enter_any_account(): void
    {
        $masterAdmin = $this->makeUser('Master Admin');
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->actingAs($masterAdmin);

        $table = Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$superAdmin, $staff])
            ->assertActionHidden(TestAction::make('impersonate')->table($superAdmin))
            ->assertActionHidden(TestAction::make('impersonate')->table($staff));
        $this->forgeTableAction($table, $superAdmin)->assertNoRedirect();
        $this->forgeTableAction($table, $staff)->assertNoRedirect();

        // Master Admin bisa membuka halaman Edit akun selain Super Admin.
        Livewire::test(EditUser::class, ['record' => $superAdmin->getRouteKey()])
            ->assertForbidden();
        $this->forgeHeaderAction(
            Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
                ->assertActionHidden('impersonate')
                ->assertDontSee('Masuk sebagai')
        )->assertNoRedirect();

        foreach ([$superAdmin, $staff] as $target) {
            Livewire::test(ViewUser::class, ['record' => $target->getRouteKey()])
                ->assertActionDoesNotExist('impersonate')
                ->assertDontSee('Masuk sebagai');

            $this->assertFalse((new Impersonate('impersonate'))->impersonate($target));
        }

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($masterAdmin->getKey(), Filament::auth()->id());
    }

    public function test_admin_unit_cannot_enter_users_in_their_unit(): void
    {
        // Update:User membuka halaman Edit, supaya header-nya ikut teruji.
        $unitAdmin = $this->makeUser('Admin Unit', unit: $this->it, permissions: ['Update:User']);
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->actingAs($unitAdmin);

        $table = Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$staff])
            ->assertActionHidden(TestAction::make('impersonate')->table($staff));
        $this->forgeTableAction($table, $staff)->assertNoRedirect();

        $this->forgeHeaderAction(
            Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
                ->assertActionHidden('impersonate')
        )->assertNoRedirect();

        Livewire::test(ViewUser::class, ['record' => $staff->getRouteKey()])
            ->assertActionDoesNotExist('impersonate');

        $this->assertFalse((new Impersonate('impersonate'))->impersonate($staff));
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($unitAdmin->getKey(), Filament::auth()->id());
    }

    public function test_master_admin_with_the_permission_enters_only_accounts_within_their_rights(): void
    {
        $masterAdmin = $this->makeUser('Master Admin', permissions: [self::PERMISSION]);
        $superAdmin = $this->makeUser('Super Admin');
        $otherMasterAdmin = $this->makeUser('Master Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);
        $stronger = $this->makeUser('Staff Unit', unit: $this->it, permissions: ['ViewAny:Role']);
        $inactive = $this->makeUser('Staff Unit', active: false, unit: $this->it);

        $this->actingAs($masterAdmin);

        $table = Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$superAdmin, $otherMasterAdmin, $staff, $stronger, $inactive])
            ->assertActionVisible(TestAction::make('impersonate')->table($staff))
            ->assertActionVisible(TestAction::make('impersonate')->table($otherMasterAdmin))
            ->assertActionHidden(TestAction::make('impersonate')->table($superAdmin))
            ->assertActionHidden(TestAction::make('impersonate')->table($stronger))
            ->assertActionHidden(TestAction::make('impersonate')->table($inactive))
            ->assertActionHidden(TestAction::make('impersonate')->table($masterAdmin));

        foreach ([$superAdmin, $stronger, $inactive] as $target) {
            $this->forgeTableAction($table, $target)->assertNoRedirect();
            $this->assertFalse((new Impersonate('impersonate'))->impersonate($target));
        }

        Livewire::test(EditUser::class, ['record' => $superAdmin->getRouteKey()])
            ->assertForbidden();
        $this->forgeHeaderAction(
            Livewire::test(EditUser::class, ['record' => $stronger->getRouteKey()])
                ->assertActionHidden('impersonate')
        )->assertNoRedirect();

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($masterAdmin->getKey(), Filament::auth()->id());

        Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
            ->assertActionVisible('impersonate')
            ->callAction('impersonate')
            ->assertRedirect(Filament::getUrl());

        $this->assertSame($masterAdmin->getKey(), Impersonation::getImpersonatorId());
        $this->assertSame($staff->getKey(), Filament::auth()->id());
    }

    public function test_admin_unit_with_the_permission_enters_only_accounts_of_their_unit(): void
    {
        // Admin Unit tidak punya Update:User secara bawaan, jadi hanya aksi
        // tabel yang terbuka baginya.
        $unitAdmin = $this->makeUser('Admin Unit', unit: $this->it, permissions: [self::PERMISSION]);
        $staff = $this->makeUser('Staff Unit', unit: $this->it);
        $stronger = $this->makeUser('Staff Unit', unit: $this->it, permissions: ['Update:User']);
        $masterAdmin = $this->makeUser('Master Admin', unit: $this->it);
        $superAdmin = $this->makeUser('Super Admin', unit: $this->it);
        $otherUnit = $this->makeUser('Staff Unit', unit: $this->hr);

        $this->actingAs($unitAdmin);

        $table = Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$staff, $stronger, $masterAdmin, $superAdmin])
            ->assertCanNotSeeTableRecords([$otherUnit])
            ->assertActionVisible(TestAction::make('impersonate')->table($staff))
            ->assertActionHidden(TestAction::make('impersonate')->table($stronger))
            ->assertActionHidden(TestAction::make('impersonate')->table($masterAdmin))
            ->assertActionHidden(TestAction::make('impersonate')->table($superAdmin));

        foreach ([$stronger, $masterAdmin, $superAdmin, $otherUnit] as $target) {
            $this->forgeTableAction($table, $target)->assertNoRedirect();
            $this->assertFalse((new Impersonate('impersonate'))->impersonate($target));
        }

        Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
            ->assertForbidden();

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($unitAdmin->getKey(), Filament::auth()->id());

        $table->callAction(TestAction::make('impersonate')->table($staff))
            ->assertRedirect(Filament::getUrl());

        $this->assertSame($unitAdmin->getKey(), Impersonation::getImpersonatorId());
        $this->assertSame($staff->getKey(), Filament::auth()->id());
    }

    public function test_users_table_checks_targets_without_a_query_per_row(): void
    {
        // Bukan Super Admin, supaya perbandingan permission ikut dihitung.
        $masterAdmin = $this->makeUser('Master Admin', permissions: [self::PERMISSION]);
        $this->makeUser('Staff Unit', unit: $this->it);
        $this->makeUser('Admin Unit', unit: $this->hr);

        $render = function () use ($masterAdmin): int {
            $this->actingAs($masterAdmin->fresh());
            DB::flushQueryLog();
            DB::enableQueryLog();

            Livewire::test(ListUsers::class)->assertOk();

            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        // Pemanasan cache permission.
        $render();
        $few = $render();

        foreach (['Staff Unit', 'Admin Unit', 'Master Admin', 'User', 'Staff Unit'] as $role) {
            $this->makeUser($role, unit: $this->it, permissions: ['View:Role']);
        }

        $this->assertSame($few, $render());
    }

    public function test_leaving_returns_to_the_super_admin_and_both_steps_are_logged(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        Log::spy();
        $this->enter($superAdmin, $staff);

        $this->assertTrue(Impersonation::leave());

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($superAdmin->getKey(), Filament::auth()->id());

        Log::shouldHaveReceived('info')->with('Impersonation started.', $this->logContext($superAdmin, $staff))->once();
        Log::shouldHaveReceived('info')->with('Impersonation ended.', $this->logContext($superAdmin, $staff))->once();
    }

    public function test_leave_route_returns_to_the_users_index(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        Log::spy();
        $this->enter($superAdmin, $staff);

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(UserResource::getUrl('index'));

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($superAdmin->getKey(), Filament::auth()->id());

        Log::shouldHaveReceived('info')->with('Impersonation ended.', $this->logContext($superAdmin, $staff))->once();
        Log::shouldNotHaveReceived('warning');
    }

    public function test_leaving_is_logged_when_the_impersonated_account_is_gone(): void
    {
        $superAdmin = $this->makeUser('Super Admin');

        Log::spy();

        // Paket mengirim event ini tanpa user tujuan bila akun itu sudah hilang.
        event(new LeaveImpersonation($superAdmin));

        Log::shouldHaveReceived('info')->with('Impersonation ended.', $this->logContext($superAdmin, null))->once();
    }

    public function test_leave_route_signs_out_when_the_impersonator_was_deleted(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->enter($superAdmin, $staff);
        $superAdmin->delete();
        Log::spy();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getLoginUrl());

        $this->assertSessionEnded();
        Log::shouldHaveReceived('warning')
            ->with('Impersonation ended: the impersonator may not return.', $this->logContext($superAdmin, $staff))
            ->once();
    }

    public function test_leave_route_signs_out_when_the_impersonator_lost_the_permission(): void
    {
        $masterAdmin = $this->makeUser('Master Admin', permissions: [self::PERMISSION]);
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->enter($masterAdmin, $staff);
        $masterAdmin->revokePermissionTo(self::PERMISSION);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Log::spy();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getLoginUrl());

        $this->assertSessionEnded();
        Log::shouldHaveReceived('warning')
            ->with('Impersonation ended: the impersonator may not return.', $this->logContext($masterAdmin, $staff))
            ->once();
    }

    public function test_leave_route_signs_out_when_the_impersonator_was_deactivated(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->enter($superAdmin, $staff);
        $superAdmin->update(['is_active' => false]);
        Log::spy();

        $this->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getLoginUrl());

        $this->assertSessionEnded();
        Log::shouldHaveReceived('warning')
            ->with('Impersonation ended: the impersonator may not return.', $this->logContext($superAdmin, $staff))
            ->once();
    }

    public function test_leave_route_clears_leftover_keys_of_a_guest(): void
    {
        $superAdmin = $this->makeUser('Super Admin');

        Log::spy();

        $this->withSession([
            'impersonated_by' => $superAdmin->getKey(),
            'impersonator_guard' => 'web',
            'impersonator_guard_using' => 'web',
        ])
            ->get(route('filament-impersonate.leave'))
            ->assertRedirect(Filament::getLoginUrl())
            ->assertSessionMissing('impersonated_by')
            ->assertSessionMissing('impersonator_guard')
            ->assertSessionMissing('impersonator_guard_using');

        $this->assertGuest('web');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_logging_out_while_impersonating_is_logged(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->enter($superAdmin, $staff);
        Log::spy();

        Filament::auth()->logout();

        $this->assertFalse(Impersonation::isImpersonating());
        Log::shouldHaveReceived('info')->with('Impersonation ended.', Mockery::on(
            fn (array $context): bool => array_keys($context) === ['impersonator_id', 'impersonated_id', 'ip']
                && $context['impersonator_id'] === $superAdmin->getKey()
                && $context['ip'] === '127.0.0.1'
        ))->once();
    }

    public function test_banner_shows_both_accounts_while_impersonating(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->enter($superAdmin, $staff);

        $this->get('/admin')
            ->assertOk()
            ->assertSee('id="impersonate-banner"', false)
            ->assertSeeInOrder([
                'Anda sedang masuk sebagai',
                $staff->name,
                'Akun Anda:',
                $superAdmin->name,
                route('filament-impersonate.leave'),
                'Kembali ke akun saya',
            ]);

        app()->setLocale('en');

        $this->get('/admin')
            ->assertOk()
            ->assertSeeInOrder([
                'You are signed in as',
                $staff->name,
                'Your account:',
                $superAdmin->name,
                'Back to my account',
            ]);
    }

    public function test_banner_is_absent_outside_an_impersonation(): void
    {
        $this->actingAs($this->makeUser('Staff Unit', unit: $this->it))
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('impersonate-banner')
            ->assertDontSee('Kembali ke akun saya');
    }

    private function forgeTableAction(Testable $page, User $target): Testable
    {
        return $page
            ->call('mountAction', 'impersonate', [], ['table' => true, 'recordKey' => (string) $target->getKey()])
            ->call('callMountedAction');
    }

    private function forgeHeaderAction(Testable $page): Testable
    {
        return $page
            ->call('mountAction', 'impersonate')
            ->call('callMountedAction');
    }

    /**
     * @param  list<string>  $permissions  permission langsung, di luar bawaan role
     */
    private function makeUser(string $role, bool $active = true, ?Unit $unit = null, array $permissions = []): User
    {
        $this->sequence++;

        $user = User::create([
            'name' => $role.' '.$this->sequence,
            'email' => 'impersonate-'.$this->sequence.'@example.test',
            'email_verified_at' => now(),
            'email_verified_via' => 'admin',
            'phone' => sprintf('62812009%05d', $this->sequence),
            'unit_id' => $unit?->id,
            'is_active' => $active,
        ]);
        $user->ensurePrimaryUnitMembership();
        $user->assignRole($role);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user->fresh();
    }

    private function makeTicket(User $owner, Unit $destination): Ticket
    {
        $this->sequence++;

        return Ticket::withoutEvents(fn (): Ticket => Ticket::create([
            'priority_id' => Priority::query()->firstOrCreate(['name' => 'Normal'])->id,
            'unit_id' => $destination->id,
            'owner_id' => $owner->id,
            'problem_category_id' => ProblemCategory::query()->firstOrCreate(
                ['unit_id' => $destination->id, 'name' => 'Umum '.$destination->name],
            )->id,
            'title' => 'Tiket '.$this->sequence,
            'description' => 'Isi tiket.',
            'ticket_statuses_id' => TicketStatus::OPEN,
        ]));
    }

    private function makeExternalSubmission(User $submitter, Unit $destination): void
    {
        $this->sequence++;

        DB::table('external_submissions')->insert([
            'integration_id' => 1,
            'user_id' => $submitter->id,
            'unit_id' => $destination->id,
            'external_ref' => 'EXT-'.$this->sequence,
            'title' => 'Pengajuan '.$this->sequence,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function enter(User $impersonator, User $target): void
    {
        $this->actingAs($impersonator);

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('impersonate')->table($target));

        $this->assertSame($target->getKey(), Filament::auth()->id());
    }

    private function logContext(User $impersonator, ?User $impersonated): ClosureMatcher
    {
        return Mockery::on(
            fn (array $context): bool => array_keys($context) === ['impersonator_id', 'impersonated_id', 'ip']
                && $context['impersonator_id'] === $impersonator->getKey()
                && $context['impersonated_id'] === $impersonated?->getKey()
                && $context['ip'] === '127.0.0.1'
        );
    }

    private function assertSessionEnded(): void
    {
        $this->assertGuest('web');
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertFalse(session()->has(Filament::auth()->getName()));
    }
}
