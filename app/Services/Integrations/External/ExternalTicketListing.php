<?php

namespace App\Services\Integrations\External;

use App\Models\ExternalSubmission;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Daftar "Tiket {unit}": ditarik langsung dari sistem tujuan
 * (GET {base}/tickets, kontrak §3.5) tanpa disimpan di helpdesk.
 *
 * Admin global dan anggota unit itu melihat semua tiket integrasinya;
 * pengguna lain hanya ref dari jejak pengajuannya sendiri. Bila integrasi
 * nonaktif, sistem tujuan belum mendukung daftar, atau sedang tidak
 * tersedia, daftar memakai jejak external_submissions dengan pemberitahuan.
 */
class ExternalTicketListing
{
    /** Lama cache jumlah tiket terbuka untuk badge sidebar (detik). */
    public const BADGE_TTL_SECONDS = 120;

    public const STATUS_OPTIONS = [
        'open' => 'Diterima',
        'in_progress' => 'Diproses',
        'done' => 'Selesai',
        'cancelled' => 'Dibatalkan',
    ];

    /** Selaras dengan ExternalSubmission::scopeVisibleTo / visibilitas Ticket. */
    public static function seesAll(User $user, Unit $unit): bool
    {
        return $user->hasGlobalTicketAccess()
            || ($user->canProcessTickets() && in_array((int) $unit->getKey(), array_map('intval', $user->assignedUnitIds()), true));
    }

    /**
     * @return array{records: LengthAwarePaginator, notice: ?string, live: bool}
     */
    public function page(User $user, Unit $unit, ?string $search, ?string $status, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = min(ExternalSystemClient::MAX_LIST_PER_PAGE, max(1, $perPage));
        $status = array_key_exists((string) $status, self::STATUS_OPTIONS) ? $status : null;
        $search = filled($search) ? mb_substr(trim((string) $search), 0, ExternalSystemClient::MAX_LIST_SEARCH_LENGTH) : null;

        $integration = $unit->integration;
        if (! $integration) {
            return $this->fallback($user, $unit, $search, $status, $page, $perPage, 'Unit ini tidak lagi terhubung ke sistem tujuan. Daftar berisi jejak pengajuan yang tercatat di helpdesk.');
        }

        if (! $integration->is_active) {
            return $this->fallback($user, $unit, $search, $status, $page, $perPage, "Integrasi {$integration->name} sedang nonaktif. Daftar berisi jejak pengajuan yang tercatat di helpdesk, bukan data langsung.");
        }

        $refs = null;
        if (! self::seesAll($user, $unit)) {
            $refs = ExternalSubmission::query()
                ->where('user_id', $user->getKey())
                ->where('unit_id', $unit->getKey())
                ->where('integration_id', $integration->getKey())
                ->latest('id')
                ->limit(ExternalSystemClient::MAX_LIST_REFS)
                ->pluck('external_ref')
                ->all();

            // Tidak punya pengajuan ke unit ini: tidak ada yang boleh dilihat,
            // jadi sistem tujuan tidak perlu ditanya.
            if ($refs === []) {
                return ['records' => $this->paginate([], 0, $page, $perPage), 'notice' => null, 'live' => true];
            }
        }

        try {
            $result = ExternalSystemClient::for($integration)->tickets([
                'page' => $page,
                'per_page' => $perPage,
                'q' => $search,
                'status' => $status,
                'refs' => $refs,
            ]);
        } catch (ExternalListUnsupportedException) {
            return $this->fallback($user, $unit, $search, $status, $page, $perPage, "{$integration->name} belum menyediakan daftar tiket. Daftar berisi jejak pengajuan yang dikirim lewat helpdesk saja.");
        } catch (ExternalSystemException) {
            return $this->fallback($user, $unit, $search, $status, $page, $perPage, "{$integration->name} sedang tidak dapat dihubungi. Daftar berisi jejak pengajuan yang tercatat di helpdesk; status bisa belum mutakhir.");
        }

        $records = collect($result['rows'])
            ->when($refs !== null, fn (Collection $rows): Collection => $rows->whereIn('ref', $refs))
            ->map(fn (array $row): array => self::record($row, (int) $integration->getKey()))
            ->all();

        // Pengguna yang hanya melihat ref miliknya tidak boleh melihat baris
        // lain walau sistem tujuan mengabaikan refs[]; total pun dihitung
        // dari baris yang benar-benar boleh ia lihat.
        $total = $refs === null ? $result['meta']['total'] : min($result['meta']['total'], count($refs));

        return ['records' => $this->paginate($records, $total, $page, $perPage), 'notice' => null, 'live' => true];
    }

    /**
     * Badge sub-menu: tiket yang belum selesai. Yang melihat semua tiket
     * memakai meta.counts daftar langsung (di-cache), selain itu (atau bila
     * gagal) jumlah jejak lokal yang belum selesai. Tidak pernah melempar.
     */
    public function openCount(User $user, Unit $unit): int
    {
        try {
            $integration = $unit->integration;
            if ($integration && $integration->is_active && self::seesAll($user, $unit)) {
                $live = cache()->remember(
                    "nav_badge_external_live_{$integration->getKey()}",
                    self::BADGE_TTL_SECONDS,
                    function () use ($integration): array {
                        try {
                            $counts = ExternalSystemClient::for($integration)->tickets(['per_page' => 1])['meta']['counts'];

                            return ['ok' => true, 'count' => $counts['open'] + $counts['in_progress']];
                        } catch (Throwable) {
                            // Kegagalan ikut di-cache agar sidebar tidak
                            // menunggu sistem tujuan yang mati di setiap halaman.
                            return ['ok' => false, 'count' => 0];
                        }
                    },
                );

                if (($live['ok'] ?? false) === true) {
                    return (int) $live['count'];
                }
            }

            return (int) cache()->remember(
                "nav_badge_external_{$user->getKey()}_{$unit->getKey()}",
                30,
                fn (): int => ExternalSubmission::query()->visibleTo($user)->where('unit_id', $unit->getKey())->unfinished()->count(),
            );
        } catch (Throwable $exception) {
            report($exception);

            return 0;
        }
    }

    /**
     * Baris tabel dari satu baris daftar sistem tujuan (sudah dinormalisasi
     * ExternalSystemClient::tickets()).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function record(array $row, ?int $integrationId): array
    {
        return [
            'ref' => $row['ref'],
            'integration_id' => $integrationId,
            'url' => $row['url'] ?? null,
            'track_url' => $row['track_url'] ?? null,
            'title' => $row['title'] ?? null,
            'category_key' => data_get($row, 'category.key'),
            'category_name' => data_get($row, 'category.name'),
            'reporter_name' => data_get($row, 'reporter.name'),
            'reporter_department' => data_get($row, 'reporter.department'),
            'reporter_business_entity' => data_get($row, 'reporter.business_entity'),
            'priority' => $row['priority'] ?? null,
            'status_code' => data_get($row, 'status.code'),
            'status_label' => data_get($row, 'status.label'),
            'progress' => $row['progress'] ?? null,
            'source' => $row['source'] ?? null,
            'created_at' => $row['created_at'] instanceof CarbonInterface ? $row['created_at']->toIso8601String() : null,
            'updated_at' => $row['updated_at'] instanceof CarbonInterface ? $row['updated_at']->toIso8601String() : null,
        ];
    }

    /**
     * Jejak lokal unit itu (sesuai ExternalSubmission::scopeVisibleTo),
     * dibentuk sama dengan baris daftar langsung.
     *
     * @return array{records: LengthAwarePaginator, notice: ?string, live: bool}
     */
    private function fallback(User $user, Unit $unit, ?string $search, ?string $status, int $page, int $perPage, string $notice): array
    {
        $paginator = ExternalSubmission::query()
            ->visibleTo($user)
            ->with('user')
            ->where('external_submissions.unit_id', $unit->getKey())
            ->when($search !== null, fn (Builder $query): Builder => $query->where(fn (Builder $query): Builder => $query
                ->where('external_ref', 'like', '%'.addcslashes((string) $search, '\\%_').'%')
                ->orWhere('title', 'like', '%'.addcslashes((string) $search, '\\%_').'%')
                ->orWhere('category_name', 'like', '%'.addcslashes((string) $search, '\\%_').'%')))
            ->when($status !== null, fn (Builder $query): Builder => $query->where('status_code', $status))
            ->latest()
            ->latest('id')
            ->paginate($perPage, page: $page);

        $records = $paginator->getCollection()
            ->map(fn (ExternalSubmission $submission): array => [
                'ref' => $submission->external_ref,
                'integration_id' => $submission->integration_id,
                'url' => null,
                'track_url' => $submission->track_url,
                'title' => $submission->title,
                'category_key' => null,
                'category_name' => $submission->category_name,
                'reporter_name' => $submission->user?->name,
                'reporter_department' => null,
                'reporter_business_entity' => null,
                'priority' => null,
                'status_code' => $submission->status_code,
                'status_label' => $submission->status_label,
                'progress' => null,
                'source' => 'helpdesk',
                'created_at' => $submission->created_at?->toIso8601String(),
                'updated_at' => $submission->updated_at?->toIso8601String(),
            ])
            ->keyBy('ref')
            ->all();

        return ['records' => $this->paginate($records, $paginator->total(), $page, $perPage), 'notice' => $notice, 'live' => false];
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $records
     */
    private function paginate(array $records, int $total, int $page, int $perPage): LengthAwarePaginator
    {
        return new LengthAwarePaginator(
            collect($records)->keyBy('ref'),
            total: $total,
            perPage: $perPage,
            currentPage: $page,
        );
    }
}
