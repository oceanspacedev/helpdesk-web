<?php

namespace App\Filament\Resources;

use App\Filament\Resources\UnitResource\Pages;
use App\Models\Integration;
use App\Models\ProblemCategory;
use App\Models\Unit;
use Filament\Actions;
use Filament\Forms;
use Filament\Infolists;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Divisi dikelola dari satu halaman: tambah, lihat, dan ubah dibuka lewat
 * panel geser (slide-over) di atas tabel, tanpa halaman detail terpisah.
 */
class UnitResource extends Resource
{
    protected static ?string $model = Unit::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-briefcase';

    protected static string|\BackedEnum|null $activeNavigationIcon = 'heroicon-s-briefcase';

    protected static string|\UnitEnum|null $navigationGroup = 'Organisasi';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->translateLabel()
                    ->required()
                    ->maxLength(255)
                    ->columnSpan('full'),
                Forms\Components\Select::make('integration_id')
                    ->label('Integrasi')
                    ->options(fn (): array => Integration::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->placeholder('Tanpa integrasi (data tiket di helpdesk)')
                    ->helperText('Bila dipilih, form dan proses tiket divisi ini dimiliki sistem eksternal. Setiap kategori divisi wajib punya kode kategori eksternal.')
                    ->searchable()
                    ->nullable()
                    ->columnSpan('full'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Infolists\Components\TextEntry::make('name')
                    ->translateLabel(),
                Infolists\Components\TextEntry::make('integration.name')
                    ->label('Integrasi')
                    ->placeholder('Tanpa integrasi'),
                Infolists\Components\TextEntry::make('problem_categories')
                    ->label('Kategori tiket')
                    ->state(fn (Unit $record): array => $record->problemCategories()
                        ->with('defaultResponsibles')
                        ->orderBy('name')
                        ->get()
                        ->map(fn (ProblemCategory $category): string => $category->defaultResponsibles->isNotEmpty()
                            ? "{$category->name} · PIC: ".$category->defaultResponsibles->pluck('name')->implode(', ')
                            : $category->name)
                        ->all())
                    ->listWithLineBreaks()
                    ->placeholder('Belum ada kategori'),
                Infolists\Components\TextEntry::make('members')
                    ->label('Anggota')
                    ->state(fn (Unit $record): array => $record->users()
                        ->orderBy('name')
                        ->pluck('name')
                        ->all())
                    ->listWithLineBreaks()
                    ->placeholder('Belum ada anggota'),
                Infolists\Components\TextEntry::make('tickets_total')
                    ->label('Jumlah tiket')
                    ->state(fn (Unit $record): int => $record->tickets()->count()),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->translateLabel()
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('integration.name')
                    ->label('Integrasi')
                    ->placeholder('-')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('problem_categories_count')
                    ->label('Kategori')
                    ->counts('problemCategories')
                    ->sortable(),
                Tables\Columns\TextColumn::make('users_count')
                    ->label('Anggota')
                    ->counts('users')
                    ->sortable(),
                Tables\Columns\TextColumn::make('tickets_count')
                    ->label('Tiket')
                    ->counts('tickets')
                    ->sortable(),
            ])
            ->defaultSort('name')
            ->filters([
                Tables\Filters\TrashedFilter::make(),
            ])
            ->recordActions([
                Actions\ViewAction::make()
                    ->slideOver()
                    ->modalWidth(Width::Medium),
                Actions\EditAction::make()
                    ->slideOver()
                    ->modalWidth(Width::Medium),
                Actions\DeleteAction::make(),
                Actions\RestoreAction::make(),
                Actions\ForceDeleteAction::make(),
            ])
            ->toolbarActions([
                Actions\DeleteBulkAction::make(),
                Actions\ForceDeleteBulkAction::make(),
                Actions\RestoreBulkAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageUnits::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
