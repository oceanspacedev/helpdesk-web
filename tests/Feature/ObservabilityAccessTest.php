<?php

namespace Tests\Feature;

use App\Http\Middleware\RejectDeactivatedObservabilitySession;
use App\Models\User;
use App\Support\ObservabilityAccess;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Horizon\Http\Middleware\Authenticate as HorizonAuthenticate;
use Livewire\Livewire;
use Opcodes\LogViewer\Http\Middleware\AuthorizeLogViewer;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\CreatesHelpdeskIntegrationSchema;
use Tests\TestCase;

/**
 * Horizon dan Log Viewer butuh dua syarat: akses tiket global dan permission
 * Shield. Super Admin tetap lolos gate lewat Gate::before, jadi Horizon::auth
 * dan tautan sidebar memanggil ObservabilityAccess langsung.
 */
class ObservabilityAccessTest extends TestCase
{
    use CreatesHelpdeskIntegrationSchema;

    private const PERMISSIONS = ['View:Horizon', 'View:LogViewer', 'Download:LogViewer', 'Delete:LogViewer'];

    private const LOG_VIEWER_API = 'https://helpdesk.example.test/log-viewer/api/folders';

    private int $sequence = 0;

    private string|false $logViewerEnabled;

    protected function setUp(): void
    {
        // Log Viewer dimatikan di phpunit.xml; route-nya hanya terdaftar bila aktif saat boot.
        $this->logViewerEnabled = getenv('LOG_VIEWER_ENABLED');
        $this->setLogViewerEnv('true');

        parent::setUp();

        config([
            'app.url' => 'http://localhost',
            'log-viewer.api_stateful_domains' => ['localhost'],
            'sanctum.stateful' => ['localhost'],
        ]);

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
        foreach ([...self::PERMISSIONS, 'ViewAny:Role', 'View:Role', 'Update:Role'] as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }
        $this->seed(RoleSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->setLogViewerEnv($this->logViewerEnabled);
    }

    public function test_permission_keys_and_labels_match_the_shield_config(): void
    {
        $this->assertSame(self::PERMISSIONS, array_keys(ObservabilityAccess::shieldPermissions()));
        $this->assertTrue(config('filament-shield.shield_resource.tabs.custom_permissions'));

        foreach (ObservabilityAccess::shieldPermissions() as $permission => $label) {
            $this->assertSame($label, config('filament-shield.custom_permissions')[$permission] ?? null, $permission);
            // Shield memformat ulang key custom permission; hasilnya harus tetap sama persis.
            $this->assertArrayHasKey($permission, FilamentShield::getCustomPermissions());
        }
    }

    public function test_seeder_gives_the_permissions_to_super_admin_only(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            $this->assertTrue(Role::findByName('Super Admin')->hasPermissionTo($permission), $permission);

            foreach (['Master Admin', 'Admin Unit', 'Staff Unit', 'User'] as $role) {
                $this->assertFalse(Role::findByName($role)->hasPermissionTo($permission), $role.' '.$permission);
            }
        }
    }

    public function test_migration_creates_the_permissions_and_grants_them_to_super_admin_only(): void
    {
        Permission::query()->whereIn('name', self::PERMISSIONS)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $migration = require database_path('migrations/2026_12_06_000001_grant_observability_permissions.php');
        $migration->up();
        $migration->up();

        $this->assertSame(4, Permission::query()->whereIn('name', self::PERMISSIONS)->count());

        foreach (self::PERMISSIONS as $permission) {
            $this->assertTrue(Role::findByName('Super Admin')->hasPermissionTo($permission), $permission);

            foreach (['Master Admin', 'Admin Unit', 'Staff Unit', 'User'] as $role) {
                $this->assertFalse(Role::findByName($role)->hasPermissionTo($permission), $role.' '.$permission);
            }
        }

        $this->assertTrue(ObservabilityAccess::canDeleteLogs($this->makeUser('Super Admin')));

        $migration->down();

        $this->assertSame(0, Permission::query()->whereIn('name', self::PERMISSIONS)->count());
        $this->assertSame(0, Role::findByName('Super Admin')->permissions()->whereIn('name', self::PERMISSIONS)->count());
    }

    public function test_saving_the_super_admin_role_on_the_roles_page_keeps_the_permissions(): void
    {
        $role = Role::findByName('Super Admin');

        $this->actingAs($this->makeUser('Super Admin'));

        Livewire::test(EditRole::class, ['record' => $role->getKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $permission) {
            $this->assertTrue($role->fresh()->hasPermissionTo($permission), $permission);
        }
    }

    public function test_access_needs_both_global_ticket_access_and_the_permission(): void
    {
        $superAdmin = $this->makeUser('Super Admin');
        $masterAdmin = $this->makeUser('Master Admin');
        $masterWithAll = $this->makeUser('Master Admin', self::PERMISSIONS);
        $unitAdminWithAll = $this->makeUser('Admin Unit', self::PERMISSIONS);

        foreach (['canViewHorizon', 'canViewLogViewer', 'canDownloadLogs', 'canDeleteLogs', 'allowed'] as $method) {
            $this->assertTrue(ObservabilityAccess::{$method}($superAdmin), 'Super Admin '.$method);
            $this->assertTrue(ObservabilityAccess::{$method}($masterWithAll), 'Master Admin + permission '.$method);
            $this->assertFalse(ObservabilityAccess::{$method}($masterAdmin), 'Master Admin '.$method);
            $this->assertFalse(ObservabilityAccess::{$method}($unitAdminWithAll), 'Admin Unit + permission '.$method);
            $this->assertFalse(ObservabilityAccess::{$method}(null), 'guest '.$method);
        }

        foreach (['viewHorizon', 'viewLogViewer', 'downloadLogFile', 'downloadLogFolder', 'deleteLogFile', 'deleteLogFolder'] as $ability) {
            $this->assertTrue(Gate::forUser($masterWithAll)->allows($ability), $ability);
            $this->assertFalse(Gate::forUser($masterAdmin)->allows($ability), $ability);
            $this->assertFalse(Gate::forUser($unitAdminWithAll)->allows($ability), $ability);
        }
    }

    public function test_horizon_and_log_viewer_are_granted_independently(): void
    {
        $horizonOnly = $this->makeUser('Master Admin', ['View:Horizon']);
        $logsOnly = $this->makeUser('Master Admin', ['View:LogViewer']);

        $this->assertTrue(ObservabilityAccess::canViewHorizon($horizonOnly));
        $this->assertFalse(ObservabilityAccess::canViewLogViewer($horizonOnly));
        $this->assertTrue(ObservabilityAccess::allowed($horizonOnly));

        $this->assertFalse(ObservabilityAccess::canViewHorizon($logsOnly));
        $this->assertTrue(ObservabilityAccess::canViewLogViewer($logsOnly));
        $this->assertTrue(ObservabilityAccess::allowed($logsOnly));
        $this->assertFalse(ObservabilityAccess::canDownloadLogs($logsOnly));
        $this->assertFalse(ObservabilityAccess::canDeleteLogs($logsOnly));
    }

    public function test_log_download_and_delete_need_the_view_permission_too(): void
    {
        $withoutView = $this->makeUser('Master Admin', ['Download:LogViewer', 'Delete:LogViewer']);
        $withView = $this->makeUser('Master Admin', ['View:LogViewer', 'Download:LogViewer', 'Delete:LogViewer']);

        $this->assertFalse(ObservabilityAccess::canDownloadLogs($withoutView));
        $this->assertFalse(ObservabilityAccess::canDeleteLogs($withoutView));
        $this->assertTrue(ObservabilityAccess::canDownloadLogs($withView));
        $this->assertTrue(ObservabilityAccess::canDeleteLogs($withView));

        foreach (['downloadLogFile', 'downloadLogFolder', 'deleteLogFile', 'deleteLogFolder'] as $ability) {
            $this->assertFalse(Gate::forUser($withoutView)->allows($ability), $ability);
            $this->assertTrue(Gate::forUser($withView)->allows($ability), $ability);
        }
    }

    public function test_super_admin_without_the_permission_passes_the_gate_but_not_the_class_check(): void
    {
        Role::findByName('Super Admin')->revokePermissionTo(self::PERMISSIONS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $superAdmin = $this->makeUser('Super Admin');

        $this->assertFalse(ObservabilityAccess::allowed($superAdmin));
        // Diterima: Gate::before meloloskan Super Admin di semua gate.
        $this->assertTrue(Gate::forUser($superAdmin)->allows('viewLogViewer'));

        $this->actingAs($superAdmin)->get('/horizon')->assertForbidden();
    }

    public function test_horizon_http_access(): void
    {
        $this->get('/horizon')->assertForbidden();

        $this->actingAs($this->makeUser('Super Admin'))->get('/horizon')->assertOk();
        $this->actingAs($this->makeUser('Master Admin', ['View:Horizon']))->get('/horizon')->assertOk();

        $this->actingAs($this->makeUser('Master Admin'))->get('/horizon')->assertForbidden();
        $this->actingAs($this->makeUser('Master Admin', ['View:LogViewer']))->get('/horizon')->assertForbidden();
        $this->actingAs($this->makeUser('Admin Unit', ['View:Horizon']))->get('/horizon')->assertForbidden();
    }

    public function test_log_viewer_api_uses_the_web_session_and_answers_from_another_host(): void
    {
        $this->assertContains('web', app('router')->getRoutes()->getByName('log-viewer.folders')->gatherMiddleware());

        $this->withHeader('Referer', 'https://helpdesk.example.test/log-viewer');

        $this->get(self::LOG_VIEWER_API)->assertForbidden();

        $this->actingAs($this->makeUser('Super Admin'))->get(self::LOG_VIEWER_API)->assertOk();
        $this->actingAs($this->makeUser('Master Admin', ['View:LogViewer']))->get(self::LOG_VIEWER_API)->assertOk();

        $this->actingAs($this->makeUser('Master Admin'))->get(self::LOG_VIEWER_API)->assertForbidden();
        $this->actingAs($this->makeUser('Master Admin', ['View:Horizon']))->get(self::LOG_VIEWER_API)->assertForbidden();
        $this->actingAs($this->makeUser('Admin Unit', ['View:LogViewer']))->get(self::LOG_VIEWER_API)->assertForbidden();
    }

    public function test_a_session_of_a_deactivated_account_is_refused_on_every_ui_and_api_route(): void
    {
        $this->withHeader('Referer', 'https://helpdesk.example.test/log-viewer');

        $urls = ['/horizon', '/horizon/api/stats', '/log-viewer', self::LOG_VIEWER_API];
        $accounts = [
            'Super Admin' => $this->makeUser('Super Admin'),
            'Master Admin' => $this->makeUser('Master Admin', self::PERMISSIONS),
        ];

        foreach ($accounts as $label => $user) {
            // Sesi dibuat lewat login selagi akun masih aktif.
            $this->actingAs($user);
            $this->get('/horizon')->assertOk();
            $this->get('/log-viewer')->assertOk();
            $this->get(self::LOG_VIEWER_API)->assertOk();

            User::query()->whereKey($user->getKey())->update(['is_active' => false]);
            // Guard membaca ulang akun dari database pada request berikutnya.
            $this->app['auth']->forgetGuards();
            $session = [$this->app['auth']->guard('web')->getName() => $user->getKey()];

            foreach ($urls as $url) {
                $this->withSession($session)->get($url)->assertForbidden();
                $this->app['auth']->forgetGuards();
            }

            $inactive = $user->fresh();
            foreach (['canViewHorizon', 'canViewLogViewer', 'canDownloadLogs', 'canDeleteLogs', 'allowed'] as $method) {
                $this->assertFalse(ObservabilityAccess::{$method}($inactive), $label.' '.$method);
            }
            $this->assertTrue(ObservabilityAccess::isDeactivated($inactive), $label);

            // Super Admin nonaktif masih lolos gate lewat Gate::before; middleware-lah yang menolaknya.
            $this->assertSame($label === 'Super Admin', Gate::forUser($inactive)->allows('viewLogViewer'), $label);
        }
    }

    public function test_every_horizon_and_log_viewer_route_rejects_deactivated_sessions_before_authorizing(): void
    {
        $guarded = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with((string) $route->getName(), 'horizon.')
                || str_starts_with((string) $route->getName(), 'log-viewer.'));

        $this->assertGreaterThan(20, $guarded->count());

        foreach ($guarded as $route) {
            // Grup (web, horizon) diurai menjadi kelas middleware sesuai urutan jalannya.
            $middleware = array_map(
                static fn (mixed $name): string => is_string($name) ? explode(':', $name)[0] : $name::class,
                app('router')->gatherRouteMiddleware($route),
            );
            $position = array_search(RejectDeactivatedObservabilitySession::class, $middleware, true);

            $this->assertNotFalse($position, $route->getName());
            $this->assertGreaterThan(array_search(StartSession::class, $middleware, true), $position, $route->getName());

            $authorize = array_search(AuthorizeLogViewer::class, $middleware, true);
            $authorize = $authorize === false ? array_search(HorizonAuthenticate::class, $middleware, true) : $authorize;

            $this->assertNotFalse($authorize, $route->getName());
            $this->assertLessThan($authorize, $position, $route->getName());
        }
    }

    public function test_guests_and_active_accounts_pass_the_deactivation_check(): void
    {
        $this->assertFalse(ObservabilityAccess::isDeactivated(null));
        $this->assertFalse(ObservabilityAccess::isDeactivated($this->makeUser('Super Admin')));

        $deleted = $this->makeUser('Super Admin');
        $deleted->delete();
        $this->assertTrue(ObservabilityAccess::isDeactivated($deleted));
        $this->assertFalse(ObservabilityAccess::allowed($deleted));
    }

    public function test_navigation_items_have_no_group(): void
    {
        $items = ObservabilityAccess::filamentNavigationItems();

        $this->assertCount(2, $items);
        $this->assertSame('Horizon', $items[0]->getLabel());
        $this->assertSame('Log Viewer', $items[1]->getLabel());
        $this->assertNull($items[0]->getGroup());
        $this->assertNull($items[1]->getGroup());
        $this->assertStringEndsWith('/horizon', $items[0]->getUrl());
        $this->assertStringEndsWith('/log-viewer', $items[1]->getUrl());
    }

    public function test_admin_panel_shows_the_footer_links_only_to_allowed_users(): void
    {
        $horizon = 'href="'.url('/horizon').'"';
        $logViewer = 'href="'.url('/log-viewer').'"';

        $this->actingAs($this->makeUser('Super Admin'))->get('/admin')
            ->assertOk()
            ->assertSee($horizon, false)
            ->assertSee($logViewer, false)
            ->assertDontSee('Observability');

        $this->actingAs($this->makeUser('Master Admin', ['View:LogViewer']))->get('/admin')
            ->assertOk()
            ->assertDontSee($horizon, false)
            ->assertSee($logViewer, false);

        foreach ([$this->makeUser('Master Admin'), $this->makeUser('Admin Unit', self::PERMISSIONS)] as $user) {
            $this->actingAs($user)->get('/admin')
                ->assertOk()
                ->assertDontSee($horizon, false)
                ->assertDontSee($logViewer, false);
        }
    }

    public function test_horizon_snapshot_is_scheduled_only_for_a_redis_queue(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, 'horizon:snapshot'));

        $this->assertNotNull($event);

        config(['queue.default' => 'sync']);
        $this->assertFalse($event->filtersPass($this->app));

        config(['queue.default' => 'redis']);
        $this->assertTrue($event->filtersPass($this->app));
    }

    private function setLogViewerEnv(string|false $value): void
    {
        if ($value === false) {
            putenv('LOG_VIEWER_ENABLED');
            unset($_ENV['LOG_VIEWER_ENABLED'], $_SERVER['LOG_VIEWER_ENABLED']);

            return;
        }

        putenv('LOG_VIEWER_ENABLED='.$value);
        $_ENV['LOG_VIEWER_ENABLED'] = $value;
        $_SERVER['LOG_VIEWER_ENABLED'] = $value;
    }

    /**
     * @param  list<string>  $permissions  permission langsung, di luar bawaan role
     */
    private function makeUser(string $role, array $permissions = []): User
    {
        $this->sequence++;

        $user = User::create([
            'name' => $role.' '.$this->sequence,
            'email' => 'observability-'.$this->sequence.'@example.test',
            'email_verified_at' => now(),
            'email_verified_via' => 'admin',
            'phone' => sprintf('62812008%05d', $this->sequence),
            'is_active' => true,
        ]);
        $user->ensurePrimaryUnitMembership();
        $user->assignRole($role);
        $user->givePermissionTo($permissions);

        return $user->fresh();
    }
}
