<?php

namespace App\Filament\Livewire;

use Jeffgreco13\FilamentBreezy\Livewire\PersonalInfo as BasePersonalInfo;

class PersonalInfo extends BasePersonalInfo
{
    /**
     * Email and phone are identity attributes and need dedicated verification flows.
     * The self-service profile may only update the display name.
     *
     * @var list<string>
     */
    public array $only = ['name'];

    /**
     * Breezy registers its own component as `personal_info`. Livewire 4 rehydrates
     * by that name, so this subclass needs a distinct name or the parent form is used.
     */
    public function getName()
    {
        return 'app.filament.livewire.personal-info';
    }

    protected function getProfileFormComponents(): array
    {
        return [
            $this->getNameComponent(),
        ];
    }
}
