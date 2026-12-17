<?php

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Models\User;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;

class RolesRelationManager extends RelationManager
{
    protected static string $relationship = 'roles';

    protected static ?string $title = 'Peran';

    protected static ?string $recordTitleAttribute = 'name';

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name'),
            ])
            ->filters([
            ])
            ->headerActions([
                Actions\AttachAction::make()
                    ->visible(fn (): bool => self::canManageRoles()),
            ])
            ->recordActions([
                Actions\DetachAction::make()
                    ->visible(fn (): bool => self::canManageRoles()),
            ])
            ->toolbarActions([
                Actions\DetachBulkAction::make()
                    ->visible(fn (): bool => self::canManageRoles()),
            ]);
    }

    /**
     * Peran hanya diatur Super Admin. Siapa pun yang bisa menambah peran bisa
     * menjadikan dirinya Super Admin, jadi izin ViewAny:Role saja tidak cukup.
     */
    private static function canManageRoles(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isSuperAdmin();
    }
}
