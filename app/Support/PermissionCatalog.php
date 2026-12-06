<?php

namespace App\Support;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Katalog permission panel admin: daftar yang ditawarkan halaman Roles
 * (resource, halaman, widget, dan custom permission Shield). Dipakai bersama
 * oleh permissions:sync-super-role, permissions:prune-stale, dan
 * foundation:audit supaya ketiganya memakai daftar yang sama.
 */
final class PermissionCatalog
{
    public static function guard(): string
    {
        self::prepare();

        return Utils::getFilamentAuthGuard();
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        self::prepare();

        return array_values(FilamentShield::getEntitiesPermissions() ?? []);
    }

    /**
     * Baris permission guard panel yang namanya tidak ada di katalog
     * (dibandingkan persis, huruf besar-kecil ikut). Guard lain tidak ikut.
     * Hanya membaca.
     *
     * @return Collection<int, Permission>
     */
    public static function stalePermissions(): Collection
    {
        $catalog = array_flip(self::names());

        return app(PermissionRegistrar::class)->getPermissionClass()::query()
            ->where('guard_name', self::guard())
            ->orderBy('name')
            ->get()
            ->reject(fn ($permission): bool => isset($catalog[$permission->name]))
            ->values();
    }

    /**
     * Deploy menjalankan migrate sebelum optimize: config yang di-cache masih
     * milik rilis sebelumnya dan katalognya bisa berbeda. Katalog selalu
     * dibaca dari file config rilis ini.
     */
    private static function prepare(): void
    {
        if (app()->configurationIsCached()) {
            config(['filament-shield' => require config_path('filament-shield.php')]);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }
}
