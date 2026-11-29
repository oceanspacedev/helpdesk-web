<?php

namespace App\Services\Integrations\External;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ubah TicketSnapshot (kontrak §3.4) menjadi baris teks siap tampil untuk
 * modal detail pengajuan. Semua nilai dari sistem tujuan diperlakukan
 * sebagai teks biasa; URL hanya dipakai bila berskema http(s).
 */
final class ExternalSubmissionDetail
{
    /**
     * @param  array<string, mixed>  $snapshot  TicketSnapshot ternormalisasi
     * @return array{
     *     status_code: string,
     *     status_label: string,
     *     url: ?string,
     *     updated_at: string,
     *     summary: list<array{label: string, value: string}>,
     *     items: list<array{title: string, status: string, pic: string}>,
     *     timeline: list<array{at: string, label: string, note: string}>,
     *     comments: list<array{author: string, at: string, body: string}>,
     *     files: list<array{name: string, url: ?string}>
     * }
     */
    public static function fromSnapshot(array $snapshot): array
    {
        return [
            'status_code' => self::text(data_get($snapshot, 'status.code')),
            'status_label' => self::text(data_get($snapshot, 'status.label')),
            'url' => self::url($snapshot['url'] ?? null),
            'updated_at' => self::time($snapshot['updated_at'] ?? null),
            'summary' => self::rows($snapshot, 'summary', fn (array $row): array => [
                'label' => self::text($row['label'] ?? null),
                'value' => self::text($row['value'] ?? null),
            ]),
            'items' => self::rows($snapshot, 'items', fn (array $row): array => [
                'title' => self::text($row['title'] ?? null),
                'status' => self::text(data_get($row, 'status.label') ?? data_get($row, 'status.code')),
                'pic' => self::text($row['pic'] ?? null),
            ]),
            'timeline' => self::rows($snapshot, 'timeline', fn (array $row): array => [
                'at' => self::time($row['at'] ?? null),
                'label' => self::text($row['label'] ?? null),
                'note' => self::text($row['note'] ?? null),
            ]),
            'comments' => self::rows($snapshot, 'comments', fn (array $row): array => [
                'author' => self::text($row['author'] ?? null),
                'at' => self::time($row['at'] ?? null),
                'body' => self::text($row['body'] ?? null),
            ]),
            'files' => self::rows($snapshot, 'files', fn (array $row): array => [
                'name' => self::text($row['name'] ?? null) ?: 'File',
                'url' => self::url($row['url'] ?? null),
            ]),
        ];
    }

    /**
     * @template T of array
     *
     * @param  array<string, mixed>  $snapshot
     * @param  callable(array<string, mixed>): T  $map
     * @return list<T>
     */
    private static function rows(array $snapshot, string $key, callable $map): array
    {
        $rows = $snapshot[$key] ?? null;
        if (! is_array($rows)) {
            return [];
        }

        return collect($rows)
            ->filter(fn (mixed $row): bool => is_array($row))
            ->map(fn (array $row): array => $map($row))
            ->filter(fn (array $row): bool => collect($row)->filter(fn (mixed $value): bool => is_string($value) && $value !== '' && $value !== 'File')->isNotEmpty())
            ->values()
            ->all();
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? Str::limit(trim((string) $value), 2000) : '';
    }

    private static function time(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return '';
        }

        try {
            return CarbonImmutable::parse($value)->timezone(config('app.timezone'))->format('d M Y H:i');
        } catch (Throwable) {
            return '';
        }
    }

    private static function url(mixed $value): ?string
    {
        if (! is_string($value) || mb_strlen($value) > 2000 || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return in_array(Str::lower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true) ? $value : null;
    }
}
