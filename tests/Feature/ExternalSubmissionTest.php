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
use App\Services\Integrations\External\ExternalListUnsupportedException;
use App\Services\Integrations\External\ExternalSystemClient;
use App\Services\Integrations\External\ExternalTicketService;
use App\Services\Integrations\External\ExternalUnavailableException;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesHelpdeskIntegrationSchema;
use Tests\TestCase;

/**
 * Menu "Tiket {unit}": daftar dan detail tiket ditarik langsung dari sistem
 * tujuan (GET {base}/tickets, GET {base}/tickets/{ref}) tanpa menyimpan
 * isinya di helpdesk; jejak external_submissions hanya untuk visibilitas
 * pelapor dan cadangan saat sistem tujuan tidak tersedia.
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

    public function test_unfinished_submissions_are_refreshed_on_schedule(): void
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

    public function test_unit_members_see_every_live_ticket_including_ones_entered_directly_in_the_external_system(): void
    {
        $rina = $this->user('rina@example.test', 'User');
        $busdev = $this->user('od@example.test', 'User', $this->unitId());
        $this->submission($rina, 'IK-RINA');

        Http::fake([self::BASE.'/tickets?*' => Http::response($this->listResponse([
            $this->listRow('IK-20261127-BXAJ', 'open', 'Pengajuan diterima', [
                'title' => 'Ik Penerimaan Barang',
                'priority' => 'Medium',
                'progress' => 40,
                'reporter' => ['name' => 'RIZAL HAMDI', 'business_entity' => 'PT CVTOP'],
            ]),
            $this->listRow('IK-RINA', 'done', 'Selesai', ['source' => 'helpdesk', 'progress' => 100]),
            $this->listRow('BAD', 'on_hold', 'Ditunda'),
            ['ref' => '', 'status' => ['code' => 'open']],
            'not-a-row',
        ], 2))]);

        $this->actingAs($busdev);
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->assertOk()
            ->assertSee('Tiket BUSDEV')
            ->assertCanSeeTableRecords(['IK-20261127-BXAJ', 'IK-RINA'])
            ->assertCanNotSeeTableRecords(['BAD'])
            ->assertSee(['RIZAL HAMDI', 'Human Capital Management · PT CVTOP', 'Ik Penerimaan Barang', 'Medium', 'Pengajuan diterima', '40%', 'IK · 24/11/2026'])
            ->assertSeeHtml('https://od.test/od-report/permintaan/IK-20261127-BXAJ')
            ->assertTableActionHasUrl('track', 'https://od.test/lacak?kode=IK-RINA', 'IK-RINA')
            ->assertDontSee('isian dikirim lewat helpdesk saja');

        Http::assertSent(function ($request): bool {
            $query = $this->listQuery($request);

            return $this->isListRequest($request)
                && $request->hasHeader('Authorization', 'Bearer t')
                && ($query['page'] ?? null) === '1'
                && ($query['per_page'] ?? null) === '25'
                && ! array_key_exists('refs', $query);
        });
        $this->assertSame(1, ExternalSubmission::query()->count(), 'Baris dari sistem tujuan tidak disalin ke helpdesk.');
        $this->assertSame(0, Ticket::query()->withTrashed()->count());

        // Admin global juga melihat semuanya.
        $this->actingAs($this->user('admin@example.test', 'Super Admin'));
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->assertCanSeeTableRecords(['IK-20261127-BXAJ', 'IK-RINA']);
    }

    public function test_other_reporters_only_see_their_own_refs(): void
    {
        $rina = $this->user('rina@example.test', 'User');
        $budi = $this->user('budi@example.test', 'User');
        $this->submission($rina, 'IK-RINA');
        $this->submission($budi, 'IK-BUDI');

        // Sistem tujuan yang mengabaikan refs[] tetap tidak membocorkan baris lain.
        Http::fake([self::BASE.'/tickets?*' => Http::response($this->listResponse([
            $this->listRow('IK-RINA', 'in_progress', 'Drafting'),
            $this->listRow('IK-BUDI'),
            $this->listRow('IK-WEB'),
        ]))]);

        $this->actingAs($rina);
        $this->assertSame(['Tiket BUSDEV'], $this->navLabels(), 'Pelapor melihat unit tujuan tiketnya.');
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->assertCanSeeTableRecords(['IK-RINA'])
            ->assertCanNotSeeTableRecords(['IK-BUDI', 'IK-WEB'])
            ->assertSee('Drafting');

        Http::assertSent(fn ($request): bool => $this->isListRequest($request)
            && ($this->listQuery($request)['refs'] ?? null) === ['IK-RINA']);
    }

    public function test_a_reporter_without_refs_for_the_current_integration_gets_an_empty_list_without_an_api_call(): void
    {
        $old = Integration::query()->create(['name' => 'Modul lama', 'base_url' => 'https://old.test/api', 'token' => 't', 'webhook_secret' => 's', 'is_active' => true, 'timeout_seconds' => 10]);
        $rina = $this->user('rina@example.test', 'User');
        $this->submission($rina, 'IK-LAMA')->forceFill(['integration_id' => $old->id])->save();
        Http::fake();

        $this->actingAs($rina);
        $this->assertSame(['Tiket BUSDEV'], $this->navLabels());
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->assertOk()
            ->assertCanNotSeeTableRecords(['IK-LAMA'])
            ->assertSee('Belum ada tiket');

        Http::assertNothingSent();
    }

    public function test_search_status_filter_and_page_are_forwarded_to_the_external_system(): void
    {
        $admin = $this->user('admin@example.test', 'Super Admin');
        Http::fake([self::BASE.'/tickets?*' => Http::response($this->listResponse([$this->listRow('SE-1', 'done', 'Selesai')], 60))]);

        $this->actingAs($admin);
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->searchTable('stock opname')
            ->filterTable('status', 'done')
            ->call('gotoPage', 2)
            ->assertCanSeeTableRecords(['SE-1']);

        Http::assertSent(function ($request): bool {
            $query = $this->listQuery($request);

            return $this->isListRequest($request)
                && ($query['q'] ?? null) === 'stock opname'
                && ($query['status'] ?? null) === 'done'
                && ($query['page'] ?? null) === '2';
        });
    }

    public function test_the_list_falls_back_to_local_traces_when_the_external_list_is_unavailable(): void
    {
        $rina = $this->user('rina@example.test', 'User');
        $budi = $this->user('budi@example.test', 'User');
        $busdev = $this->user('od@example.test', 'User', $this->unitId());
        $mine = $this->submission($rina, 'IK-RINA');
        $this->submission($budi, 'IK-BUDI');
        $this->actingAs($busdev);

        // Modul versi lama: belum ada GET tickets.
        $status = 404;
        Http::fake([self::BASE.'/tickets?*' => function () use (&$status) {
            return Http::response($status === 404 ? ['message' => 'Not Found'] : [], $status);
        }]);
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->assertOk()
            ->assertCanSeeTableRecords(['IK-RINA', 'IK-BUDI'])
            ->assertSee('Modul OD belum menyediakan daftar tiket');

        // Sistem tujuan mati.
        $status = 503;
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->assertCanSeeTableRecords(['IK-RINA', 'IK-BUDI'])
            ->assertSee('Modul OD sedang tidak dapat dihubungi')
            ->filterTable('status', 'done')
            ->assertCanNotSeeTableRecords(['IK-RINA']);

        // Cadangan tetap menghormati visibilitas: pelapor hanya jejaknya sendiri.
        $this->actingAs($rina);
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->assertCanSeeTableRecords(['IK-RINA'])
            ->assertCanNotSeeTableRecords(['IK-BUDI'])
            ->assertTableActionHasUrl('track', $mine->track_url, 'IK-RINA');

        // Integrasi nonaktif: tidak menghubungi sistem tujuan sama sekali.
        $this->integration->forceFill(['is_active' => false])->save();
        $sent = count(Http::recorded());
        $this->actingAs($busdev);
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->assertCanSeeTableRecords(['IK-RINA', 'IK-BUDI'])
            ->assertSee('Integrasi Modul OD sedang nonaktif');
        $this->assertCount($sent, Http::recorded());
    }

    public function test_detail_is_pulled_live_by_ref_even_without_a_local_trace(): void
    {
        $busdev = $this->user('od@example.test', 'User', $this->unitId());
        $this->actingAs($busdev);

        Http::fake([
            self::BASE.'/tickets?*' => Http::response($this->listResponse([$this->listRow('IK-WEB', 'in_progress', 'Drafting')])),
            self::BASE.'/tickets/IK-WEB' => Http::response(['data' => array_merge($this->snapshot('IK-WEB', 'in_progress', 'Drafting'), [
                'items' => [['title' => 'IK Penerimaan Barang', 'status' => ['code' => 'in_progress', 'label' => 'Drafting'], 'pic' => 'Sari OD']],
                'comments' => [['id' => '1', 'author' => 'Tim OD', 'body' => 'Draf dikirim besok', 'at' => '2026-11-25T11:00:00+07:00']],
                'files' => [['name' => 'IK-Final.pdf', 'url' => 'https://od.test/files/1'], ['name' => 'evil', 'url' => 'javascript:alert(1)']],
            ])]),
        ]);

        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->mountAction(TestAction::make('detail')->table('IK-WEB'))
            ->assertMountedActionModalSee(['IK-WEB', 'Pemohon IK-WEB', 'PIC: Sari OD', 'Draf dikirim besok', 'https://od.test/files/1', 'IK-Final.pdf', 'Lacak progres'])
            ->assertMountedActionModalDontSee('javascript:alert(1)');

        Http::assertSent(fn ($request): bool => $request->url() === self::BASE.'/tickets/IK-WEB');
        $this->assertSame(0, ExternalSubmission::query()->count(), 'Detail tidak membuat jejak baru.');
        $this->assertSame(0, Ticket::query()->withTrashed()->count());
    }

    public function test_detail_opens_without_refetching_the_list_and_respects_visibility(): void
    {
        $busdev = $this->user('od@example.test', 'User', $this->unitId());
        $rina = $this->user('rina@example.test', 'User');
        Http::fake([
            // Daftar gagal (atau baris sudah bergeser halaman) saat Detail diklik.
            self::BASE.'/tickets?*' => Http::response([], 503),
            self::BASE.'/tickets/IK-MOVED' => Http::response(['data' => $this->snapshot('IK-MOVED', 'in_progress', 'Drafting')]),
        ]);

        $this->actingAs($busdev);
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->mountAction(TestAction::make('detail')->table('IK-MOVED'))
            ->assertMountedActionModalSee(['IK-MOVED', 'Drafting']);

        // Pelapor lain tidak bisa membuka ref yang bukan miliknya.
        $this->submission($rina, 'IK-RINA-OWN');
        $outsider = $this->user('budi@example.test', 'User');
        $this->submission($outsider, 'IK-BUDI-OWN');
        $this->actingAs($rina);
        $page = Livewire::withQueryParams(['unit' => $this->unitId()])->test(ManageExternalSubmissions::class);
        $this->assertNull((fn () => $this->resolveTableRecord('IK-BUDI-OWN'))->call($page->instance()));
        $this->assertSame('IK-RINA-OWN', (fn () => $this->resolveTableRecord('IK-RINA-OWN'))->call($page->instance())['ref']);
    }

    public function test_detail_updates_the_local_trace_and_survives_an_outage(): void
    {
        $busdev = $this->user('od@example.test', 'User', $this->unitId());
        $submission = $this->submission($this->user('rina@example.test', 'User'), 'IK-5');
        $this->actingAs($busdev);

        Http::fake([
            self::BASE.'/tickets?*' => Http::response($this->listResponse([$this->listRow('IK-5', 'in_progress', 'Drafting')])),
            self::BASE.'/tickets/IK-5' => Http::sequence()
                ->push(['data' => $this->snapshot('IK-5', 'in_progress', 'Drafting')])
                ->whenEmpty(Http::response([], 503)),
        ]);

        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->mountAction(TestAction::make('detail')->table('IK-5'))
            ->assertMountedActionModalSee('Drafting');

        $this->assertSame('in_progress', $submission->fresh()->status_code, 'Status jejak ikut diperbarui.');

        // Sistem tujuan mati: modal tetap terbuka dengan status dari daftar.
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->mountAction(TestAction::make('detail')->table('IK-5'))
            ->assertMountedActionModalSee(['Detail belum bisa dimuat', 'Drafting']);
    }

    public function test_the_list_client_normalizes_rows_defensively(): void
    {
        Http::fake([self::BASE.'/tickets?*' => Http::response($this->listResponse([
            $this->listRow('IK-1', 'open', '', [
                'url' => 'javascript:alert(1)',
                'track_url' => 'https://evil.test/lacak',
                'progress' => 150,
                'source' => 'fax',
                'title' => "Judul\u{202E}terbalik",
                'created_at' => 'bukan tanggal',
            ]),
            $this->listRow('IK-1', 'done', 'Duplikat'),
            $this->listRow('IK-2', 'cancelled', 'Dihapus', ['progress' => -5, 'priority' => null]),
            $this->listRow('IK-3', 'on_hold', 'Ditunda'),
        ], 3, ['open' => '2', 'done' => 'x']))]);

        $result = ExternalSystemClient::for($this->integration)->tickets(['per_page' => 500, 'q' => str_repeat('a', 150), 'status' => 'bogus', 'refs' => ['IK-1', '', 'IK-1', ['x']]]);

        $this->assertSame(['IK-1', 'IK-2'], array_column($result['rows'], 'ref'));
        [$first, $second] = $result['rows'];
        $this->assertNull($first['url'], 'Hanya URL http(s).');
        $this->assertNull($first['track_url'], 'track_url harus satu host dengan base_url.');
        $this->assertSame(100, $first['progress']);
        $this->assertSame(0, $second['progress']);
        $this->assertNull($first['source']);
        $this->assertNull($first['created_at']);
        $this->assertSame('open', $first['status']['label'], 'Label kosong diganti kode.');
        $this->assertSame('Judulterbalik', $first['title']);
        $this->assertNull($second['priority']);
        $this->assertSame(['open' => 2, 'in_progress' => 0, 'done' => 0, 'cancelled' => 0], $result['meta']['counts']);
        $this->assertSame(3, $result['meta']['total']);

        Http::assertSent(function ($request): bool {
            $query = $this->listQuery($request);

            return ($query['per_page'] ?? null) === '100'
                && mb_strlen($query['q'] ?? '') === 100
                && ! array_key_exists('status', $query)
                && ($query['refs'] ?? null) === ['IK-1'];
        });
    }

    public function test_an_older_external_system_without_the_list_endpoint_is_reported_as_unsupported(): void
    {
        foreach ([404, 405] as $status) {
            Http::fake([self::BASE.'/tickets?*' => Http::response([], $status)]);

            try {
                ExternalSystemClient::for($this->integration)->tickets();
                $this->fail('Harus melempar ExternalListUnsupportedException.');
            } catch (ExternalListUnsupportedException) {
                $this->addToAssertionCount(1);
            }

            Http::swap(new Factory);
            Http::preventStrayRequests();
        }

        Http::fake([self::BASE.'/tickets?*' => Http::response(['data' => 'x'], 200)]);
        $this->expectException(ExternalUnavailableException::class);
        ExternalSystemClient::for($this->integration)->tickets();
    }

    public function test_units_the_user_may_not_view_are_refused(): void
    {
        $itUnit = Unit::query()->create(['name' => 'IT']);
        $itStaff = $this->user('it@example.test', 'User', $itUnit->id);
        $this->submission($this->user('rina@example.test', 'User'), 'IK-RINA');
        Http::fake();

        $this->actingAs($itStaff);
        $this->assertSame([], $this->navLabels(), 'Tidak ada sub-menu bila tidak punya tiket eksternal.');
        Livewire::withQueryParams(['unit' => $this->unitId()])
            ->test(ManageExternalSubmissions::class)
            ->assertForbidden();
        Livewire::withQueryParams(['unit' => $itUnit->id])
            ->test(ManageExternalSubmissions::class)
            ->assertForbidden();

        // Tanpa ?unit= dan tanpa unit yang bisa dilihat: daftar kosong.
        Livewire::withQueryParams([])->test(ManageExternalSubmissions::class)
            ->assertOk()
            ->assertNoRedirect()
            ->assertSee('Belum ada tiket');

        Http::assertNothingSent();
    }

    public function test_each_integrated_unit_is_a_sub_menu_of_tiket_with_a_live_badge(): void
    {
        $legal = Unit::query()->create(['name' => 'LEGAL', 'integration_id' => $this->integration->id]);
        $admin = $this->user('admin@example.test', 'Super Admin');
        Http::fake([self::BASE.'/tickets?*' => Http::response($this->listResponse([$this->listRow('IK-1')], 8, ['open' => 3, 'in_progress' => 1, 'done' => 4]))]);

        $this->actingAs($admin);
        $items = ExternalSubmissionResource::getNavigationItems();
        $this->assertSame(['Tiket BUSDEV', 'Tiket LEGAL'], array_map(fn ($item) => $item->getLabel(), $items));
        $this->assertSame(TicketResource::getNavigationLabel(), $items[0]->getParentItem());
        $this->assertStringContainsString('/admin/tiket-eksternal?unit='.$this->unitId(), $items[0]->getUrl());
        $this->assertSame('4', $items[0]->getBadge(), 'Badge = open + in_progress dari meta.counts.');
        ExternalSubmissionResource::getNavigationItems();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $this->isListRequest($request) && ($this->listQuery($request)['per_page'] ?? null) === '1');

        // Status aktif menu dievaluasi saat sidebar dirender.
        $this->assertFalse($items[0]->isActive());
        $this->assertFalse($items[1]->isActive());

        // Tanpa ?unit=: langsung ke unit pertama.
        Livewire::withQueryParams([])->test(ManageExternalSubmissions::class)
            ->assertRedirect(ExternalSubmissionResource::getUrl('index', ['unit' => $this->unitId()]));

        Livewire::withQueryParams(['unit' => $legal->id])
            ->test(ManageExternalSubmissions::class)
            ->assertSee('Tiket LEGAL')
            ->assertCanSeeTableRecords(['IK-1']);

        $this->get('/admin/pengajuan-saya')->assertRedirect('/admin/tiket-eksternal');
    }

    public function test_the_badge_falls_back_to_local_unfinished_count_when_the_system_is_down(): void
    {
        $admin = $this->user('admin@example.test', 'Super Admin');
        $rina = $this->user('rina@example.test', 'User');
        $this->submission($rina, 'IK-1');
        $this->submission($rina, 'IK-2')->forceFill(['status_code' => 'done'])->save();
        Http::fake([self::BASE.'/tickets?*' => Http::response([], 503)]);

        $this->actingAs($admin);
        $this->assertSame('1', ExternalSubmissionResource::getNavigationItems()[0]->getBadge());
        ExternalSubmissionResource::getNavigationItems();
        Http::assertSentCount(1);

        // Pelapor biasa memakai jejaknya sendiri tanpa memanggil sistem tujuan.
        Cache::flush();
        $this->actingAs($rina);
        $this->assertSame('1', ExternalSubmissionResource::getNavigationItems()[0]->getBadge());
        Http::assertSentCount(1);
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

    /**
     * Satu baris GET {base}/tickets (kontrak §3.5).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function listRow(string $ref, string $code = 'open', string $label = 'Pengajuan diterima', array $overrides = []): array
    {
        return array_replace_recursive([
            'ref' => $ref,
            'url' => 'https://od.test/od-report/permintaan/'.$ref,
            'track_url' => 'https://od.test/lacak?kode='.$ref,
            'title' => 'Proses '.$ref,
            'category' => ['key' => 'IK', 'name' => 'Instruksi Kerja'],
            'reporter' => ['name' => 'Pemohon '.$ref, 'department' => 'Human Capital Management', 'business_entity' => null],
            'priority' => 'High',
            'status' => ['code' => $code, 'label' => $label],
            'progress' => 0,
            'source' => 'web',
            'created_at' => '2026-11-24T09:00:00+07:00',
            'updated_at' => '2026-11-24T09:00:00+07:00',
        ], $overrides);
    }

    /**
     * @param  list<mixed>  $rows
     * @param  array<string, int>  $counts
     * @return array<string, mixed>
     */
    private function listResponse(array $rows, ?int $total = null, array $counts = []): array
    {
        $total ??= count($rows);

        return [
            'data' => $rows,
            'meta' => [
                'current_page' => 1,
                'per_page' => 25,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / 25)),
                'counts' => array_merge(['open' => 0, 'in_progress' => 0, 'done' => 0, 'cancelled' => 0], $counts),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listQuery(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    private function isListRequest(Request $request): bool
    {
        return $request->method() === 'GET' && str_starts_with($request->url(), self::BASE.'/tickets?');
    }

    private function unitId(): int
    {
        return (int) $this->category->unit_id;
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
