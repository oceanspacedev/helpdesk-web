<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\PermissionCatalog;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Predis\Client;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

class FoundationAuditCommand extends Command
{
    protected $signature = 'foundation:audit';

    protected $description = 'Cek data sebelum rilis fondasi (hanya membaca): lingkungan, role, dan permission';

    private const OBSERVABILITY_PERMISSIONS = [
        'View:Horizon',
        'View:LogViewer',
        'Download:LogViewer',
        'Delete:LogViewer',
        'Impersonate:User',
    ];

    /**
     * Digabung dengan ':Role' saat dipakai. Key utuhnya sengaja tidak ditulis
     * di sini: tes paritas Shield menganggap setiap key di app/ diperiksa kode.
     */
    private const ROLE_MANAGEMENT_ACTIONS = ['ViewAny', 'Update', 'Create', 'Delete'];

    private string $guard = 'web';

    /**
     * Hanya membaca: query builder saja, tanpa model spatie (yang mengisi
     * cache permission), tanpa tulis ke database, cache, atau antrean. Yang
     * dicetak tentang user hanya id dan nama. Blok yang tidak bisa dijalankan
     * dicetak sebagai "dilewati" dan perintah tetap selesai dengan kode 0.
     */
    public function handle(): int
    {
        $tables = config('permission.table_names');
        $superRole = User::superAdminRoleName();

        try {
            $this->guard = PermissionCatalog::guard();
        } catch (Throwable) {
            $this->guard = (string) config('auth.defaults.guard', 'web');
        }

        $this->block('Lingkungan (APP_ENV)', [], function (): void {
            $this->line((string) config('app.env'));
        });

        $this->block('Cache, antrean, dan prefix', [], function (): void {
            $this->table(['Pengaturan', 'Nilai'], [
                ['Cache store', $this->value(config('cache.default'))],
                ['Koneksi antrean', $this->value(config('queue.default'))],
                ['Prefix Redis', $this->value(config('database.redis.options.prefix'))],
                ['Prefix Horizon', $this->value(config('horizon.prefix'))],
            ]);
        });

        $this->block(
            'Role super dan jumlah pemegangnya',
            [$tables['roles'], $tables['model_has_roles']],
            function () use ($superRole): void {
                $this->table(['Role', 'Guard', 'Jumlah user pemegang'], [
                    [$superRole, $this->guard, $this->roleHolders($superRole)->count()],
                ]);
            },
        );

        $this->block(
            'Pemegang role '.$superRole,
            ['users', $tables['roles'], $tables['model_has_roles']],
            function () use ($superRole): void {
                $this->listing(['ID', 'Nama', 'Status'], $this->roleHolders($superRole)
                    ->map(fn ($user): array => [$user->id, $user->name, $this->status($user)])
                    ->all());
            },
        );

        $this->block(
            'Role selain '.$superRole.' yang memegang permission *:Role',
            [$tables['roles'], $tables['permissions'], $tables['role_has_permissions']],
            function () use ($superRole): void {
                $this->listing(['Role', 'Permission'], $this->roleGrants()
                    ->filter(fn ($grant): bool => $grant->role !== $superRole && str_ends_with($grant->permission, ':Role'))
                    ->groupBy('role')
                    ->map(fn (Collection $grants, string $role): array => [$role, $grants->pluck('permission')->sort()->implode(', ')])
                    ->values()
                    ->all());
            },
        );

        $this->block(
            'Pemegang permission observability dan impersonate',
            ['users', $tables['roles'], $tables['permissions'], $tables['role_has_permissions'], $tables['model_has_permissions']],
            function (): void {
                $roles = $this->roleGrants()->groupBy('permission');
                $users = $this->directGrants(self::OBSERVABILITY_PERMISSIONS)->groupBy('permission');

                $this->table(['Permission', 'Role pemegang', 'User pemegang langsung (id nama)'], array_map(
                    fn (string $permission): array => [
                        $permission,
                        $this->joined($roles->get($permission, collect())->pluck('role')),
                        $this->joined($users->get($permission, collect())->map(fn ($user): string => $user->id.' '.$user->name)),
                    ],
                    self::OBSERVABILITY_PERMISSIONS,
                ));
            },
        );

        $this->block('Baris permission usang', [$tables['permissions']], function (): void {
            $this->line(PermissionCatalog::stalePermissions()->count().' baris (daftarnya: php artisan permissions:prune-stale)');
        });

        $this->block(
            'Role pemegang View:User',
            [$tables['roles'], $tables['permissions'], $tables['role_has_permissions']],
            function (): void {
                $this->line($this->joined($this->roleGrants()->where('permission', 'View:User')->pluck('role')));
            },
        );

        $this->block('QUEUE_CONNECTION dan ketersediaan Redis (hanya config)', [], function (): void {
            $client = $this->value(config('database.redis.client'));

            $this->table(['Pengaturan', 'Nilai'], [
                ['QUEUE_CONNECTION', $this->value(config('queue.default'))],
                ['Koneksi antrean redis terdefinisi', $this->yesNo(is_array(config('queue.connections.redis')))],
                ['Redis client', $client],
                ['Ekstensi PHP redis', $this->yesNo(extension_loaded('redis'))],
                ['Paket predis', $this->yesNo(class_exists(Client::class))],
                ['Koneksi Redis default terdefinisi', $this->yesNo(is_array(config('database.redis.default')))],
            ]);
        });

        $this->block(
            'User aktif tanpa role',
            ['users', $tables['model_has_roles']],
            function () use ($tables): void {
                $modelKey = config('permission.column_names.model_morph_key') ?: 'model_id';
                $pivot = $tables['model_has_roles'];

                $count = DB::table('users')
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->whereNotExists(fn ($query) => $query
                        ->from($pivot)
                        ->whereColumn($pivot.'.'.$modelKey, 'users.id')
                        ->where($pivot.'.model_type', (new User)->getMorphClass()))
                    ->count();

                $this->line($count.' user (migrasi backfill memberi mereka role '.User::DEFAULT_ROLE.')');
            },
        );

        $this->block(
            'Role pemegang ViewAny:Role, Update:Role, Create:Role, Delete:Role',
            [$tables['roles'], $tables['permissions'], $tables['role_has_permissions']],
            function (): void {
                $roles = $this->roleGrants()->groupBy('permission');

                $this->table(['Permission', 'Role pemegang'], array_map(
                    fn (string $permission): array => [$permission, $this->joined($roles->get($permission, collect())->pluck('role'))],
                    array_map(fn (string $action): string => $action.':Role', self::ROLE_MANAGEMENT_ACTIONS),
                ));
            },
        );

        $this->block('Role sistem', [$tables['roles']], function () use ($tables): void {
            $guards = DB::table($tables['roles'])
                ->whereIn('name', User::systemRoleNames())
                ->orderBy('guard_name')
                ->get(['name', 'guard_name'])
                ->groupBy('name');

            $this->table(['Role', 'Ada', 'Guard'], array_map(
                fn (string $role): array => [
                    $role,
                    $this->yesNo($guards->has($role)),
                    $guards->has($role) ? $guards->get($role)->pluck('guard_name')->implode(', ') : '-',
                ],
                User::systemRoleNames(),
            ));
        });

        $this->newLine();
        $this->line('<comment>Dicek manual di server</comment>');
        foreach ([
            'Log akses /filament-impersonate/leave (log web server).',
            'Apakah Redis/cache dipakai bersama staging dan produksi: bandingkan prefix dan nomor DB di kedua server.',
            'Apakah server Redis benar-benar hidup dan bisa dihubungi (perintah ini hanya membaca config).',
            'Langkah deploy yang sebenarnya dipakai (repo ini tidak punya skrip deploy), termasuk apakah migrate dijalankan.',
            'Entri cron dan supervisor (schedule:run, horizon).',
        ] as $item) {
            $this->line('- '.$item);
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $tables
     */
    private function block(string $title, array $tables, Closure $body): void
    {
        $this->newLine();
        $this->line('<comment>'.$title.'</comment>');

        try {
            foreach ($tables as $table) {
                if (! Schema::hasTable($table)) {
                    $this->line('dilewati: tabel '.$table.' tidak ada');

                    return;
                }
            }

            $body();
        } catch (Throwable $exception) {
            // Pesan exception tidak dicetak: bisa memuat host atau nama akun database.
            $this->line('dilewati: pemeriksaan gagal ('.class_basename($exception).')');
        }
    }

    /**
     * @param  list<string>  $headers
     * @param  list<array<int, mixed>>  $rows
     */
    private function listing(array $headers, array $rows): void
    {
        if ($rows === []) {
            $this->line('tidak ada');

            return;
        }

        $this->table($headers, $rows);
    }

    /**
     * User pemegang sebuah role guard panel, termasuk yang nonaktif atau dihapus.
     *
     * @return Collection<int, object>
     */
    private function roleHolders(string $role): Collection
    {
        $tables = config('permission.table_names');
        $pivot = $tables['model_has_roles'];
        $modelKey = config('permission.column_names.model_morph_key') ?: 'model_id';

        return DB::table($tables['roles'])
            ->join($pivot, $pivot.'.'.app(PermissionRegistrar::class)->pivotRole, '=', $tables['roles'].'.id')
            ->join('users', 'users.id', '=', $pivot.'.'.$modelKey)
            ->where($tables['roles'].'.name', $role)
            ->where($tables['roles'].'.guard_name', $this->guard)
            ->where($pivot.'.model_type', (new User)->getMorphClass())
            ->orderBy('users.id')
            ->get(['users.id', 'users.name', 'users.is_active', 'users.deleted_at']);
    }

    /**
     * Pasangan role dan permission guard panel.
     *
     * @return Collection<int, object>
     */
    private function roleGrants(): Collection
    {
        $tables = config('permission.table_names');
        $registrar = app(PermissionRegistrar::class);
        $pivot = $tables['role_has_permissions'];

        return DB::table($pivot)
            ->join($tables['roles'], $tables['roles'].'.id', '=', $pivot.'.'.$registrar->pivotRole)
            ->join($tables['permissions'], $tables['permissions'].'.id', '=', $pivot.'.'.$registrar->pivotPermission)
            ->where($tables['permissions'].'.guard_name', $this->guard)
            ->orderBy($tables['roles'].'.name')
            ->get([$tables['roles'].'.name as role', $tables['permissions'].'.name as permission']);
    }

    /**
     * User yang memegang permission langsung, bukan lewat role.
     *
     * @param  list<string>  $permissions
     * @return Collection<int, object>
     */
    private function directGrants(array $permissions): Collection
    {
        $tables = config('permission.table_names');
        $pivot = $tables['model_has_permissions'];
        $modelKey = config('permission.column_names.model_morph_key') ?: 'model_id';

        return DB::table($pivot)
            ->join($tables['permissions'], $tables['permissions'].'.id', '=', $pivot.'.'.app(PermissionRegistrar::class)->pivotPermission)
            ->join('users', 'users.id', '=', $pivot.'.'.$modelKey)
            ->where($pivot.'.model_type', (new User)->getMorphClass())
            ->where($tables['permissions'].'.guard_name', $this->guard)
            ->whereIn($tables['permissions'].'.name', $permissions)
            ->orderBy('users.id')
            ->get(['users.id', 'users.name', $tables['permissions'].'.name as permission']);
    }

    private function status(object $user): string
    {
        return match (true) {
            $user->deleted_at !== null => 'dihapus',
            ! $user->is_active => 'nonaktif',
            default => 'aktif',
        };
    }

    /**
     * @param  Collection<int, string>  $items
     */
    private function joined(Collection $items): string
    {
        return $items->isEmpty() ? '-' : $items->unique()->sort()->implode(', ');
    }

    private function value(mixed $value): string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : '(tidak diatur)';
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'ya' : 'tidak';
    }
}
