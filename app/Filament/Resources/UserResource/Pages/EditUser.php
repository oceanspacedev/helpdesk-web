<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use STS\FilamentImpersonate\Actions\Impersonate;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function afterSave(): void
    {
        $this->record->ensurePrimaryUnitMembership();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make(),
            Impersonate::make()
                ->record($this->getRecord())
                ->requiresConfirmation()
                ->modalHeading(fn (User $record): string => __('filament-impersonate::action.modal_heading', ['name' => filament()->getUserName($record)]))
                ->modalDescription(__('filament-impersonate::action.modal_description'))
                ->modalSubmitActionLabel(__('filament-impersonate::action.modal_submit'))
                ->redirectTo(fn (): string => filament()->getUrl())
                ->backTo(fn (): string => UserResource::getUrl('index'))
                // Panel memakai SPA; pindah akun butuh muat ulang halaman penuh.
                ->withoutSpa(),
            Actions\DeleteAction::make(),
            Actions\ForceDeleteAction::make(),
            Actions\RestoreAction::make(),
        ];
    }
}
