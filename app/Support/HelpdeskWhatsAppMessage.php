<?php

namespace App\Support;

use App\Models\Ticket;
use App\Models\User;
use App\Services\Integrations\External\ExternalTicketSnapshot;

final class HelpdeskWhatsAppMessage
{
    public static function ticketNumber(Ticket $ticket): string
    {
        $year = $ticket->created_at?->format('Y') ?: now()->format('Y');

        return 'HD-'.$year.'-'.str_pad((string) $ticket->id, 5, '0', STR_PAD_LEFT);
    }

    public static function forReporter(Ticket $ticket, ?string $footer = null): string
    {
        $number = self::ticketNumber($ticket);
        $trackUrl = $ticket->isExternal() ? ExternalTicketSnapshot::trackUrl($ticket) : null;
        $meta = $ticket->isExternal() && filled($ticket->external_ref)
            ? 'Referensi: '.$ticket->external_ref
            : null;

        return self::compose(
            'Laporan diterima',
            $number,
            $ticket->title,
            self::destination($ticket),
            body: self::excerpt($ticket),
            meta: $meta,
            url: $trackUrl,
            footer: $footer ?? 'Tim akan menindaklanjuti.',
        );
    }

    public static function forStaff(Ticket $ticket): string
    {
        return self::staffMessage($ticket, 'Laporan baru');
    }

    /**
     * Pesan untuk PIC yang ditunjuk setelah tiket dibuat: diganti manual oleh
     * admin atau jatuh ke PIC default kategori baru. Isinya sama dengan
     * laporan baru agar PIC langsung punya konteks, hanya judulnya berbeda.
     */
    public static function forAssignedStaff(Ticket $ticket): string
    {
        return self::staffMessage(
            $ticket,
            'Laporan ditugaskan',
            footer: 'Anda ditunjuk sebagai PIC laporan ini.',
        );
    }

    private static function staffMessage(Ticket $ticket, string $heading, ?string $footer = null): string
    {
        $ticket->loadMissing(['owner', 'reporterUnit', 'reporterBusinessEntity']);
        $number = self::ticketNumber($ticket);
        $owner = $ticket->owner;
        // Bagian "Dari": nama, jabatan, dan divisi asal pelapor. Badan usaha
        // kontraknya hanya ditulis bila berbeda dari badan usaha yang dilaporkan.
        $sender = implode(' · ', array_filter([
            trim((string) ($owner?->name ?? '')),
            trim((string) ($ticket->reporter_job_title ?? '')),
            trim((string) ($ticket->reporterUnit?->name ?? '')),
            $ticket->reporter_business_entity_id !== $ticket->business_entities_id
                ? trim((string) ($ticket->reporterBusinessEntity?->name ?? ''))
                : '',
        ]));
        $waLink = self::waMe($owner, $number);

        $meta = implode("\n", array_filter([
            $sender !== '' ? '👤 '.$sender : null,
            $waLink !== null ? '💬 '.$waLink : null,
        ], static fn (?string $line): bool => $line !== null && $line !== ''));

        return self::compose(
            $heading,
            $number,
            $ticket->title,
            self::destination($ticket),
            body: self::excerpt($ticket),
            meta: $meta !== '' ? $meta : null,
            url: url('/admin/tickets/'.$ticket->id),
            footer: $footer,
        );
    }

    public static function inProgress(Ticket $ticket): string
    {
        return self::statusUpdate(
            $ticket,
            'Laporan diproses',
            'Tim sedang menangani laporan ini.',
        );
    }

    public static function cancelled(Ticket $ticket): string
    {
        return self::statusUpdate(
            $ticket,
            'Laporan dibatalkan',
            'Laporan ini tidak dilanjutkan.',
        );
    }

    public static function closed(Ticket $ticket): string
    {
        return self::statusUpdate(
            $ticket,
            'Laporan selesai',
            'Laporan ini sudah diselesaikan.',
        );
    }

    public static function statusUpdate(Ticket $ticket, string $heading, string $footer): string
    {
        $trackUrl = $ticket->isExternal() ? ExternalTicketSnapshot::trackUrl($ticket) : null;
        $meta = $ticket->isExternal() && filled($ticket->external_ref)
            ? 'Referensi: '.$ticket->external_ref
            : null;

        return self::compose(
            $heading,
            self::ticketNumber($ticket),
            $ticket->title,
            self::destination($ticket),
            meta: $meta,
            url: $trackUrl,
            footer: $footer,
        );
    }

    public static function comment(Ticket $ticket, string $comment): string
    {
        $body = trim(html_entity_decode(strip_tags($comment), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $trackUrl = $ticket->isExternal() ? ExternalTicketSnapshot::trackUrl($ticket) : null;

        return self::compose(
            'Komentar baru',
            self::ticketNumber($ticket),
            $ticket->title,
            self::destination($ticket),
            meta: $body !== '' ? $body : null,
            url: $trackUrl ?? url('/admin/tickets/'.$ticket->id),
        );
    }

    public static function slaWarning(Ticket $ticket, string $dueFormatted, string $remaining): string
    {
        return self::compose(
            'Tenggat SLA',
            self::ticketNumber($ticket),
            $ticket->title,
            self::destination($ticket),
            meta: 'Tenggat '.$dueFormatted.' · sisa '.$remaining,
            url: url('/admin/tickets/'.$ticket->id),
            footer: 'Segera ditindaklanjuti.',
        );
    }

    public static function compose(
        string $heading,
        string $number,
        string $title,
        string $destination = '',
        ?string $body = null,
        ?string $meta = null,
        ?string $url = null,
        ?string $footer = null,
    ): string {
        $lines = [
            '🛠️ *Helpdesk*',
            self::headingMark($heading).$heading.' · *'.$number.'*',
            '',
            self::boldTitle($title),
            $destination !== '' ? $destination : null,
        ];

        if (filled($body)) {
            $lines[] = '';
            $lines[] = $body;
        }

        if (filled($meta)) {
            $lines[] = '';
            $lines[] = $meta;
        }

        if (filled($url)) {
            $lines[] = '';
            $lines[] = '🔗 '.$url;
        }

        if (filled($footer)) {
            $lines[] = '';
            $lines[] = $footer;
        }

        return implode("\n", array_values(array_filter(
            $lines,
            static fn (?string $line): bool => $line !== null,
        )));
    }

    private static function destination(Ticket $ticket): string
    {
        $ticket->loadMissing(['unit', 'problemCategory', 'businessEntity', 'priority']);

        $priority = trim((string) ($ticket->priority?->name ?? ''));
        $parts = array_filter([
            trim((string) ($ticket->unit?->name ?? '')),
            trim((string) ($ticket->problemCategory?->name ?? '')),
            trim((string) ($ticket->businessEntity?->name ?? '')),
            $priority === '' ? '' : self::priorityMark($priority).$priority,
        ]);
        if ($parts === []) {
            return '';
        }

        return '🏢 '.implode(' · ', $parts);
    }

    private static function headingMark(string $heading): string
    {
        return match ($heading) {
            'Laporan diterima', 'Laporan selesai' => '✅ ',
            'Laporan baru' => '🎫 ',
            'Laporan ditugaskan' => '📌 ',
            'Laporan diproses' => '⏳ ',
            'Laporan dibatalkan' => '❌ ',
            'Komentar baru' => '💬 ',
            'Tenggat SLA' => '⏰ ',
            default => '',
        };
    }

    private static function priorityMark(string $name): string
    {
        $key = mb_strtolower($name);

        return match (true) {
            str_contains($key, 'critical'), str_contains($key, 'urgent') => '🔴 ',
            str_contains($key, 'high'), str_contains($key, 'tinggi') => '🟠 ',
            str_contains($key, 'medium'), str_contains($key, 'sedang') => '🟡 ',
            str_contains($key, 'low'), str_contains($key, 'rendah') => '🟢 ',
            default => '',
        };
    }

    private static function boldTitle(string $title): ?string
    {
        $title = trim(str_replace('*', '', $title));

        return $title === '' ? null : '*'.$title.'*';
    }

    private static function excerpt(Ticket $ticket, int $max = 240): ?string
    {
        $text = html_entity_decode(strip_tags((string) $ticket->description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Tiket lama dari form publik masih membawa catatan ini di deskripsinya.
        $text = trim(preg_replace('/Dilaporkan via Form Publik/u', '', $text) ?? $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return null;
        }

        $title = trim((string) $ticket->title);
        if ($title !== '' && mb_strtolower($text) === mb_strtolower($title)) {
            return null;
        }

        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $max - 1)).'…';
    }

    private static function waMe(?User $user, ?string $ticketNumber = null): ?string
    {
        $canonical = PhoneNumber::canonical($user?->phone_normalized ?? $user?->phone);
        if ($canonical === null) {
            return null;
        }

        $url = 'https://wa.me/'.$canonical;
        if (filled($ticketNumber)) {
            $url .= '?text='.rawurlencode('Terkait '.$ticketNumber);
        }

        return $url;
    }
}
