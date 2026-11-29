<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ExternalSubmissionResource\Pages\ManageExternalSubmissions;
use App\Models\ExternalSubmission;
use App\Models\Integration;
use App\Models\Unit;
use App\Models\User;
use App\Services\Integrations\External\ExternalSubmissionDetail;
use App\Services\Integrations\External\ExternalSubmissionSync;
use App\Services\Integrations\External\ExternalSystemClient;
use App\Services\Integrations\External\ExternalSystemException;
use App\Services\Integrations\External\ExternalTicketListing;
use App\Services\Integrations\External\ExternalTicketSnapshot;
use Filament\Actions;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

use function Filament\Support\original_request;

/**
 * Tiket unit yang memakai sistem eksternal (pass-through), mis. permintaan
 * dokumen BUSDEV yang diproses di Modul OD. Helpdesk tidak menyimpan isinya:
 * daftar dan detailnya ditarik langsung dari sistem tujuan
 * (GET {base}/tickets dan GET {base}/tickets/{ref}), termasuk permintaan
 * yang diajukan langsung di sistem itu. Bila sistem tujuan belum mendukung
 * daftar atau sedang tidak tersedia, daftar memakai jejak external_submissions.
 *
 * Tidak punya menu sendiri: setiap unit berintegrasi tampil sebagai
 * sub-menu "Tiket {unit}" di bawah menu Tiket. Admin global dan anggota unit
 * tujuan melihat semua tiket integrasinya, pelapor lain hanya tiketnya
 * sendiri. Hanya baca: tidak ada buat/ubah/hapus.
 */
class ExternalSubmissionResource extends Resource
{
    protected static ?string $model = ExternalSubmission::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-top-right-on-square';

    protected static ?string $modelLabel = 'Tiket eksternal';

    protected static ?string $pluralModelLabel = 'Tiket Eksternal';

    protected static ?string $slug = 'tiket-eksternal';

    /**
     * Satu sub-menu per unit berintegrasi yang tiketnya bisa dilihat
     * pengguna, di bawah menu Tiket: "Tiket BUSDEV", dst.
     *
     * @return array<NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        $user = auth()->user();
        if (! $user) {
            return [];
        }

        $parent = TicketResource::getNavigationLabel();
        $route = static::getNavigationItemActiveRoutePattern();

        return ExternalSubmission::navigationUnitsFor($user)
            ->values()
            ->map(fn (Unit $unit, int $index): NavigationItem => NavigationItem::make('Tiket '.$unit->name)
                ->parentItem($parent)
                ->icon(static::getNavigationIcon())
                ->sort($index)
                ->badge(static::unitBadge($user, $unit))
                ->badgeTooltip('Tiket yang belum selesai di sistem tujuan')
                ->isActiveWhen(fn (): bool => original_request()->routeIs($route)
                    && (int) original_request()->query('unit') === $unit->getKey())
                ->url(static::getUrl('index', ['unit' => $unit->getKey()])))
            ->all();
    }

    private static function unitBadge(User $user, Unit $unit): ?string
    {
        $count = app(ExternalTicketListing::class)->openCount($user, $unit);

        return $count > 0 ? (string) $count : null;
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return parent::getEloquentQuery()
            ->with(['integration', 'unit', 'user'])
            ->when($user, fn (Builder $query) => $query->visibleTo($user), fn (Builder $query) => $query->whereRaw('1 = 0'));
    }

    /**
     * Tabel data kustom: baris ditarik langsung dari sistem tujuan unit yang
     * dipilih (GET {base}/tickets), bukan dari tabel external_submissions.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, int|string $page, int|string $recordsPerPage, ?array $filters, ManageExternalSubmissions $livewire): LengthAwarePaginator => $livewire->liveRecords(
                $search,
                $filters['status']['value'] ?? null,
                (int) $page,
                is_numeric($recordsPerPage) ? (int) $recordsPerPage : ExternalSystemClient::MAX_LIST_PER_PAGE,
            ))
            ->searchable()
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->recordTitle(fn (array $record): string => $record['ref'])
            ->recordUrl(null)
            ->description(fn (ManageExternalSubmissions $livewire): ?string => $livewire->liveListNotice())
            ->columns([
                Tables\Columns\TextColumn::make('ref')
                    ->label('Kode')
                    ->weight('medium')
                    ->color('primary')
                    ->url(fn (array $record): ?string => $record['url'] ?? null, shouldOpenInNewTab: true)
                    ->description(fn (array $record): ?string => static::joinParts([
                        $record['category_key'] ?? $record['category_name'] ?? null,
                        static::formatDate($record['created_at'] ?? null, 'd/m/Y'),
                    ])),
                Tables\Columns\TextColumn::make('reporter_name')
                    ->label('Pemohon')
                    ->placeholder('-')
                    ->description(fn (array $record): ?string => static::joinParts([
                        $record['reporter_department'] ?? null,
                        $record['reporter_business_entity'] ?? null,
                    ])),
                Tables\Columns\TextColumn::make('title')
                    ->label('Proses')
                    ->placeholder('-')
                    ->limit(60)
                    ->wrap(),
                Tables\Columns\TextColumn::make('priority')
                    ->label('Prioritas')
                    ->placeholder('-'),
                Tables\Columns\TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->placeholder('-')
                    ->color(fn (array $record): string => static::statusColor($record['status_code'] ?? null)),
                Tables\Columns\TextColumn::make('progress')
                    ->label('Progres')
                    ->placeholder('-')
                    ->formatStateUsing(fn (mixed $state): string => ((int) $state).'%'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options(ExternalTicketListing::STATUS_OPTIONS),
            ])
            ->emptyStateHeading('Belum ada tiket')
            ->emptyStateDescription('Tiket unit ini ditarik langsung dari sistem yang memprosesnya dan muncul di sini, termasuk yang diajukan langsung di sistem tersebut.')
            ->recordAction('detail')
            ->recordActions([
                Actions\Action::make('detail')
                    ->label('Detail')
                    ->icon('heroicon-o-eye')
                    ->modalHeading(fn (array $record): string => static::joinParts([$record['ref'], $record['title'] ?? null]) ?? $record['ref'])
                    ->modalDescription('Data ditarik langsung dari sistem tujuan; helpdesk tidak menyimpan isinya.')
                    ->modalContent(fn (array $record, ManageExternalSubmissions $livewire): View => static::detailView($record, $livewire->authorizedUnit()))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->slideOver(),
                Actions\Action::make('track')
                    ->label('Lacak progres')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (array $record): ?string => $record['track_url'] ?? null, shouldOpenInNewTab: true)
                    ->visible(fn (array $record): bool => filled($record['track_url'] ?? null)),
            ]);
    }

    public static function statusColor(?string $code): string
    {
        return match ($code) {
            'done' => 'success',
            'in_progress' => 'info',
            'cancelled' => 'danger',
            default => 'gray',
        };
    }

    /**
     * Isi modal detail: snapshot ditarik langsung dari sistem tujuan
     * (GET {base}/tickets/{ref}, sumber apa pun) dan hanya ditampilkan,
     * tidak disimpan. Jejak lokal ref itu, bila ada, ikut diperbarui statusnya.
     *
     * @param  array<string, mixed>  $record  baris tabel
     */
    public static function detailView(array $record, ?Unit $unit): View
    {
        $snapshot = null;
        $error = null;
        $integration = filled($record['integration_id'] ?? null)
            ? Integration::query()->find($record['integration_id'])
            : $unit?->integration;

        try {
            $snapshot = app(ExternalSubmissionSync::class)->pullRef($integration, (string) $record['ref']);
        } catch (ExternalSystemException $exception) {
            $error = $exception->getMessage();
        }

        return view('filament.external-submissions.detail', [
            'record' => $record,
            'createdAt' => static::formatDate($record['created_at'] ?? null, 'd M Y H:i'),
            'unitName' => $unit?->name,
            'integrationName' => $integration?->name,
            'trackUrl' => $snapshot !== null
                ? (ExternalTicketSnapshot::resolveTrackUrl($snapshot['track_url'] ?? null, $integration?->base_url) ?? ($record['track_url'] ?? null))
                : ($record['track_url'] ?? null),
            'snapshot' => $snapshot ? ExternalSubmissionDetail::fromSnapshot($snapshot) : null,
            'error' => $error,
        ]);
    }

    /**
     * @param  array<?string>  $parts
     */
    private static function joinParts(array $parts): ?string
    {
        $parts = array_values(array_filter($parts, fn (?string $part): bool => filled($part)));

        return $parts === [] ? null : implode(' · ', $parts);
    }

    private static function formatDate(?string $value, string $format): ?string
    {
        $time = ExternalTicketSnapshot::parseTime($value);

        return $time?->timezone(config('app.timezone'))->format($format);
    }

    public static function canViewAny(): bool
    {
        return auth()->check();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageExternalSubmissions::route('/'),
        ];
    }
}
