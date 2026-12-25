<?php

namespace App\Services\Integrations;

use App\Models\User;
use App\Services\EmployeeService;
use App\Services\TalentaEmployeeSync;
use App\Support\HelpdeskReporterName;
use App\Support\PhoneNumber;
use App\Support\TalentaEmployee;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class HelpdeskReporterRegistrationService
{
    public function __construct(
        private readonly EmployeeService $employees,
        private readonly ?TalentaEmployeeSync $talenta = null,
    ) {}

    /**
     * Lengkapi pelapor yang belum punya data karyawan dari data Talenta yang
     * nomornya sama, tanpa menunggu helpdesk:sync-employees (yang juga
     * mencocokkan lewat nomor HP). Dipakai form publik agar isian identitas
     * form sistem tujuan (divisi, email, jabatan, badan usaha) terisi
     * otomatis; nilainya tetap hanya di server.
     *
     * Dilewati bila pelapor sudah punya NIK, nomornya cocok dengan lebih dari
     * satu karyawan, atau NIK karyawan itu sudah dipakai akun lain. Kegagalan
     * tidak menghalangi laporan.
     *
     * @return bool true bila profil pelapor dilengkapi
     */
    public function completeFromTalenta(User $user): bool
    {
        if (filled($user->identity) || $user->trashed() || ! $user->is_active) {
            return false;
        }

        $phone = PhoneNumber::canonical($user->phone);
        $employee = $phone === null ? null : $this->unclaimedEmployee($phone, $user);
        if ($employee === null) {
            return false;
        }

        try {
            DB::transaction(fn () => ($this->talenta ?? app(TalentaEmployeeSync::class))->applyProfile($user, $employee));
        } catch (Throwable $exception) {
            report($exception);
            $user->refresh();

            return false;
        }

        return filled($user->identity);
    }

    /**
     * Satu-satunya karyawan Talenta dengan nomor ini, selama NIK-nya belum
     * dipakai akun lain.
     *
     * @return array<string, mixed>|null
     */
    private function unclaimedEmployee(string $phone, ?User $user): ?array
    {
        $matches = $this->employees->findAllByPhone($phone);
        if (count($matches) !== 1 || TalentaEmployee::name($matches[0]) === null) {
            return null;
        }

        $nik = TalentaEmployee::identity($matches[0]);
        if ($nik === null || User::query()->withTrashed()->where('identity', $nik)->whereKeyNot($user?->getKey())->exists()) {
            return null;
        }

        return $matches[0];
    }

    /**
     * Resolve a public-form identity from a submitted phone number without
     * treating the number as proof of ownership. Existing active Helpdesk
     * users are reused and Talenta employees are created from the directory.
     * Any other number, including an older account that still has a temporary
     * name, returns `profile_required` until the reporter's own profile is
     * passed in, so no account is ever created without a real name. A business
     * entity or division that does not exist yet is created with the account.
     *
     * @param  array{name: string, business_entity: string, unit: string}|null  $profile
     * @return array{ok: bool, status: string, message: string, user: ?User, created: bool}
     */
    public function resolveOrCreateFromSubmittedPhone(string $phone, ?array $profile = null): array
    {
        $phone = PhoneNumber::canonical($phone);
        if ($phone === null) {
            return $this->failure('invalid_phone', 'Nomor WhatsApp tidak valid.');
        }

        $lockKey = PhoneNumber::reporterWriteLockKey($phone);
        if ($lockKey === null) {
            return $this->failure('invalid_phone', 'Nomor WhatsApp tidak valid.');
        }

        try {
            return Cache::lock($lockKey, 30)->block(5, function () use ($phone, $profile): array {
                return DB::transaction(function () use ($phone, $profile): array {
                    $users = User::query()
                        ->withTrashed()
                        ->where('phone_normalized', $phone)
                        ->lockForUpdate()
                        ->get();

                    if ($users->count() > 1) {
                        return $this->failure(
                            'helpdesk_ambiguous',
                            'Nomor WhatsApp cocok dengan lebih dari satu akun Helpdesk. Hubungi administrator.',
                        );
                    }

                    $existing = $users->first();
                    if ($existing && ($existing->trashed() || ! $existing->is_active)) {
                        return $this->failure(
                            'helpdesk_inactive',
                            'Nomor WhatsApp terdaftar pada akun Helpdesk yang tidak aktif. Hubungi administrator.',
                        );
                    }
                    if ($existing && ! HelpdeskReporterName::isPlaceholder($existing)) {
                        return $this->success('existing', $existing, false);
                    }

                    $employee = $this->unclaimedEmployee($phone, $existing);
                    if ($employee === null && $profile === null) {
                        return $this->failure('profile_required', 'Lengkapi data diri pelapor untuk melanjutkan.');
                    }

                    $user = $existing ?? new User([
                        'email' => null,
                        'phone' => $phone,
                        'password' => null,
                        'is_active' => true,
                    ]);
                    if ($employee !== null) {
                        // Sisa profilnya dilengkapi completeFromTalenta().
                        $user->name = TalentaEmployee::name($employee);
                    } else {
                        // Divisi asal hanya keterangan pelapor. Keanggotaan divisi
                        // (hak menindak tiket) tetap hanya diberikan admin atau Talenta.
                        $organization = $this->talenta ?? app(TalentaEmployeeSync::class);
                        $user->name = $profile['name'];
                        $user->business_entity_id ??= $organization->businessEntityNamed($profile['business_entity'])->id;
                        $user->unit_id ??= $organization->unitNamed($profile['unit'])->id;
                    }
                    $user->save();

                    return $existing
                        ? $this->success('completed', $user, false)
                        : $this->success('created_phone', $user, true);
                }, 3);
            });
        } catch (LockTimeoutException) {
            return $this->failure(
                'busy',
                'Identitas nomor ini sedang diproses. Coba lagi sebentar lagi.',
            );
        } catch (QueryException $exception) {
            report($exception);

            // The canonical-phone unique index is the final cross-node guard.
            $users = User::query()
                ->withTrashed()
                ->where('phone_normalized', $phone)
                ->get();

            if ($users->count() > 1) {
                return $this->failure(
                    'helpdesk_ambiguous',
                    'Nomor WhatsApp cocok dengan lebih dari satu akun Helpdesk. Hubungi administrator.',
                );
            }

            $existing = $users->first();
            if ($existing && ($existing->trashed() || ! $existing->is_active)) {
                return $this->failure(
                    'helpdesk_inactive',
                    'Nomor WhatsApp terdaftar pada akun Helpdesk yang tidak aktif. Hubungi administrator.',
                );
            }
            if ($existing) {
                return $this->success('existing', $existing, false);
            }

            return $this->failure(
                'conflict',
                'Akun pelapor belum dapat disiapkan karena data nomor berubah atau sudah dipakai.',
            );
        }
    }

    /**
     * Resolve an account only after the caller has proved control of the
     * canonical WhatsApp number. Existing Helpdesk accounts are reused,
     * Talenta employees are provisioned, and unknown numbers are handed back
     * to the explicit name-registration step.
     *
     * @return array{ok: bool, status: string, message: string, user: ?User, created: bool}
     */
    public function resolveForVerifiedPhone(string $phone): array
    {
        $phone = PhoneNumber::canonical($phone);
        if ($phone === null) {
            return $this->failure('invalid_phone', 'Nomor WhatsApp terverifikasi tidak valid.');
        }

        $lockKey = PhoneNumber::reporterWriteLockKey($phone);
        if ($lockKey === null) {
            return $this->failure('invalid_phone', 'Nomor WhatsApp terverifikasi tidak valid.');
        }

        try {
            return Cache::lock($lockKey, 30)->block(5, function () use ($phone): array {
                return DB::transaction(function () use ($phone): array {
                    $users = User::query()
                        ->withTrashed()
                        ->where('phone_normalized', $phone)
                        ->lockForUpdate()
                        ->get();

                    if ($users->count() > 1) {
                        return $this->failure(
                            'helpdesk_ambiguous',
                            'Nomor WhatsApp cocok dengan lebih dari satu akun Helpdesk. Hubungi administrator.',
                        );
                    }

                    $existing = $users->first();
                    if ($existing && ($existing->trashed() || ! $existing->is_active)) {
                        return $this->failure(
                            'helpdesk_inactive',
                            'Nomor WhatsApp terdaftar pada akun Helpdesk yang tidak aktif. Hubungi administrator.',
                        );
                    }
                    if ($existing) {
                        return $this->success('existing', $existing, false);
                    }

                    $employeeMatches = $this->employees->findAllByPhone($phone);
                    if (count($employeeMatches) > 1) {
                        return $this->failure(
                            'talenta_ambiguous',
                            'Nomor WhatsApp cocok dengan lebih dari satu data karyawan Talenta. Hubungi administrator.',
                        );
                    }
                    if ($employeeMatches === []) {
                        return $this->failure(
                            'registration_required',
                            'Nomor sudah terverifikasi. Lengkapi nama pelapor satu kali untuk melanjutkan.',
                        );
                    }

                    try {
                        $user = $this->employees->createUser($employeeMatches[0], null, $phone);
                    } catch (DomainException $exception) {
                        return $this->failure('talenta_invalid', $exception->getMessage());
                    }

                    return $this->success('created_talenta', $user, true);
                }, 3);
            });
        } catch (LockTimeoutException) {
            return $this->failure(
                'busy',
                'Identitas nomor ini sedang diproses. Coba lagi sebentar lagi.',
            );
        } catch (QueryException $exception) {
            report($exception);

            $users = User::query()
                ->withTrashed()
                ->where('phone_normalized', $phone)
                ->get();
            $existing = $users->count() === 1 ? $users->first() : null;
            if ($existing && ! $existing->trashed() && $existing->is_active) {
                return $this->success('existing', $existing, false);
            }

            return $this->failure(
                'conflict',
                'Akun tidak dapat disiapkan karena data nomor berubah atau sudah dipakai. Mulai ulang verifikasi.',
            );
        }
    }

    /**
     * Create a restricted phone-only reporter after the caller has verified
     * control of the canonical WhatsApp number.
     *
     * @return array{ok: bool, status: string, message: string, user: ?User, created: bool}
     */
    public function createPhoneOnlyForVerifiedPhone(string $phone, string $name): array
    {
        $phone = PhoneNumber::canonical($phone);
        if ($phone === null) {
            return $this->failure('invalid_phone', 'Nomor WhatsApp terverifikasi tidak valid.');
        }

        $name = HelpdeskReporterName::normalize($name);
        if ($name === null) {
            return $this->failure('invalid_name', 'Nama lengkap belum valid.');
        }

        $lockKey = PhoneNumber::reporterWriteLockKey($phone);
        if ($lockKey === null) {
            return $this->failure('invalid_phone', 'Nomor WhatsApp terverifikasi tidak valid.');
        }

        try {
            return Cache::lock($lockKey, 30)->block(5, function () use ($phone, $name): array {
                return DB::transaction(function () use ($phone, $name): array {
                    $users = User::query()
                        ->withTrashed()
                        ->where('phone_normalized', $phone)
                        ->lockForUpdate()
                        ->get();

                    if ($users->count() > 1) {
                        return $this->failure(
                            'helpdesk_ambiguous',
                            'Nomor WhatsApp cocok dengan lebih dari satu akun Helpdesk. Hubungi administrator.',
                        );
                    }

                    $existing = $users->first();
                    if ($existing && ($existing->trashed() || ! $existing->is_active)) {
                        return $this->failure(
                            'helpdesk_inactive',
                            'Nomor WhatsApp terdaftar pada akun Helpdesk yang tidak aktif. Hubungi administrator.',
                        );
                    }
                    if ($existing) {
                        return $this->success('existing', $existing, false);
                    }

                    $employeeMatches = $this->employees->findAllByPhone($phone);
                    if (count($employeeMatches) > 1) {
                        return $this->failure(
                            'talenta_ambiguous',
                            'Nomor WhatsApp cocok dengan lebih dari satu data karyawan Talenta. Hubungi administrator.',
                        );
                    }
                    if ($employeeMatches !== []) {
                        return $this->failure(
                            'directory_changed',
                            'Data Talenta ditemukan atau berubah selama pendaftaran. Identitas akan diperiksa ulang.',
                        );
                    }

                    $user = User::query()->create([
                        'name' => $name,
                        'email' => null,
                        'phone' => $phone,
                        'password' => null,
                        'is_active' => true,
                    ]);

                    return $this->success('created_manual', $user, true);
                }, 3);
            });
        } catch (LockTimeoutException) {
            return $this->failure(
                'busy',
                'Pendaftaran nomor ini sedang diproses. Coba kirim nama Anda lagi sebentar lagi.',
            );
        } catch (QueryException $exception) {
            report($exception);

            // The unique canonical-phone index is the final cross-node guard.
            // If another safe flow won the race, reuse only its active account.
            $users = User::query()
                ->withTrashed()
                ->where('phone_normalized', $phone)
                ->get();
            $existing = $users->count() === 1 ? $users->first() : null;
            if ($existing && ! $existing->trashed() && $existing->is_active) {
                return $this->success('existing', $existing, false);
            }

            return $this->failure(
                'conflict',
                'Akun tidak dapat dibuat karena data nomor berubah atau sudah dipakai. Mulai ulang verifikasi.',
            );
        }
    }

    /**
     * @return array{ok: true, status: string, message: string, user: User, created: bool}
     */
    private function success(string $status, User $user, bool $created): array
    {
        return [
            'ok' => true,
            'status' => $status,
            'message' => $created ? 'Akun reporter berhasil dibuat.' : 'Akun reporter sudah tersedia.',
            'user' => $user,
            'created' => $created,
        ];
    }

    /**
     * @return array{ok: false, status: string, message: string, user: null, created: false}
     */
    private function failure(string $status, string $message): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'message' => $message,
            'user' => null,
            'created' => false,
        ];
    }
}
