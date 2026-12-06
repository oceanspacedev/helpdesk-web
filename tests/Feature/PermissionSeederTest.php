<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PermissionSeederTest extends TestCase
{
    public function test_seeder_generates_shield_permissions_when_the_command_is_registered(): void
    {
        Artisan::shouldReceive('all')->once()->andReturn(['shield:generate' => true]);
        Artisan::shouldReceive('call')
            ->once()
            ->with('shield:generate', Mockery::on(fn (array $options): bool => $options['--ignore-existing-policies'] === true))
            ->andReturn(0);

        (new PermissionSeeder)->run();
    }

    public function test_seeder_fails_when_shield_is_missing(): void
    {
        Artisan::shouldReceive('all')->once()->andReturn([]);
        Artisan::shouldReceive('call')->never();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('shield:generate tidak tersedia');

        (new PermissionSeeder)->run();
    }

    public function test_seeder_fails_when_generation_returns_an_error_code(): void
    {
        Artisan::shouldReceive('all')->once()->andReturn(['shield:generate' => true]);
        Artisan::shouldReceive('call')->once()->andReturn(1);
        Artisan::shouldReceive('output')->once()->andReturn('Generation skipped');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exit code 1: Generation skipped');

        (new PermissionSeeder)->run();
    }

    public function test_seeder_lets_a_generation_error_through(): void
    {
        Artisan::shouldReceive('all')->once()->andReturn(['shield:generate' => true]);
        Artisan::shouldReceive('call')->once()->andThrow(new RuntimeException('database hilang'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('database hilang');

        (new PermissionSeeder)->run();
    }
}
