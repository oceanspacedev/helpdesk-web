<?php

namespace App\Models;

use App\Services\Integrations\External\ExternalTicketSnapshot;
use App\Support\SchemaPresence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Jejak satu pengajuan pass-through ke sistem eksternal: kode referensi,
 * judul, status terakhir, dan tautan lacak. Isi pengajuannya hanya ada di
 * sistem tujuan (kontrak integrasi §5).
 *
 * @property int $id
 * @property int $integration_id
 * @property null|int $user_id
 * @property null|int $unit_id
 * @property null|string $category_name
 * @property string $external_ref
 * @property string $title
 * @property null|string $status_code
 * @property null|string $status_label
 * @property null|string $track_url
 * @property null|Carbon $status_checked_at
 */
class ExternalSubmission extends Model
{
    protected $fillable = [
        'integration_id',
        'user_id',
        'unit_id',
        'category_name',
        'external_ref',
        'title',
        'status_code',
        'status_label',
        'track_url',
        'status_checked_at',
    ];

    protected function casts(): array
    {
        return ['status_checked_at' => 'datetime'];
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class)->withTrashed();
    }

    /** Status akhir: tidak perlu lagi ditarik ulang dari sistem tujuan. */
    public const FINAL_STATUSES = ['done', 'cancelled'];

    /**
     * Sama seperti tiket biasa: pelapor melihat pengajuannya sendiri,
     * anggota unit tujuan (mis. BUSDEV) memantau pengajuan ke unitnya, dan
     * admin global melihat semuanya. Isinya tetap ditarik dari sistem tujuan.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->hasGlobalTicketAccess()) {
            return $query;
        }

        $unitIds = $user->canProcessTickets() ? $user->assignedUnitIds() : [];

        return $query->where(function (Builder $query) use ($user, $unitIds): void {
            $query->where('external_submissions.user_id', $user->getKey());

            if ($unitIds !== []) {
                $query->orWhereIn('external_submissions.unit_id', $unitIds);
            }
        });
    }

    /** Pengajuan yang statusnya masih bisa berubah di sistem tujuan. */
    public function scopeUnfinished(Builder $query): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query
            ->whereNull('external_submissions.status_code')
            ->orWhereNotIn('external_submissions.status_code', self::FINAL_STATUSES));
    }

    /**
     * Pengguna memantau pengajuan unit lain (bukan hanya miliknya sendiri):
     * admin global atau anggota unit yang memakai integrasi.
     */
    public static function isMonitor(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->hasGlobalTicketAccess()) {
            return true;
        }

        $unitIds = $user->canProcessTickets() ? $user->assignedUnitIds() : [];

        // Selaras dengan scopeVisibleTo: unit yang integrasinya dilepas tetap
        // memantau pengajuan lamanya.
        return $unitIds !== []
            && (Unit::query()->whereKey($unitIds)->whereNotNull('integration_id')->exists()
                || self::query()->whereIn('unit_id', $unitIds)->exists());
    }

    /**
     * Unit berintegrasi yang tampil sebagai sub-menu "Tiket {unit}" bagi
     * pengguna: unit yang ia layani (admin global: semua unit berintegrasi),
     * ditambah unit tujuan tiket yang pernah ia kirim.
     *
     * @return Collection<int, Unit>
     */
    public static function navigationUnitsFor(User $user): Collection
    {
        $global = $user->hasGlobalTicketAccess();
        $served = $user->canProcessTickets() ? $user->assignedUnitIds() : [];

        return Unit::query()
            ->where(function (Builder $query) use ($user, $global, $served): void {
                if ($global) {
                    $query->whereNotNull('integration_id')
                        ->orWhereIn('id', self::query()->select('unit_id')->whereNotNull('unit_id'));

                    return;
                }

                $query->whereIn('id', self::query()->select('unit_id')->where('user_id', $user->getKey())->whereNotNull('unit_id'));

                if ($served !== []) {
                    $query->orWhere(fn (Builder $query): Builder => $query
                        ->whereKey($served)
                        ->where(fn (Builder $query): Builder => $query
                            ->whereNotNull('integration_id')
                            ->orWhereIn('id', self::query()->select('unit_id')->whereNotNull('unit_id'))));
                }
            })
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * Simpan ringkasan status dari snapshot yang baru ditarik. Hanya kolom
     * jejak (status + tautan lacak) yang disimpan; isi snapshot tidak.
     *
     * @param  array<string, mixed>  $snapshot  TicketSnapshot ternormalisasi
     */
    public function applySnapshot(array $snapshot): void
    {
        $this->forceFill([
            'status_code' => Str::limit((string) data_get($snapshot, 'status.code'), 32, ''),
            'status_label' => Str::limit((string) data_get($snapshot, 'status.label'), 255, ''),
            'track_url' => ExternalTicketSnapshot::resolveTrackUrl($snapshot['track_url'] ?? null, $this->integration?->base_url) ?? $this->track_url,
            'status_checked_at' => now(),
        ])->save();
    }

    /**
     * Catat (atau perbarui, bila kirim ulang idempoten) hasil kiriman
     * ExternalTicketService::submit(). Tidak pernah menggagalkan pengajuan:
     * pengajuannya sudah diterima sistem tujuan.
     *
     * @param  array{ref: string, title: string, status_code: string, status_label: string, track_url: ?string}  $result
     */
    public static function record(Integration $integration, User $reporter, ProblemCategory $category, array $result): void
    {
        try {
            // Deploy bisa mendahului migrasi; jejak ini pelengkap, bukan syarat.
            if (! SchemaPresence::has('external_submissions')) {
                return;
            }

            self::query()->updateOrCreate(
                ['integration_id' => $integration->getKey(), 'external_ref' => Str::limit($result['ref'], 191, '')],
                [
                    'user_id' => $reporter->getKey(),
                    'unit_id' => $category->unit_id,
                    'category_name' => $category->name,
                    'title' => Str::limit($result['title'], 250, ''),
                    'status_code' => Str::limit($result['status_code'], 32, ''),
                    'status_label' => Str::limit($result['status_label'], 255, ''),
                    'track_url' => $result['track_url'] !== null && strlen($result['track_url']) <= 1000 ? $result['track_url'] : null,
                    'status_checked_at' => now(),
                ],
            );
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
