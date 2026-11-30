<?php

namespace App\Console\Commands;

use App\Models\ExternalSubmission;
use App\Services\Integrations\External\ExternalSubmissionSync;
use App\Support\SchemaPresence;
use Illuminate\Console\Command;

/**
 * Sistem tujuan (mis. Modul OD) tidak mengirim webhook untuk pengajuan
 * pass-through, jadi helpdesk menarik statusnya secara berkala agar daftar
 * pemantauan tetap mutakhir tanpa menyimpan isi pengajuan.
 */
class RefreshExternalSubmissionsCommand extends Command
{
    protected $signature = 'integrations:refresh-submissions {--limit=200 : Jumlah maksimum pengajuan yang dicek per putaran}';

    protected $description = 'Tarik status terbaru pengajuan yang belum selesai dari sistem eksternal';

    public function handle(ExternalSubmissionSync $sync): int
    {
        if (! SchemaPresence::has('external_submissions')) {
            $this->warn('Tabel external_submissions belum ada.');

            return self::SUCCESS;
        }

        $result = $sync->refreshUnfinished(ExternalSubmission::query(), max(1, (int) $this->option('limit')));

        $this->line("Diperbarui: {$result['updated']}, gagal: {$result['failed']}, dilewati: {$result['skipped']}");

        return self::SUCCESS;
    }
}
