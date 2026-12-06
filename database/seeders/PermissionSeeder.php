<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

class PermissionSeeder extends Seeder
{
    /**
     * Gagal keras bila permission tidak terbuat: RoleSeeder sesudahnya hanya
     * memberi permission yang sudah ada, jadi kegagalan diam-diam di sini
     * menghasilkan role tanpa hak.
     */
    public function run(): void
    {
        if (! array_key_exists('shield:generate', Artisan::all())) {
            throw new RuntimeException('Command shield:generate tidak tersedia. Filament Shield belum terpasang?');
        }

        $exitCode = Artisan::call('shield:generate', [
            '--all' => true,
            '--option' => 'policies_and_permissions',
            '--panel' => 'admin',
            '--ignore-existing-policies' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException("shield:generate gagal dengan exit code {$exitCode}: ".trim(Artisan::output()));
        }
    }
}
