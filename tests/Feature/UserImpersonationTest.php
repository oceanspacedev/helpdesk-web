<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\Events\LeaveImpersonation;
use STS\FilamentImpersonate\Facades\Impersonation;
use Tests\Concerns\CreatesHelpdeskIntegrationSchema;
use Tests\TestCase;

/**
 * "Masuk sebagai user" hanya untuk Super Admin, dan Super Admin tidak bisa
 * dimasuki: siapa pun yang masuk sebagai Super Admin memegang semua hak lewat
 * Gate::before.
 */
class UserImpersonationTest extends TestCase
{
    use CreatesHelpdeskIntegrationSchema;

    private Unit $it;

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
        foreach (['ViewAny:User', 'View:User', 'Create:User', 'Update:User', 'Delete:User'] as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }
        $this->seed(RoleSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->it = Unit::create(['name' => 'IT']);
    }

    public function test_only_super_admin_may_impersonate(): void
    {
        $this->assertTrue($this->makeUser('Super Admin')->canImpersonate());

        foreach (['Master Admin', 'Admin Unit', 'Staff Unit', 'User'] as $role) {
            $this->assertFalse($this->makeUser($role)->canImpersonate(), $role.' tidak boleh masuk sebagai user lain.');
        }
    }

    public function test_super_admins_and_inactive_or_deleted_users_cannot_be_impersonated(): void
    {
        foreach (['Master Admin', 'Admin Unit', 'Staff Unit', 'User'] as $role) {
            $this->assertTrue($this->makeUser($role)->canBeImpersonated(), $role.' yang aktif boleh dimasuki.');
        }

        $this->assertFalse($this->makeUser('Super Admin')->canBeImpersonated());
        $this->assertFalse($this->makeUser('Staff Unit', active: false)->canBeImpersonated());

        $deleted = $this->makeUser('Staff Unit');
        $deleted->delete();
        $this->assertFalse($deleted->canBeImpersonated());
    }

    public function test_super_admin_enters_an_active_user_from_the_table(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->actingAs($superAdmin);

        Livewire::test(ListUsers::class)
            ->assertActionVisible(TestAction::make('impersonate')->table($staff))
            ->callAction(TestAction::make('impersonate')->table($staff))
            ->assertRedirect(route('filament.admin.pages.dashboard'));

        $this->assertTrue(Impersonation::isImpersonating());
        $this->assertSame($superAdmin->getKey(), Impersonation::getImpersonatorId());
        $this->assertSame($staff->getKey(), Filament::auth()->id());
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
        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$otherSuperAdmin, $inactive])
            ->assertActionHidden(TestAction::make('impersonate')->table($otherSuperAdmin))
            ->assertActionHidden(TestAction::make('impersonate')->table($inactive))
            ->assertActionHidden(TestAction::make('impersonate')->table($superAdmin))
            ->call('mountAction', 'impersonate', [], ['table' => true, 'recordKey' => (string) $otherSuperAdmin->getKey()])
            ->assertNoRedirect()
            ->call('mountAction', 'impersonate', [], ['table' => true, 'recordKey' => (string) $inactive->getKey()])
            ->assertNoRedirect();

        Livewire::test(ViewUser::class, ['record' => $otherSuperAdmin->getRouteKey()])
            ->assertActionHidden('impersonate')
            ->call('mountAction', 'impersonate')
            ->assertNoRedirect();

        // Aksi paket juga memeriksa ulang aturannya sebelum masuk.
        $this->assertFalse((new Impersonate('impersonate'))->impersonate($otherSuperAdmin));
        $this->assertFalse((new Impersonate('impersonate'))->impersonate($inactive));
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($superAdmin->getKey(), Filament::auth()->id());
    }

    public function test_view_page_offers_super_admin_the_action_for_an_active_user(): void
    {
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->actingAs($this->makeUser('Super Admin'));

        Livewire::test(ViewUser::class, ['record' => $staff->getRouteKey()])
            ->assertActionVisible('impersonate')
            ->assertSee('Masuk sebagai user');
    }

    public function test_master_admin_cannot_enter_any_account(): void
    {
        $masterAdmin = $this->makeUser('Master Admin');
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->actingAs($masterAdmin);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$superAdmin, $staff])
            ->assertActionHidden(TestAction::make('impersonate')->table($superAdmin))
            ->assertActionHidden(TestAction::make('impersonate')->table($staff))
            ->call('mountAction', 'impersonate', [], ['table' => true, 'recordKey' => (string) $superAdmin->getKey()])
            ->assertNoRedirect()
            ->call('mountAction', 'impersonate', [], ['table' => true, 'recordKey' => (string) $staff->getKey()])
            ->assertNoRedirect();

        foreach ([$superAdmin, $staff] as $target) {
            // Master Admin bisa membuka profil siapa pun, jadi halaman View
            // adalah jalur yang dulu terbuka.
            Livewire::test(ViewUser::class, ['record' => $target->getRouteKey()])
                ->assertActionHidden('impersonate')
                ->assertDontSee('Masuk sebagai user')
                ->call('mountAction', 'impersonate')
                ->assertNoRedirect();

            $this->assertFalse((new Impersonate('impersonate'))->impersonate($target));
        }

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($masterAdmin->getKey(), Filament::auth()->id());
    }

    public function test_admin_unit_cannot_enter_users_in_their_unit(): void
    {
        $unitAdmin = $this->makeUser('Admin Unit', unit: $this->it);
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        $this->actingAs($unitAdmin);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$staff])
            ->assertActionHidden(TestAction::make('impersonate')->table($staff))
            ->call('mountAction', 'impersonate', [], ['table' => true, 'recordKey' => (string) $staff->getKey()])
            ->assertNoRedirect();

        Livewire::test(ViewUser::class, ['record' => $staff->getRouteKey()])
            ->assertActionHidden('impersonate')
            ->call('mountAction', 'impersonate')
            ->assertNoRedirect();

        $this->assertFalse((new Impersonate('impersonate'))->impersonate($staff));
        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($unitAdmin->getKey(), Filament::auth()->id());
    }

    public function test_leaving_returns_to_the_super_admin_and_both_steps_are_logged(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $staff = $this->makeUser('Staff Unit', unit: $this->it);

        Log::spy();
        $this->actingAs($superAdmin);

        Livewire::test(ListUsers::class)
            ->callAction(TestAction::make('impersonate')->table($staff));

        $this->assertSame($staff->getKey(), Filament::auth()->id());

        $this->assertTrue(Impersonation::leave());

        $this->assertFalse(Impersonation::isImpersonating());
        $this->assertSame($superAdmin->getKey(), Filament::auth()->id());

        Log::shouldHaveReceived('info')->with('Impersonation started.', Mockery::on(
            fn (array $context): bool => $context['impersonator_id'] === $superAdmin->getKey()
                && $context['impersonated_id'] === $staff->getKey()
                && $context['ip'] === '127.0.0.1'
        ))->once();
        Log::shouldHaveReceived('info')->with('Impersonation ended.', Mockery::on(
            fn (array $context): bool => $context['impersonator_id'] === $superAdmin->getKey()
                && $context['impersonated_id'] === $staff->getKey()
                && $context['ip'] === '127.0.0.1'
        ))->once();
    }

    public function test_leaving_is_logged_when_the_impersonated_account_is_gone(): void
    {
        $superAdmin = $this->makeUser('Super Admin');

        Log::spy();

        // Paket mengirim event ini tanpa user tujuan bila akun itu sudah hilang.
        event(new LeaveImpersonation($superAdmin));

        Log::shouldHaveReceived('info')->with('Impersonation ended.', Mockery::on(
            fn (array $context): bool => $context['impersonator_id'] === $superAdmin->getKey()
                && $context['impersonated_id'] === null
                && $context['ip'] === '127.0.0.1'
        ))->once();
    }

    private function makeUser(string $role, bool $active = true, ?Unit $unit = null): User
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

        return $user->fresh();
    }
}
