<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ExternalSubmissionResource\Pages;
use App\Models\ExternalSubmission;
use App\Models\Unit;
use App\Models\User;
use App\Services\Integrations\External\ExternalSubmissionDetail;
use App\Services\Integrations\External\ExternalSubmissionSync;
use App\Services\Integrations\External\ExternalSystemException;
use Filament\Actions;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

use function Filament\Support\original_request;

/**
 * Tiket unit yang memakai sistem eksternal (pass-through), mis. permintaan
 * dokumen BUSDEV yang diproses di Modul OD. Helpdesk tidak menyimpan isinya:
 * daftar ini hanya berisi jejak (kode referensi, status terakhir, tautan
 * lacak), dan detailnya ditarik langsung dari sistem tujuan saat dibuka.
 *
 * Tidak punya menu sendiri: setiap unit berintegrasi tampil sebagai
 * sub-menu "Tiket {unit}" di bawah menu Tiket. Pelapor melihat tiketnya
 * sendiri, anggota unit tujuan dan admin global memantau semua tiket ke
 * unitnya. Hanya baca: tidak ada buat/ubah/hapus.
 */
class ExternalSubmissionResource extends Resource
{
    protected static ?string $model = ExternalSubmission::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-top-right-on-square';

    /** Batas tarik status sekali klik agar halaman tidak menunggu terlalu lama. */
    private const REFRESH_LIMIT = 30;

    /** Batas lama tarik status sekali klik (detik), di bawah timeout proxy. */
    private const REFRESH_BUDGET_SECONDS = 20.0;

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
        $count = cache()->remember(
            "nav_badge_external_{$user->getKey()}_{$unit->getKey()}",
            30,
            fn (): int => ExternalSubmission::query()->visibleTo($user)->where('unit_id', $unit->getKey())->unfinished()->count(),
        );

        return $count > 0 ? (string) $count : null;
    }

    /** Pengguna ini memantau tiket orang lain (unit tujuan / admin global). */
    public static function monitors(): bool
    {
        return ExternalSubmission::isMonitor(auth()->user());
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return parent::getEloquentQuery()
            ->with(['integration', 'unit', 'user'])
            ->when($user, fn (Builder $query) => $query->visibleTo($user), fn (Builder $query) => $query->whereRaw('1 = 0'));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('external_ref')
                    ->label('Kode referensi')
                    ->searchable()
                    ->copyable()
                    ->weight('medium'),
                Tables\Columns\TextColumn::make('title')
                    ->label('Judul')
                    ->searchable()
                    ->limit(60)
                    ->description(fn (ExternalSubmission $record): ?string => $record->category_name),
                Tables\Columns\TextColumn::make('unit.name')
                    ->label('Unit tujuan')
                    ->description(fn (ExternalSubmission $record): ?string => $record->integration?->name),
                Tables\Columns\TextColumn::make('user.name')
                    ->label('Pelapor')
                    ->searchable()
                    ->visible(fn (): bool => static::monitors())
                    ->toggleable(),
                Tables\Columns\TextColumn::make('status_label')
                    ->label('Status terakhir')
                    ->badge()
                    ->color(fn (ExternalSubmission $record): string => match ($record->status_code) {
                        'done' => 'success',
                        'in_progress' => 'info',
                        'cancelled' => 'danger',
                        default => 'gray',
                    })
                    ->description(fn (ExternalSubmission $record): ?string => $record->status_checked_at
                        ? 'Dicek '.$record->status_checked_at->diffForHumans()
                        : null),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Dikirim')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status_code')
                    ->label('Status')
                    ->options([
                        'open' => 'Diterima',
                        'in_progress' => 'Diproses',
                        'done' => 'Selesai',
                        'cancelled' => 'Dibatalkan',
                    ]),
                Tables\Filters\SelectFilter::make('unit_id')
                    ->label('Unit tujuan')
                    ->relationship('unit', 'name', fn (Builder $query): Builder => $query->whereNotNull('integration_id'))
                    ->visible(fn ($livewire): bool => static::monitors() && blank($livewire->unit ?? null)),
            ])
            ->headerActions([
                Actions\Action::make('refreshAll')
                    ->label('Perbarui status')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->action(fn () => static::refreshVisible()),
            ])
            ->emptyStateHeading('Belum ada tiket')
            ->emptyStateDescription('Tiket ke unit yang memakai sistem sendiri muncul di sini beserta tautan lacaknya. Rinciannya ditarik langsung dari sistem tersebut.')
            ->recordAction('detail')
            ->actions([
                Actions\Action::make('detail')
                    ->label('Detail')
                    ->icon('heroicon-o-eye')
                    ->modalHeading(fn (ExternalSubmission $record): string => $record->external_ref.' · '.$record->title)
                    ->modalDescription('Data ditarik langsung dari sistem tujuan; helpdesk tidak menyimpan isinya.')
                    ->modalContent(fn (ExternalSubmission $record) => static::detailView($record))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->slideOver(),
                Actions\Action::make('track')
                    ->label('Lacak progres')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (ExternalSubmission $record): ?string => $record->track_url, shouldOpenInNewTab: true)
                    ->visible(fn (ExternalSubmission $record): bool => filled($record->track_url)),
                Actions\Action::make('refreshStatus')
                    ->label('Perbarui status')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->action(fn (ExternalSubmission $record) => static::refreshStatus($record)),
            ]);
    }

    /** Ambil status terbaru dari sistem tujuan (GET {base}/tickets/{ref}). */
    public static function refreshStatus(ExternalSubmission $submission): void
    {
        try {
            app(ExternalSubmissionSync::class)->pull($submission);
        } catch (ExternalSystemException $exception) {
            Notification::make()->title('Status belum bisa diperbarui')->body($exception->getMessage())->warning()->send();

            return;
        }

        Notification::make()->title('Status: '.$submission->status_label)->success()->send();
    }

    /** Tarik status semua pengajuan yang terlihat dan belum selesai. */
    public static function refreshVisible(): void
    {
        $result = app(ExternalSubmissionSync::class)->refreshUnfinished(static::getEloquentQuery(), self::REFRESH_LIMIT, self::REFRESH_BUDGET_SECONDS);

        $notification = Notification::make()
            ->title($result['updated'] > 0 || $result['failed'] === 0
                ? $result['updated'].' status pengajuan diperbarui'
                : 'Status belum bisa diperbarui');

        if ($result['failed'] + $result['skipped'] > 0) {
            $notification->body(($result['failed'] + $result['skipped']).' pengajuan belum bisa dicek; sistem tujuan mungkin sedang tidak tersedia.')->warning();
        } else {
            $notification->success();
        }

        $notification->send();
    }

    /**
     * Isi modal detail: snapshot ditarik langsung dari sistem tujuan dan
     * hanya ditampilkan, tidak disimpan (kecuali status jejaknya).
     */
    public static function detailView(ExternalSubmission $submission): View
    {
        $snapshot = null;
        $error = null;

        try {
            $snapshot = app(ExternalSubmissionSync::class)->pull($submission);
        } catch (ExternalSystemException $exception) {
            $error = $exception->getMessage();
        }

        return view('filament.external-submissions.detail', [
            'submission' => $submission,
            'snapshot' => $snapshot ? ExternalSubmissionDetail::fromSnapshot($snapshot) : null,
            'error' => $error,
        ]);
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
            'index' => Pages\ManageExternalSubmissions::route('/'),
        ];
    }
}
