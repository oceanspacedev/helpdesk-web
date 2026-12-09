<?php

namespace App\Providers;

use App\Filament\Auth\Pages\EmailLogin;
use App\Filament\Auth\Pages\PhoneLogin;
use App\Filament\Livewire\PersonalInfo;
use App\Filament\Livewire\UpdatePassword;
use App\Models\Ticket;
use App\Models\User;
use App\Policies\ExceptionPolicy;
use App\Policies\RolePolicy;
use App\Services\Integrations\HelpdeskMcpConfiguration;
use App\Services\Integrations\IntegrationConnector;
use App\Services\Integrations\PublicReporterIdentityService;
use App\Support\AuditedImpersonateManager;
use App\Support\ObservabilityAccess;
use BezhanSalleh\FilamentExceptions\Models\Exception;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use STS\FilamentImpersonate\Events\EnterImpersonation;
use STS\FilamentImpersonate\Events\LeaveImpersonation;
use STS\FilamentImpersonate\ImpersonateManager;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(HelpdeskMcpConfiguration::class);
        // Satu daftar kategori per request untuk wizard "Hubungkan sistem".
        $this->app->scoped(IntegrationConnector::class);
        // Logs the end of an impersonation that the package ends silently (logout, new login).
        $this->app->scoped(ImpersonateManager::class, AuditedImpersonateManager::class);
    }

    protected function registerAuthorization(): void
    {
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Exception::class, ExceptionPolicy::class);

        Gate::before(function (User $user, string $ability, array $arguments = []): ?bool {
            if (! $user->isSuperAdmin()) {
                return null;
            }

            // Tiket eksternal dikelola sistem tujuan (kontrak §5): Super Admin
            // pun tidak boleh mengubah/memindah/memproses dari helpdesk, jadi
            // keputusan diserahkan ke TicketPolicy.
            $subject = $arguments[0] ?? null;

            if ($subject instanceof Ticket
                && $subject->isExternal()
                && in_array($ability, ['update', 'process'], true)) {
                return null;
            }

            return true;
        });
    }

    /**
     * Aplikasi memeriksa role ini lewat nama dan guard-nya, jadi tidak boleh
     * dihapus, diganti namanya, atau dipindah guard dari halaman Roles. Gate::before meloloskan Super Admin
     * dari RolePolicy, karena itu dijaga di event model.
     */
    protected function protectSystemRoles(): void
    {
        Role::deleting(fn (Role $role): bool => ! in_array($role->name, User::systemRoleNames(), true));

        Role::updating(function (Role $role): void {
            if (! in_array((string) $role->getOriginal('name'), User::systemRoleNames(), true)) {
                return;
            }

            if ($role->isDirty('name')) {
                throw ValidationException::withMessages([
                    'data.name' => 'Nama role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.',
                ]);
            }

            // Role sistem dicari di guard web saat diberikan ke akun dan saat sinkronisasi.
            if ($role->isDirty('guard_name')) {
                throw ValidationException::withMessages([
                    'data.guard_name' => 'Guard role sistem tidak boleh diubah karena dipakai langsung oleh aplikasi.',
                ]);
            }
        });
    }

    /**
     * Role sistem membatalkan penghapusannya sendiri. Tampilkan alasannya,
     * bukan diam tanpa terjadi apa-apa.
     */
    protected function explainBlockedDeletions(): void
    {
        DeleteAction::configureUsing(function (DeleteAction $action): void {
            $action
                ->failureNotificationTitle('Data tidak dapat dihapus')
                ->failureNotificationBody(fn (Model $record): ?string => $record instanceof Role && in_array($record->name, User::systemRoleNames(), true)
                    ? 'Role sistem dipakai langsung oleh aplikasi dan tidak boleh dihapus.'
                    : null);
        });

        DeleteBulkAction::configureUsing(function (DeleteBulkAction $action): void {
            $action->missingBulkProcessingFailureNotificationMessage(
                fn (int $failureCount): string => "{$failureCount} data tidak dihapus karena masih dipakai oleh data lain atau dilindungi sistem.",
            );
        });
    }

    /**
     * Helpdesk belum memakai activity log, jadi masuk dan keluar "Masuk sebagai"
     * dicatat ke log aplikasi agar bisa diaudit. Akhir sesi tanpa event Leave
     * (logout, login baru) dicatat AuditedImpersonateManager.
     */
    protected function logImpersonation(): void
    {
        Event::listen(EnterImpersonation::class, function (EnterImpersonation $event): void {
            Log::info('Impersonation started.', [
                'impersonator_id' => $event->impersonator->getAuthIdentifier(),
                'impersonated_id' => $event->impersonated->getAuthIdentifier(),
                'ip' => request()->ip(),
            ]);
        });

        Event::listen(LeaveImpersonation::class, function (LeaveImpersonation $event): void {
            Log::info('Impersonation ended.', [
                'impersonator_id' => $event->impersonator->getAuthIdentifier(),
                'impersonated_id' => $event->impersonated?->getAuthIdentifier(),
                'ip' => request()->ip(),
            ]);
        });
    }

    public function boot(): void
    {
        Livewire::component('phone-login', PhoneLogin::class);
        Livewire::component('email-login', EmailLogin::class);
        Livewire::component('app.filament.livewire.personal-info', PersonalInfo::class);
        Livewire::component('app.filament.livewire.update-password', UpdatePassword::class);

        if (PHP_OS_FAMILY === 'Windows' && $this->app->runningInConsole()) {
            ServeCommand::$passthroughVariables = array_values(array_unique([
                ...ServeCommand::$passthroughVariables,
                'TEMP',
                'TMP',
                'TMPDIR',
            ]));
        }

        ObservabilityAccess::register();
        $this->registerAuthorization();
        $this->protectSystemRoles();
        $this->explainBlockedDeletions();
        $this->logImpersonation();

        View::prependNamespace('filament-panels', resource_path('views/vendor/filament-panels'));

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Webhook sistem eksternal bisa mengirim banyak event sekaligus
        // (mis. setelah retry); batasnya per integrasi dan per IP.
        RateLimiter::for('integration-events', function (Request $request) {
            return Limit::perMinute(600)->by('integration-events:'.(string) $request->route('integration').':'.$request->ip());
        });

        // Dashboard TV memanggil daftar/ringkasan berkala; stream dibatasi
        // karena tiap koneksi memegang satu worker PHP.
        RateLimiter::for('dashboard', function (Request $request) {
            return Limit::perMinute(120)->by('dashboard:'.$request->ip());
        });

        RateLimiter::for('dashboard-stream', function (Request $request) {
            return Limit::perMinute(20)->by('dashboard-stream:'.$request->ip());
        });

        RateLimiter::for('mcp', function (Request $request) {
            $perMinute = app(HelpdeskMcpConfiguration::class)->rateLimitPerMinute();
            $token = (string) $request->bearerToken();

            return [
                Limit::perMinute($perMinute)->by('mcp-token:'.($token !== '' ? sha1($token) : $request->ip())),
                Limit::perMinute($perMinute * 2)->by('mcp-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('mcp-pre-auth', function (Request $request) {
            return [
                Limit::perSecond(100)->by('mcp-pre-auth-second:'.$request->ip()),
                Limit::perMinute(1200)->by('mcp-pre-auth-minute:'.$request->ip()),
            ];
        });

        RateLimiter::for('public-ticket-submit', function (Request $request) {
            $deviceToken = (string) $request->cookie(PublicReporterIdentityService::COOKIE_NAME, '');
            $deviceKey = preg_match('/^[A-Za-z0-9]{64}$/D', $deviceToken)
                ? hash('sha256', $deviceToken)
                : hash('sha256', (string) $request->ip()."\0".(string) $request->userAgent());

            return [
                Limit::perMinute(3)->by('public-ticket-device:'.$deviceKey),
                Limit::perMinute(30)->by('public-ticket-ip:'.$request->ip()),
            ];
        });

        // Definisi form sistem eksternal untuk form publik; dimuat setiap
        // pelapor memilih kategori unit berintegrasi.
        RateLimiter::for('public-external-form', function (Request $request) {
            $deviceToken = (string) $request->cookie(PublicReporterIdentityService::COOKIE_NAME, '');
            $deviceKey = preg_match('/^[A-Za-z0-9]{64}$/D', $deviceToken)
                ? hash('sha256', $deviceToken)
                : hash('sha256', (string) $request->ip()."\0".(string) $request->userAgent());

            return [
                Limit::perMinute(30)->by('public-external-form-device:'.$deviceKey),
                Limit::perMinute(120)->by('public-external-form-ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('public-reporter-identify', function (Request $request) {
            $clientKey = hash('sha256', (string) $request->ip()."\0".(string) $request->userAgent());

            return [
                Limit::perMinute(10)->by('public-reporter-client:'.$clientKey),
                Limit::perHour(120)->by('public-reporter-ip:'.$request->ip()),
            ];
        });
    }
}
