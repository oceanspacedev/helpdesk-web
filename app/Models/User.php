<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use App\Support\PhoneNumber;
use App\Support\SchemaPresence;
use BezhanSalleh\FilamentShield\Traits\HasPanelShield;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

/**
 * Class User.
 *
 * @property int $id
 * @property null|int $unit_id
 * @property null|int $business_entity_id
 * @property string $name
 * @property null|string $email
 * @property null|Carbon $email_verified_at
 * @property null|string $email_verified_via
 * @property null|string $password
 * @property null|string $two_factor_secret
 * @property null|string $two_factor_recovery_codes
 * @property null|Carbon $two_factor_confirmed_at
 * @property null|string $remember_token
 * @property null|Carbon $created_at
 * @property null|Carbon $updated_at
 * @property null|string $identity
 * @property null|string $job_title
 * @property null|string $job_level
 * @property null|Carbon $talenta_synced_at
 * @property null|string $phone
 * @property null|string $phone_normalized
 * @property null|int $user_level_id
 * @property bool $is_active
 * @property null|string $deleted_at
 * @property null|Unit $unit
 * @property null|BusinessEntity $businessEntity
 * @property Collection|Comment[] $comments
 * @property Collection|Ticket[] $tickets
 */
class User extends Authenticatable implements FilamentUser, MustVerifyEmail
{
    use HasFactory, HasPanelShield, HasRoles, Notifiable, SoftDeletes;

    protected $table = 'users';

    protected $casts = [
        'unit_id' => 'int',
        'business_entity_id' => 'int',
        'email_verified_at' => 'datetime',
        'talenta_synced_at' => 'datetime',
        'two_factor_confirmed_at' => 'datetime',
        'user_level_id' => 'int',
        'is_active' => 'bool',
    ];

    protected $hidden = [
        'password',
        'two_factor_secret',
        'remember_token',
    ];

    protected $fillable = [
        'unit_id',
        'business_entity_id',
        'name',
        'email',
        'email_verified_at',
        'email_verified_via',
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'remember_token',
        'identity',
        'job_title',
        'job_level',
        'phone',
        'user_level_id',
        'is_active',
    ];

    public const MASTER_ADMIN_ROLE = 'Master Admin';

    public const ADMIN_UNIT_ROLE = 'Admin Unit';

    public const STAFF_UNIT_ROLE = 'Staff Unit';

    /**
     * Role pelapor. Setiap akun baru mendapatkannya lewat event created di
     * bawah, dari jalur mana pun akun itu dibuat.
     */
    public const DEFAULT_ROLE = 'User';

    protected static function booted(): void
    {
        static::created(function (User $user): void {
            $user->assignDefaultRole();
        });

        static::saving(function (User $user): void {
            $user->phone_normalized = PhoneNumber::canonical($user->phone);

            // Mengganti alamat email membatalkan bukti kepemilikan alamat lama.
            if ($user->exists && $user->isDirty('email')) {
                $user->email_verified_at = null;
                $user->email_verified_via = null;
            } elseif ($user->email_verified_at === null) {
                $user->email_verified_via = null;
            }
        });
    }

    /**
     * Email dari Talenta dipercaya tanpa verifikasi ulang: Talenta mewajibkan
     * email karyawan yang aktif.
     */
    public const EMAIL_VERIFIED_VIA_TALENTA = 'talenta';

    /**
     * Laravel 13 skips remember-me recall when the password column is null.
     * OTP accounts have no password; an empty string keeps the cookie HMAC stable
     * so "Ingat saya" still signs them back in after the session cookie is gone.
     */
    public function getAuthPassword(): string
    {
        return $this->password ?? '';
    }

    public function canUseVerifiedEmail(): bool
    {
        return filled($this->email)
            && $this->hasVerifiedEmail()
            && in_array((string) $this->email_verified_via, [
                'admin',
                'email_link',
                'socialite',
                self::EMAIL_VERIFIED_VIA_TALENTA,
            ], true);
    }

    public function hasTalentaEmail(): bool
    {
        return filled($this->email)
            && $this->email_verified_at !== null
            && $this->email_verified_via === self::EMAIL_VERIFIED_VIA_TALENTA;
    }

    /**
     * Mendapatkan semua entitas yang terkait dengan pengguna.
     *
     * @return MorphMany
     */
    public function entities()
    {
        return $this->morphMany(UserEntity::class, 'entity');
    }

    /**
     * Divisi asal: dari Talenta, diatur admin, atau diisi sendiri oleh pelapor
     * di form publik. Isian pelapor tidak menjadikannya divisi yang ditangani.
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * Badan usaha tempat karyawan bekerja (dari Talenta).
     */
    public function businessEntity(): BelongsTo
    {
        return $this->belongsTo(BusinessEntity::class);
    }

    /**
     * Pastikan divisi asal ikut tercatat sebagai divisi yang ditangani.
     */
    public function ensurePrimaryUnitMembership(): void
    {
        if (! $this->unit_id || ! SchemaPresence::has('user_entities')) {
            return;
        }

        $this->units()->syncWithoutDetaching([(int) $this->unit_id]);
        $this->unsetRelation('units');
    }

    /**
     * Mendapatkan semua unit yang terkait dengan pengguna.
     *
     * @return HasManyThrough
     */
    public function units()
    {
        return $this->morphedByMany(Unit::class, 'entity', 'user_entities');
    }

    /**
     * Unit kerja yang berlaku untuk inbox tiket.
     *
     * Relasi user_entities adalah sumber utama. Kolom users.unit_id hanya
     * menjadi fallback ketika tabel relasi belum tersedia (misalnya migrasi
     * lama pada lingkungan pengujian).
     *
     * @return list<int>
     */
    public function assignedUnitIds(): array
    {
        if (SchemaPresence::has('user_entities')) {
            // Relasi dimuat sekali lalu dipakai ulang: policy tabel memanggil
            // ini untuk setiap baris dengan instance user yang sama.
            $unitIds = $this->loadMissing('units')->units->modelKeys();
        } elseif ($this->unit_id) {
            $unitIds = [];
            $unitIds[] = (int) $this->unit_id;
        } else {
            $unitIds = [];
        }

        return collect($unitIds)
            ->map(static fn ($unitId): int => (int) $unitId)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public static function superAdminRoleName(): string
    {
        return (string) config('filament-shield.super_admin.name', 'Super Admin');
    }

    /**
     * Role dengan akses ke tiket semua divisi.
     *
     * @return list<string>
     */
    public static function globalTicketAccessRoleNames(): array
    {
        return [self::superAdminRoleName(), self::MASTER_ADMIN_ROLE];
    }

    /**
     * Role yang namanya dipakai langsung oleh aplikasi, jadi tidak boleh
     * dihapus atau diganti namanya (lihat AppServiceProvider).
     *
     * @return list<string>
     */
    public static function systemRoleNames(): array
    {
        return [
            self::superAdminRoleName(),
            self::MASTER_ADMIN_ROLE,
            self::ADMIN_UNIT_ROLE,
            self::STAFF_UNIT_ROLE,
            self::DEFAULT_ROLE,
        ];
    }

    /**
     * Pengganti fitur panel_user Shield, yang hanya berjalan di request web
     * dan mencabut role saat akun dihapus. Akun yang sudah punya role lain
     * tetap mendapat role ini, sama seperti sebelumnya.
     */
    public function assignDefaultRole(): void
    {
        $tables = config('permission.table_names');

        if (! SchemaPresence::has($tables['roles']) || ! SchemaPresence::has($tables['model_has_roles'])) {
            return;
        }

        $role = Role::query()
            ->where('name', self::DEFAULT_ROLE)
            ->where('guard_name', 'web')
            ->first();

        if ($role !== null) {
            $this->assignRole($role);
        }
    }

    public function hasGlobalTicketAccess(): bool
    {
        return $this->hasAnyRole(self::globalTicketAccessRoleNames());
    }

    /**
     * Setiap anggota divisi adalah penindak tiket yang masuk ke divisinya.
     */
    public function canProcessTickets(): bool
    {
        return $this->hasGlobalTicketAccess()
            || $this->assignedUnitIds() !== [];
    }

    public function canProcessTicketsForUnit(?int $unitId): bool
    {
        if ($this->hasGlobalTicketAccess()) {
            return true;
        }

        return $unitId !== null
            && $this->isAssignedToUnit($unitId);
    }

    public function isAssignedToUnit(?int $unitId): bool
    {
        return $unitId !== null
            && in_array($unitId, $this->assignedUnitIds(), true);
    }

    public function canAdministerUnit(?int $unitId): bool
    {
        if ($this->hasGlobalTicketAccess()) {
            return true;
        }

        return $unitId !== null
            && $this->hasRole('Admin Unit')
            && $this->isAssignedToUnit($unitId);
    }

    public function isActiveTicketProcessorForUnit(?int $unitId): bool
    {
        return $this->is_active
            && $this->canProcessTicketsForUnit($unitId);
    }

    public function scopeAssignedToAnyUnit(Builder $query): Builder
    {
        return SchemaPresence::has('user_entities')
            ? $query->whereHas('units')
            : $query->whereNotNull('users.unit_id');
    }

    public function scopeAssignedToUnit(Builder $query, int $unitId): Builder
    {
        if (SchemaPresence::has('user_entities')) {
            return $query->whereHas(
                'units',
                fn (Builder $units): Builder => $units->whereKey($unitId),
            );
        }

        return $query->where('users.unit_id', $unitId);
    }

    /**
     * Penindak tiket sebuah divisi: semua anggota aktif divisi tersebut,
     * ditambah admin global bila diminta.
     */
    public function scopeTicketProcessorsForUnit(
        Builder $query,
        int $unitId,
        bool $includeGlobal = false,
    ): Builder {
        return $query
            ->where('users.is_active', true)
            ->where(function (Builder $query) use ($unitId, $includeGlobal): void {
                $query->assignedToUnit($unitId);

                if ($includeGlobal) {
                    $query->orWhereHas(
                        'roles',
                        fn (Builder $roles): Builder => $roles->whereIn('name', self::globalTicketAccessRoleNames()),
                    );
                }
            });
    }

    /**
     * Get all of the comments for the User.
     *
     * @return HasMany
     */
    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    /**
     * Get all of the tickets for the User.
     *
     * @return HasMany
     */
    public function tickets()
    {
        return $this->hasMany(Ticket::class, 'owner_id');
    }

    /**
     * Get all of the ticekt responsibility for the User.
     *
     * @return HasMany
     */
    public function ticektResponsibility()
    {
        return $this->hasMany(Ticket::class, 'responsible_id');
    }

    /**
     * Determine who has access.
     *
     * Only active users can access the filament
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return (bool) $this->is_active;
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(self::superAdminRoleName());
    }

    /**
     * "Masuk sebagai" (filament-impersonate) untuk pemegang permission
     * Impersonate:User; Super Admin lolos lewat Gate::before. Tanpa method ini
     * paket mengizinkan siapa pun yang bisa membuka halaman user.
     */
    public function canImpersonate(): bool
    {
        return $this->can('impersonate', self::class);
    }

    /**
     * Akun ini bisa dimasuki pelaku yang sedang login bila:
     * 1. bukan Super Admin (siapa pun yang masuk sebagai Super Admin memegang
     *    semua hak lewat Gate::before);
     * 2. aktif dan tidak terhapus, jadi bisa membuka panel;
     * 3. jangkauan datanya berada di dalam jangkauan pelaku;
     * 4. semua permission-nya juga dimiliki pelaku.
     *
     * Dihitung sekali per request untuk tiap pasangan pelaku dan akun, karena
     * tabel Users memanggilnya untuk setiap baris.
     */
    public function canBeImpersonated(): bool
    {
        $impersonator = Filament::auth()->user();

        return once(fn (): bool => $impersonator instanceof self
            && ! $this->isSuperAdmin()
            && ! $this->trashed()
            && $this->canAccessPanel(Filament::getCurrentOrDefaultPanel())
            && $this->hasReachWithin($impersonator)
            && $this->hasNoPermissionBeyond($impersonator));
    }

    /**
     * Pelaku dengan akses tiket global menjangkau semua akun. Pelaku lain hanya
     * menjangkau akun tanpa akses global yang semua divisinya juga ia tangani
     * dan yang tidak melihat tiket di luar jangkauan pelaku; Admin Unit hanya
     * bisa dimasuki sesama Admin Unit.
     */
    private function hasReachWithin(self $impersonator): bool
    {
        if ($impersonator->hasGlobalTicketAccess()) {
            return true;
        }

        if ($this->hasGlobalTicketAccess()) {
            return false;
        }

        if ($this->hasRole('Admin Unit') && ! $impersonator->hasRole('Admin Unit')) {
            return false;
        }

        $unitIds = $this->assignedUnitIds();

        return $unitIds !== []
            && array_diff($unitIds, $impersonator->assignedUnitIds()) === []
            && ! $this->seesRecordsBeyond($impersonator);
    }

    /**
     * Tiket dan pengajuan eksternal juga terlihat oleh pengirimnya, ke unit
     * mana pun tujuannya. Akun yang mengirim tiket ke unit di luar jangkauan
     * pelaku akan membuka tiket itu (beserta komentar dan lampirannya) bagi
     * pelaku, jadi cakupan visibleTo() kedua akun dibandingkan langsung.
     * Tiket terhapus ikut dihitung karena masih bisa dibuka lewat filter.
     */
    private function seesRecordsBeyond(self $impersonator): bool
    {
        foreach ([Ticket::class, ExternalSubmission::class] as $model) {
            $instance = new $model;

            if (! SchemaPresence::has($instance->getTable())) {
                continue;
            }

            $key = $instance->getQualifiedKeyName();
            $scope = fn (self $user): Builder => $model::query()
                ->withoutGlobalScope(SoftDeletingScope::class)
                ->visibleTo($user);

            if ($scope($this)->whereNotIn($key, $scope($impersonator)->select($key))->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Permission lewat role maupun langsung. Super Admin dilewati karena lolos
     * semua pemeriksaan lewat Gate::before.
     */
    private function hasNoPermissionBeyond(self $impersonator): bool
    {
        if ($impersonator->isSuperAdmin()) {
            return true;
        }

        return $this->getAllPermissions()
            ->pluck('name')
            ->diff($impersonator->getAllPermissions()->pluck('name'))
            ->isEmpty();
    }

    /**
     * Add scope to display users based on their role.
     *
     * If the role is as an admin unit, then display the user based on their unit ID.
     */
    public function scopeByRole(Builder $query): Builder
    {
        $user = auth()->user();

        if ($user?->hasRole('Admin Unit') && ! $user->hasGlobalTicketAccess()) {
            return $query->whereHas(
                'units',
                fn (Builder $units): Builder => $units->whereIn('units.id', $user->assignedUnitIds()),
            );
        }

        return $query;
    }
}
