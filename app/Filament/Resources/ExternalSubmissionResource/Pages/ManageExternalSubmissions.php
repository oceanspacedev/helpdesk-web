<?php

namespace App\Filament\Resources\ExternalSubmissionResource\Pages;

use App\Filament\Resources\ExternalSubmissionResource;
use App\Models\ExternalSubmission;
use App\Models\Unit;
use App\Models\User;
use App\Services\Integrations\External\ExternalTicketListing;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * Daftar "Tiket {unit}" (sub-menu Tiket), ditarik langsung dari sistem
 * tujuan unit itu. Tanpa ?unit= halaman beralih ke unit pertama yang bisa
 * dilihat pengguna; unit yang tidak boleh dilihat ditolak (403).
 */
class ManageExternalSubmissions extends ManageRecords
{
    protected static string $resource = ExternalSubmissionResource::class;

    #[Url]
    #[Locked]
    public ?int $unit = null;

    private ?Unit $authorizedUnit = null;

    private bool $authorizedUnitLoaded = false;

    private ?string $liveListNotice = null;

    public function mount(): void
    {
        parent::mount();

        if ($this->unit === null) {
            $first = $this->navigationUnits()->first();
            if ($first) {
                $this->redirect(ExternalSubmissionResource::getUrl('index', ['unit' => $first->getKey()]));
            }

            return;
        }

        abort_unless($this->authorizedUnit() !== null, 403);
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getTitle(): string|Htmlable
    {
        return $this->authorizedUnit() ? 'Tiket '.$this->authorizedUnit()->name : 'Tiket Eksternal';
    }

    public function getSubheading(): string|Htmlable|null
    {
        $system = $this->authorizedUnit()?->integration?->name;

        return $system
            ? "Diproses di {$system}. Daftar dan rinciannya ditarik langsung dari sistem tersebut, tidak disimpan di helpdesk."
            : 'Tiket ke unit yang memakai sistem sendiri. Rinciannya ditarik langsung dari sistem tersebut, tidak disimpan di helpdesk.';
    }

    /** @return array<string> */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    /**
     * Sumber data tabel. Unit diperiksa ulang di setiap permintaan, jadi
     * pengguna yang tidak berhak tidak pernah mendapat baris.
     */
    public function liveRecords(?string $search, ?string $status, int $page, int $perPage): LengthAwarePaginator
    {
        $user = auth()->user();
        $unit = $this->authorizedUnit();

        if (! $user instanceof User || ! $unit) {
            return new LengthAwarePaginator([], 0, max(1, $perPage), max(1, $page));
        }

        $result = app(ExternalTicketListing::class)->page($user, $unit, $search, $status, $page, $perPage);
        $this->liveListNotice = $result['notice'];
        $this->rememberRows($user, $unit, $result['records']->items());

        return $result['records'];
    }

    /** Pemberitahuan bila daftar memakai jejak lokal, bukan data langsung. */
    public function liveListNotice(): ?string
    {
        // Deskripsi tabel dirender sebelum baris; muat barisnya lebih dulu
        // (hasilnya di-cache tabel) agar pemberitahuannya sudah diketahui.
        $this->getTableRecords();

        return $this->liveListNotice;
    }

    /**
     * Baris untuk aksi (Detail) dibentuk dari ref saja, tanpa menarik ulang
     * daftar: baris bisa sudah bergeser halaman, atau sistem tujuan mati
     * sesudah daftar tampil. Hak lihat ref tetap diperiksa di sini.
     *
     * @return array<string, mixed>|null
     */
    protected function resolveTableRecord(?string $key): Model|array|null
    {
        $user = auth()->user();
        $unit = $this->authorizedUnit();
        $ref = trim((string) $key);

        if ($ref === '' || mb_strlen($ref) > 100 || ! $user instanceof User || ! $unit) {
            return null;
        }

        $local = ExternalSubmission::query()
            ->where('unit_id', $unit->getKey())
            ->where('external_ref', $ref)
            ->when(! ExternalTicketListing::seesAll($user, $unit), fn ($query) => $query->where('user_id', $user->getKey()))
            ->latest('id')
            ->first();

        if (! $local && ! ExternalTicketListing::seesAll($user, $unit)) {
            return null;
        }

        $shown = cache()->get($this->rowsCacheKey($user, $unit), [])[$ref] ?? [];

        return array_merge(array_filter([
            'ref' => $ref,
            'integration_id' => $local?->integration_id ?? $unit->integration_id,
            'title' => $local?->title,
            'category_name' => $local?->category_name,
            'status_code' => $local?->status_code,
            'status_label' => $local?->status_label,
            'track_url' => $local?->track_url,
            'created_at' => $local?->created_at?->toIso8601String(),
        ], fn (mixed $value): bool => $value !== null), is_array($shown) ? $shown : [], ['ref' => $ref]);
    }

    /**
     * Ingat baris yang baru tampil (per pengguna & unit, sebentar) supaya
     * judul/pemohon di Detail tetap ada tanpa menarik ulang daftar.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function rememberRows(User $user, Unit $unit, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $key = $this->rowsCacheKey($user, $unit);
        $known = array_merge((array) cache()->get($key, []), collect($rows)->keyBy('ref')->all());

        cache()->put($key, array_slice($known, -300, preserve_keys: true), now()->addMinutes(30));
    }

    private function rowsCacheKey(User $user, Unit $unit): string
    {
        return "external_ticket_rows_{$user->getKey()}_{$unit->getKey()}";
    }

    /** Unit dari ?unit= bila termasuk sub-menu "Tiket {unit}" pengguna. */
    public function authorizedUnit(): ?Unit
    {
        if (! $this->authorizedUnitLoaded) {
            $this->authorizedUnitLoaded = true;
            $this->authorizedUnit = null;

            if ($this->unit !== null && $this->navigationUnits()->contains(fn (Unit $unit): bool => (int) $unit->getKey() === (int) $this->unit)) {
                $this->authorizedUnit = Unit::withTrashed()->with('integration')->find($this->unit);
            }
        }

        return $this->authorizedUnit;
    }

    /**
     * @return Collection<int, Unit>
     */
    private function navigationUnits(): Collection
    {
        $user = auth()->user();

        return $user instanceof User ? ExternalSubmission::navigationUnitsFor($user) : collect();
    }
}
