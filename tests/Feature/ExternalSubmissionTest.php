<?php

namespace Tests\Feature;

use App\Filament\Resources\ExternalSubmissionResource;
use App\Filament\Resources\ExternalSubmissionResource\Pages\ManageExternalSubmissions;
use App\Filament\Resources\TicketResource;
use App\Models\ExternalSubmission;
use App\Models\Integration;
use App\Models\ProblemCategory;
use App\Models\Ticket;
use App\Models\Unit;
use App\Models\User;
use App\Services\Integrations\External\ExternalTicketService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesHelpdeskIntegrationSchema;
use Tests\TestCase;

/**
 * Menu "Tiket {unit}": jejak pengajuan pass-through (kode referensi + tautan
 * lacak) tanpa menyimpan isi tiketnya di helpdesk.
 */
class ExternalSubmissionTest extends TestCase
{
    use CreatesHelpdeskIntegrationSchema;

    private const BASE = 'https://od.test/api/helpdesk/v1';

    private Integration $integration;

    private ProblemCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestSchema();
        Cache::flush();
        Http::preventStrayRequests();

        $this->integration = Integration::query()->create(['name' => 'Modul OD', 'base_url' => self::BASE, 'token' => 't', 'webhook_secret' => 's', 'is_active' => true, 'timeout_seconds' => 10]);
        $unit = Unit::query()->create(['name' => 'BUSDEV', 'integration_id' => $this->integration->id]);
        $this->category = ProblemCategory::query()->create(['unit_id' => $unit->id, 'name' => 'Instruksi Kerja', 'external_key' => 'IK']);
        foreach (['Super Admin', 'User'] as $role) {
            Role::create(['name' => $role, 'guard_name' => 'web']);
        }
    }

    public function test_a_forwarded_submission_leaves_only_a_reference_and_track_link(): void
    {
        $reporter = $this->user('rina@example.test', 'User');
        Http::fake([self::BASE.'/tickets' => Http::response(['data' => $this->snapshot('IK-1', 'open', 'Pengajuan diterima')], 201)]);

        $service = app(ExternalTicketService::class);
        $service->submit($this->category, $reporter, 'IK Penerimaan Barang', ['a' => 'b'], [], 'idem-1');
        // Kirim ulang idempoten tidak menggandakan jejak.
        $service->submit($this->category, $reporter, 'IK Penerimaan Barang', ['a' => 'b'], [], 'idem-1');

        $submission = ExternalSubmission::query()->sole();
        $this->assertSame('IK-1', $submission->external_ref);
        $this->assertSame('IK Penerimaan Barang', $submission->title);
        $this->assertSame('Instruksi Kerja', $submission->category_name);
        $this->assertSame($reporter->id, $submission->user_id);
        $this->assertSame('open', $submission->status_code);
        $this->assertSame('https://od.test/lacak?kode=IK-1', $submission->track_url);
        $this->assertSame(0, Ticket::query()->withTrashed()->count(), 'Isi pengajuan tetap tidak disimpan sebagai tiket.');
    }

    public function test_recording_never_breaks_the_submission(): void
    {
        Schema::drop('external_submissions');
        Http::fake([self::BASE.'/tickets' => Http::response(['data' => $this->snapshot('IK-2', 'open', 'Pengajuan diterima')], 201)]);

        $result = app(ExternalTicketService::class)->submit($this->category, $this->user('a@example.test', 'User'), 'IK', ['a' => 'b'], [], 'idem-2');

        $this->assertSame('IK-2', $result['ref'], 'Deploy sebelum migrasi: pengajuan tetap berhasil.');
    }

    public function test_reporters_see_their_own_submissions_and_admins_see_all(): void
    {
        $rina = $this->user('rina@example.test', 'User');
        $budi = $this->user('budi@example.test', 'User');
        $admin = $this->user('admin@example.test', 'Super Admin');
        $mine = $this->submission($rina, 'IK-RINA');
        $theirs = $this->submission($budi, 'IK-BUDI');

        $this->actingAs($rina);
        $this->assertTrue(ExternalSubmissionResource::canViewAny());
        $this->assertFalse(ExternalSubmissionResource::canCreate());
        $this->assertFalse(ExternalSubmissionResource::canDelete($mine));
        Livewire::test(ManageExternalSubmissions::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs])
            ->assertTableActionHasUrl('track', 'https://od.test/lacak?kode=IK-RINA', $mine);

        $this->actingAs($admin);
        Livewire::test(ManageExternalSubmissions::class)->assertCanSeeTableRecords([$mine, $theirs]);
    }

    public function test_status_can_be_refreshed_from_the_external_system(): void
    {
        $rina = $this->user('rina@example.test', 'User');
        $submission = $this->submission($rina, 'IK-3');
        $this->actingAs($rina);

        Http::fake([self::BASE.'/tickets/IK-3' => Http::response(['data' => $this->snapshot('IK-3', 'in_progress', 'Drafting')])]);
        Livewire::test(ManageExternalSubmissions::class)
            ->callAction(TestAction::make('refreshStatus')->table($submission))
            ->assertNotified('Status: Drafting');

        $this->assertSame('in_progress', $submission->fresh()->status_code);
        $this->assertSame('Drafting', $submission->fresh()->status_label);

        // Sistem tujuan mati: status lama dipertahankan.
        $down = $this->submission($rina, 'IK-4');
        Http::fake([self::BASE.'/tickets/IK-4' => Http::response([], 503)]);
        Livewire::test(ManageExternalSubmissions::class)
            ->callAction(TestAction::make('refreshStatus')->table($down))
            ->assertNotified('Status belum bisa diperbarui');
        $this->assertSame('open', $down->fresh()->status_code);
    }

    public function test_destination_unit_members_monitor_every_submission_to_their_unit(): void
    {
        $rina = $this->user('rina@example.test', 'User');
        $budi = $this->user('budi@example.test', 'User');
        $busdev = $this->user('od@example.test', 'User', $this->category->unit_id);
        $itUnit = Unit::query()->create(['name' => 'IT']);
        $itStaff = $this->user('it@example.test', 'User', $itUnit->id);
        $toBusdev = [$this->submission($rina, 'IK-RINA'), $this->submission($budi, 'IK-BUDI')];

        $this->actingAs($busdev);
        $this->assertSame(['Tiket BUSDEV'], $this->navLabels());
        Livewire::test(ManageExternalSubmissions::class)
            ->assertCanSeeTableRecords($toBusdev)
            ->assertTableColumnVisible('user.name');

        // Anggota unit lain (tanpa integrasi) tidak ikut memantau.
        $this->actingAs($itStaff);
        $this->assertSame([], $this->navLabels(), 'Tidak ada sub-menu bila tidak punya tiket eksternal.');
        Livewire::test(ManageExternalSubmissions::class)->assertCanNotSeeTableRecords($toBusdev);

        $this->actingAs($rina);
        $this->assertSame(['Tiket BUSDEV'], $this->navLabels(), 'Pelapor melihat unit tujuan tiketnya.');
        Livewire::test(ManageExternalSubmissions::class)
            ->assertCanSeeTableRecords([$toBusdev[0]])
            ->assertCanNotSeeTableRecords([$toBusdev[1]])
            ->assertTableColumnHidden('user.name');
    }

    public function test_detail_is_pulled_live_from_the_external_system_without_storing_it(): void
    {
        $busdev = $this->user('od@example.test', 'User', $this->category->unit_id);
        $submission = $this->submission($this->user('rina@example.test', 'User'), 'IK-5');
        $this->actingAs($busdev);

        Http::fake([self::BASE.'/tickets/IK-5' => Http::sequence()->push(['data' => array_merge($this->snapshot('IK-5', 'in_progress', 'Drafting'), [
            'items' => [['title' => 'IK Penerimaan Barang', 'status' => ['code' => 'in_progress', 'label' => 'Drafting'], 'pic' => 'Sari OD']],
            'timeline' => [['at' => '2026-11-25T10:00:00+07:00', 'label' => 'Pengajuan diterima', 'note' => null]],
            'comments' => [['id' => '1', 'author' => 'Tim OD', 'body' => 'Draf dikirim besok', 'at' => '2026-11-25T11:00:00+07:00']],
            'files' => [['name' => 'IK-Final.pdf', 'url' => 'https://od.test/files/1'], ['name' => 'evil', 'url' => 'javascript:alert(1)']],
        ])])->whenEmpty(Http::response([], 503))]);

        Livewire::test(ManageExternalSubmissions::class)
            ->mountAction(TestAction::make('detail')->table($submission))
            ->assertMountedActionModalSee(['IK Penerimaan Barang', 'PIC: Sari OD', 'Draf dikirim besok', 'https://od.test/files/1', 'IK-Final.pdf'])
            ->assertMountedActionModalDontSee('javascript:alert(1)');

        $this->assertSame('in_progress', $submission->fresh()->status_code, 'Status jejak ikut diperbarui.');
        $this->assertSame(0, Ticket::query()->withTrashed()->count(), 'Isi pengajuan tidak disimpan sebagai tiket.');

        // Sistem tujuan mati: modal tetap terbuka dengan status terakhir.
        Livewire::test(ManageExternalSubmissions::class)
            ->mountAction(TestAction::make('detail')->table($submission))
            ->assertMountedActionModalSee(['Detail belum bisa dimuat', 'Drafting']);
    }

    public function test_unfinished_submissions_are_refreshed_on_schedule_and_on_demand(): void
    {
        $rina = $this->user('rina@example.test', 'User');
        $open = $this->submission($rina, 'IK-6');
        $done = $this->submission($rina, 'IK-7');
        $done->forceFill(['status_code' => 'done', 'status_label' => 'Selesai'])->save();

        Http::fake([
            self::BASE.'/tickets/IK-6' => Http::response(['data' => $this->snapshot('IK-6', 'done', 'Selesai')]),
            self::BASE.'/tickets/IK-9' => Http::response(['data' => $this->snapshot('IK-9', 'in_progress', 'Drafting')]),
            self::BASE.'/tickets/*' => Http::response([], 500),
        ]);

        $this->artisan('integrations:refresh-submissions')->assertSuccessful();

        $this->assertSame('done', $open->fresh()->status_code);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/tickets/IK-7'));

        // Tombol "Perbarui status" hanya menarik pengajuan yang terlihat.
        $other = $this->submission($this->user('budi@example.test', 'User'), 'IK-8');
        $mine = $this->submission($rina, 'IK-9');
        $this->actingAs($rina);
        Livewire::test(ManageExternalSubmissions::class)
            ->callAction(TestAction::make('refreshAll')->table())
            ->assertNotified('1 status pengajuan diperbarui');

        $this->assertSame('in_progress', $mine->fresh()->status_code);
        $this->assertSame('open', $other->fresh()->status_code);
    }

    public function test_an_unreachable_system_is_not_hammered_during_a_refresh_round(): void
    {
        $rina = $this->user('rina@example.test', 'User');
        foreach (['IK-10', 'IK-11', 'IK-12'] as $ref) {
            $this->submission($rina, $ref)->forceFill(['status_checked_at' => null])->save();
        }
        Http::fake([self::BASE.'/tickets/*' => Http::response([], 503)]);

        $this->artisan('integrations:refresh-submissions')
            ->expectsOutput('Diperbarui: 0, gagal: 1, dilewati: 2')
            ->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertSame(0, ExternalSubmission::query()->whereNull('status_checked_at')->count(), 'Baris yang dilewati digeser ke belakang antrean.');
    }

    public function test_one_malformed_snapshot_does_not_block_the_rest_of_the_integration(): void
    {
        $rina = $this->user('rina@example.test', 'User');
        $bad = $this->submission($rina, 'IK-13');
        $good = $this->submission($rina, 'IK-14');
        $bad->forceFill(['status_checked_at' => now()->subHour()])->save();
        Http::fake([
            self::BASE.'/tickets/IK-13' => Http::response(['data' => $this->snapshot('IK-13', 'on_hold', 'Ditunda')]),
            self::BASE.'/tickets/IK-14' => Http::response(['data' => $this->snapshot('IK-14', 'done', 'Selesai')]),
        ]);

        $this->artisan('integrations:refresh-submissions')
            ->expectsOutput('Diperbarui: 1, gagal: 1, dilewati: 0')
            ->assertSuccessful();

        $this->assertSame('done', $good->fresh()->status_code);
        $this->assertSame('open', $bad->fresh()->status_code);
    }

    public function test_each_integrated_unit_is_a_sub_menu_of_tiket_scoped_to_that_unit(): void
    {
        $legal = Unit::query()->create(['name' => 'LEGAL', 'integration_id' => $this->integration->id]);
        $legalCategory = ProblemCategory::query()->create(['unit_id' => $legal->id, 'name' => 'Kontrak', 'external_key' => 'KT']);
        $admin = $this->user('admin@example.test', 'Super Admin');
        $rina = $this->user('rina@example.test', 'User');
        $toBusdev = $this->submission($rina, 'IK-20');
        $toLegal = $this->submission($rina, 'KT-1');
        $toLegal->forceFill(['unit_id' => $legalCategory->unit_id])->save();

        $this->actingAs($admin);
        $items = ExternalSubmissionResource::getNavigationItems();
        $this->assertSame(['Tiket BUSDEV', 'Tiket LEGAL'], array_map(fn ($item) => $item->getLabel(), $items));
        $this->assertSame(TicketResource::getNavigationLabel(), $items[0]->getParentItem());
        $this->assertStringContainsString('/admin/tiket-eksternal?unit='.$this->category->unit_id, $items[0]->getUrl());
        $this->assertSame('1', $items[0]->getBadge(), 'Badge = tiket yang belum selesai.');

        Livewire::withQueryParams(['unit' => $legal->id])
            ->test(ManageExternalSubmissions::class)
            ->assertSee('Tiket LEGAL')
            ->assertCanSeeTableRecords([$toLegal])
            ->assertCanNotSeeTableRecords([$toBusdev]);

        // Status aktif menu dievaluasi saat sidebar dirender.
        $this->assertFalse($items[0]->isActive());
        $this->assertFalse($items[1]->isActive());

        $this->get('/admin/pengajuan-saya')->assertRedirect('/admin/tiket-eksternal');
    }

    /**
     * @return list<string>
     */
    private function navLabels(): array
    {
        return array_map(fn ($item): string => $item->getLabel(), ExternalSubmissionResource::getNavigationItems());
    }

    private function submission(User $user, string $ref): ExternalSubmission
    {
        return ExternalSubmission::query()->create([
            'integration_id' => $this->integration->id,
            'user_id' => $user->id,
            'unit_id' => $this->category->unit_id,
            'category_name' => 'Instruksi Kerja',
            'external_ref' => $ref,
            'title' => 'IK '.$ref,
            'status_code' => 'open',
            'status_label' => 'Pengajuan diterima',
            'track_url' => 'https://od.test/lacak?kode='.$ref,
            'status_checked_at' => now(),
        ]);
    }

    private function user(string $email, string $role, ?int $unitId = null): User
    {
        $user = User::query()->create(['name' => ucfirst(strtok($email, '@')), 'email' => $email, 'phone' => '0812'.random_int(10000000, 99999999), 'is_active' => true, 'unit_id' => $unitId]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(string $ref, string $code, string $label): array
    {
        return [
            'ref' => $ref,
            'track_url' => 'https://od.test/lacak?kode='.$ref,
            'status' => ['code' => $code, 'label' => $label],
            'summary' => [],
            'items' => [],
            'timeline' => [],
            'comments' => [],
            'files' => [],
            'updated_at' => '2026-11-26T10:00:00+07:00',
        ];
    }
}
