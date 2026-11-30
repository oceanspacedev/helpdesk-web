<?php

namespace App\Services\Integrations\External;

use App\Models\ExternalSubmission;
use App\Models\Integration;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tarik status pengajuan pass-through dari sistem tujuan
 * (GET {base}/tickets/{ref}). Isi pengajuan tetap hanya ada di sistem
 * tujuan; helpdesk cukup memperbarui kolom jejak di external_submissions.
 */
class ExternalSubmissionSync
{
    /**
     * Ambil snapshot terbaru satu pengajuan dan perbarui status jejaknya.
     *
     * @return array<string, mixed> TicketSnapshot ternormalisasi
     *
     * @throws ExternalSystemException
     */
    public function pull(ExternalSubmission $submission): array
    {
        $integration = $submission->integration;
        if (! $integration || ! $integration->is_active) {
            throw new ExternalUnavailableException('Integrasi sistem tujuan sedang nonaktif.');
        }

        $snapshot = ExternalSystemClient::for($integration)->ticket($submission->external_ref);
        $submission->applySnapshot($snapshot);

        return $snapshot;
    }

    /**
     * Ambil snapshot satu ref langsung dari sistem tujuan (sumber apa pun,
     * termasuk yang tidak pernah lewat helpdesk). Bila ref itu punya jejak
     * di external_submissions, status jejaknya ikut diperbarui.
     *
     * @return array<string, mixed> TicketSnapshot ternormalisasi
     *
     * @throws ExternalSystemException
     */
    public function pullRef(?Integration $integration, string $ref): array
    {
        if (! $integration || ! $integration->is_active) {
            throw new ExternalUnavailableException('Integrasi sistem tujuan sedang nonaktif.');
        }

        $snapshot = ExternalSystemClient::for($integration)->ticket($ref);

        ExternalSubmission::query()
            ->where('integration_id', $integration->getKey())
            ->where('external_ref', $ref)
            ->get()
            ->each(function (ExternalSubmission $submission) use ($integration, $snapshot): void {
                $submission->setRelation('integration', $integration);
                $submission->applySnapshot($snapshot);
            });

        return $snapshot;
    }

    /**
     * Perbarui pengajuan yang belum selesai, yang paling lama tidak dicek
     * lebih dulu. Integrasi yang sedang tidak tersedia dilewati untuk sisa
     * putaran supaya sistem tujuan tidak dibanjiri permintaan.
     *
     * $budgetSeconds membatasi lama satu putaran (mis. tombol di halaman web)
     * agar permintaan tidak melewati batas waktu proxy saat sistem tujuan lambat.
     *
     * @return array{updated: int, failed: int, skipped: int}
     */
    public function refreshUnfinished(Builder $query, int $limit, ?float $budgetSeconds = null): array
    {
        $result = ['updated' => 0, 'failed' => 0, 'skipped' => 0];
        $downIntegrations = [];
        $startedAt = microtime(true);

        $submissions = $query
            ->unfinished()
            ->whereHas('integration', fn (Builder $integration): Builder => $integration->where('is_active', true))
            ->with('integration')
            ->orderByRaw('external_submissions.status_checked_at IS NULL DESC')
            ->orderBy('external_submissions.status_checked_at')
            ->limit($limit)
            ->get();

        foreach ($submissions as $submission) {
            if (isset($downIntegrations[$submission->integration_id])) {
                // Geser ke belakang antrean juga, supaya integrasi yang mati
                // tidak terus menghabiskan jatah putaran integrasi yang sehat.
                $submission->forceFill(['status_checked_at' => now()])->save();
                $result['skipped']++;

                continue;
            }

            if ($budgetSeconds !== null && microtime(true) - $startedAt >= $budgetSeconds) {
                $result['skipped']++;

                continue;
            }

            try {
                $this->pull($submission);
                $result['updated']++;
            } catch (ExternalSystemException $exception) {
                // Snapshot satu ref yang menyalahi kontrak hanya menggagalkan
                // baris itu, bukan menandai seluruh integrasi tidak tersedia.
                if ($exception instanceof ExternalUnavailableException
                    && ! $exception->getPrevious() instanceof \InvalidArgumentException) {
                    $downIntegrations[$submission->integration_id] = true;
                }

                // Catat waktu percobaan agar baris yang selalu gagal (ref tidak
                // dikenal, snapshot tidak valid) tidak terus memblokir antrean.
                $submission->forceFill(['status_checked_at' => now()])->save();
                $result['failed']++;
            }
        }

        return $result;
    }
}
