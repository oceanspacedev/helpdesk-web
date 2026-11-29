<?php

namespace App\Filament\Resources\ExternalSubmissionResource\Pages;

use App\Filament\Resources\ExternalSubmissionResource;
use App\Models\Unit;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

/**
 * Daftar "Tiket {unit}" (sub-menu Tiket). Tanpa ?unit= daftar berisi tiket
 * semua unit berintegrasi yang bisa dilihat pengguna.
 */
class ManageExternalSubmissions extends ManageRecords
{
    protected static string $resource = ExternalSubmissionResource::class;

    #[Url]
    public ?int $unit = null;

    private ?Unit $selectedUnit = null;

    private bool $selectedUnitLoaded = false;

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getTitle(): string|Htmlable
    {
        return $this->selectedUnit() ? 'Tiket '.$this->selectedUnit()->name : 'Tiket Eksternal';
    }

    public function getSubheading(): string|Htmlable|null
    {
        $system = $this->selectedUnit()?->integration?->name;

        return $system
            ? "Diproses di {$system}. Rinciannya ditarik langsung dari sistem tersebut, tidak disimpan di helpdesk."
            : 'Tiket ke unit yang memakai sistem sendiri. Rinciannya ditarik langsung dari sistem tersebut, tidak disimpan di helpdesk.';
    }

    /** @return array<string> */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function modifyQueryWithActiveTab(Builder $query, bool $isResolvingRecord = false): Builder
    {
        $query = parent::modifyQueryWithActiveTab($query, $isResolvingRecord);

        return $this->unit ? $query->where('external_submissions.unit_id', $this->unit) : $query;
    }

    private function selectedUnit(): ?Unit
    {
        if (! $this->selectedUnitLoaded) {
            $this->selectedUnit = $this->unit ? Unit::withTrashed()->with('integration')->find($this->unit) : null;
            $this->selectedUnitLoaded = true;
        }

        return $this->selectedUnit;
    }
}
