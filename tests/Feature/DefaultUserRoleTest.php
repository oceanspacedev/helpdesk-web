<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Models\BusinessEntity;
use App\Models\Priority;
use App\Models\Ticket;
use App\Models\User;
use App\Services\EmployeeService;
use App\Services\Integrations\HelpdeskReporterRegistrationService;
use App\Services\Integrations\HelpdeskTicketCreationService;
use App\Services\Integrations\PublicReporterIdentityService;
use App\Services\TalentaEmployeeSync;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesPermissionSchema;
use Tests\TestCase;

/**
 * Fitur panel_user Shield dimatikan. Role 'User' sekarang diberikan
 * App\Models\User saat akun dibuat, dari jalur mana pun.
 */
class DefaultUserRoleTest extends TestCase
{
    use CreatesPermissionSchema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createPermissionSchema();
        foreach (['ViewAny:Ticket', 'View:Ticket', 'Create:Ticket', 'ViewAny:User', 'View:User', 'Create:User'] as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }
        $this->seed(RoleSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Cache::flush();
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_shield_panel_user_feature_is_off_and_names_the_same_role(): void
    {
        $this->assertFalse(config('filament-shield.panel_user.enabled'));
        $this->assertSame(User::DEFAULT_ROLE, config('filament-shield.panel_user.name'));
        $this->assertSame('User', TalentaEmployeeSync::DEFAULT_ROLE);
    }

    public function test_user_created_in_the_panel_form_gets_the_user_role(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'phone' => '6281200000001', 'is_active' => true]);
        $admin->syncRoles(['Super Admin']);
        $this->actingAs($admin);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Karyawan Baru',
                'phone' => '081200000002',
                'email' => 'baru@example.test',
                'password' => 'rahasia-sekali',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDefaultRoleOnly(User::query()->where('email', 'baru@example.test')->sole());
    }

    public function test_user_created_by_the_talenta_import_gets_the_user_role_once(): void
    {
        $employee = $this->employee('2020.01.01.01', '081200000003');

        $report = app(TalentaEmployeeSync::class)->run([$employee], apply: true);
        $this->assertCount(1, $report['users_created']);

        $user = User::query()->where('identity', '2020.01.01.01')->sole();
        $this->assertDefaultRoleOnly($user);

        // Sinkron ulang tidak menambah baris role kedua.
        app(TalentaEmployeeSync::class)->run([$employee], apply: true);
        $this->assertDefaultRoleOnly($user->fresh());
    }

    public function test_user_registered_from_talenta_by_phone_otp_gets_the_user_role(): void
    {
        // Jalur PhoneLogin dan intake MCP: EmployeeService::createUser().
        $user = (new EmployeeService)->createUser($this->employee('2020.01.01.02', '081200000004'), null, '081200000004');

        $this->assertDefaultRoleOnly($user);
    }

    public function test_reporters_created_from_a_submitted_or_verified_phone_get_the_user_role(): void
    {
        $employees = Mockery::mock(EmployeeService::class);
        $employees->shouldReceive('findAllByPhone')->andReturn([]);
        $service = new HelpdeskReporterRegistrationService($employees);

        $fromPublicForm = $service->resolveOrCreateFromSubmittedPhone('0812-0000-0005', [
            'name' => 'Pelapor Form',
            'business_entity' => 'Complete Selular',
            'unit' => 'IT',
        ]);
        $this->assertSame('created_phone', $fromPublicForm['status']);
        $this->assertDefaultRoleOnly($fromPublicForm['user']);

        $fromWhatsApp = $service->createPhoneOnlyForVerifiedPhone('0812-0000-0006', 'Pelapor Baru');
        $this->assertSame('created_manual', $fromWhatsApp['status']);
        $this->assertDefaultRoleOnly($fromWhatsApp['user']);
    }

    public function test_reporter_created_by_the_public_ticket_form_gets_the_user_role(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.41']);
        $this->get(route('public-tickets.create'))->assertOk();
        $this->withCookie(
            PublicReporterIdentityService::COOKIE_NAME,
            (string) session()->get('helpdesk.public_reporter.device_token'),
        );

        $this->post(route('public-reporter.identify'), ['phone' => '0812-0000-0007'])
            ->assertRedirect(route('public-tickets.create'))
            ->assertSessionDoesntHaveErrors();
        $this->post(route('public-reporter.profile'), [
            'name' => 'Pelapor Form',
            'business_entity' => 'Complete Selular',
            'unit' => 'IT',
        ])->assertSessionDoesntHaveErrors();

        $reporter = User::query()->where('phone_normalized', '6281200000007')->sole();
        $this->assertDefaultRoleOnly($reporter);
        // Divisi yang diisi sendiri tidak memberi hak menindak tiket divisi itu.
        $this->assertNotNull($reporter->unit_id);
        $this->assertFalse($reporter->canProcessTickets());
    }

    public function test_reporter_created_from_talenta_while_creating_an_mcp_ticket_gets_the_user_role(): void
    {
        $category = $this->problemCategory();
        $priority = Priority::query()->firstOrCreate(['id' => Priority::MEDIUM], ['name' => 'Medium']);
        $businessEntity = BusinessEntity::query()->create(['name' => 'Complete Selular']);
        $employees = $this->mock(EmployeeService::class);
        $employees->shouldReceive('findAllByPhone')->with('6281200000008')->andReturn([$this->employee('2020.01.01.03', '081200000008')]);

        $created = app(HelpdeskTicketCreationService::class)->create([
            'idempotency_key' => 'default-role:talenta-reporter',
            'actor' => [
                'phone' => '6281200000008',
                'is_verified' => true,
                'channel' => 'mcp',
                'integration_source' => 'Helpdesk MCP',
            ],
            'ticket_data' => [
                'title' => 'Tiket dari pelapor baru',
                'description' => 'Akun pelapor dibuat dari data Talenta saat tiket dibuat.',
                'unit_id' => $category->unit_id,
                'problem_category_id' => $category->id,
                'priority_id' => $priority->id,
                'business_entities_id' => $businessEntity->id,
                'consent_to_create' => true,
            ],
        ]);

        $this->assertTrue($created['ok'] ?? false, json_encode($created));
        $this->assertSame(1, Ticket::query()->count());
        $this->assertDefaultRoleOnly(User::query()->where('phone_normalized', '6281200000008')->sole());
    }

    public function test_factory_and_seeder_users_get_the_user_role_and_keep_it_beside_another_role(): void
    {
        $user = User::factory()->create();
        $this->assertDefaultRoleOnly($user);

        // Sama seperti panel_user dulu: role lain ditambahkan di samping 'User'.
        $user->assignRole('Admin Unit');
        $this->assertEqualsCanonicalizing(['User', 'Admin Unit'], $user->fresh()->getRoleNames()->all());

        // Menghapus akun tidak lagi mencabut role, jadi akun yang dipulihkan tetap punya role.
        $user->delete();
        $user->restore();
        $this->assertEqualsCanonicalizing(['User', 'Admin Unit'], $user->fresh()->getRoleNames()->all());
    }

    public function test_creating_a_user_does_not_fail_when_the_role_is_missing(): void
    {
        DB::table('roles')->where('name', 'User')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::create(['name' => 'Tanpa Role', 'phone' => '6281200000009', 'is_active' => true]);

        $this->assertSame([], $user->fresh()->getRoleNames()->all());
        $this->assertFalse(Role::query()->where('name', 'User')->exists());
    }

    public function test_backfill_migration_gives_the_user_role_to_active_users_without_any_role(): void
    {
        $withoutRole = $this->userWithoutRole('Tanpa Role', '6281200000010');
        $second = $this->userWithoutRole('Tanpa Role Dua', '6281200000011');
        $inactive = $this->userWithoutRole('Nonaktif', '6281200000012', ['is_active' => false]);
        $deleted = $this->userWithoutRole('Terhapus', '6281200000013');
        $deleted->delete();
        $staff = $this->userWithoutRole('Staf', '6281200000014');
        $staff->assignRole('Staff Unit');
        $superAdmin = $this->userWithoutRole('Super', '6281200000015');
        $superAdmin->assignRole('Super Admin');

        $migration = require database_path('migrations/2026_12_06_000004_assign_user_role_to_active_users_without_role.php');
        $migration->up();
        $migration->up();

        $this->assertSame(['User'], $withoutRole->fresh()->getRoleNames()->all());
        $this->assertSame(['User'], $second->fresh()->getRoleNames()->all());
        $this->assertSame([], $inactive->fresh()->getRoleNames()->all());
        $this->assertSame([], User::withTrashed()->findOrFail($deleted->id)->getRoleNames()->all());
        $this->assertSame(['Staff Unit'], $staff->fresh()->getRoleNames()->all());
        $this->assertSame(['Super Admin'], $superAdmin->fresh()->getRoleNames()->all());
        $this->assertSame(4, DB::table('model_has_roles')->count());
        $this->assertTrue($withoutRole->fresh()->can('Create:Ticket'));
    }

    public function test_backfill_migration_does_nothing_without_the_user_role(): void
    {
        $user = $this->userWithoutRole('Tanpa Role', '6281200000016');
        DB::table('roles')->where('name', 'User')->delete();

        $migration = require database_path('migrations/2026_12_06_000004_assign_user_role_to_active_users_without_role.php');
        $migration->up();

        $this->assertSame(0, DB::table('model_has_roles')->count());
        $this->assertSame([], $user->fresh()->getRoleNames()->all());
    }

    private function assertDefaultRoleOnly(User $user): void
    {
        $this->assertSame(['User'], $user->fresh()->getRoleNames()->all());
        $this->assertSame(1, DB::table('model_has_roles')->where('model_id', $user->id)->count());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function userWithoutRole(string $name, string $phone, array $attributes = []): User
    {
        $user = User::create(['name' => $name, 'phone' => $phone, 'is_active' => true, ...$attributes]);
        $user->syncRoles([]);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function employee(string $nik, string $phone): array
    {
        return [
            'branch' => 'PT Media Selular Indonesia',
            'email' => null,
            'mobile_phone' => $phone,
            'phone' => null,
            'id' => (string) crc32($nik),
            'id_employee' => $nik,
            'job' => 'IT Support',
            'organization' => 'IT',
            'title' => 'STAFF',
            'first_name' => 'Karyawan',
            'last_name' => $nik,
        ];
    }
}
