<?php

namespace App\Services\Integrations\External;

use App\Models\Integration;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Klien HTTP untuk satu sistem eksternal sesuai kontrak v1
 * (docs/integrations/README.md). Token hanya dipakai di header Authorization
 * dan tidak pernah ditulis ke log.
 */
class ExternalSystemClient
{
    private const CONNECT_TIMEOUT_SECONDS = 5;

    /** Batas kolom problem_categories.external_key dan name. */
    public const MAX_CATEGORY_KEY_LENGTH = 100;

    public const MAX_CATEGORY_NAME_LENGTH = 255;

    /** Batas parameter GET {base}/tickets (kontrak §3.5). */
    public const MAX_LIST_PER_PAGE = 100;

    public const MAX_LIST_SEARCH_LENGTH = 100;

    public const MAX_LIST_REFS = 200;

    public function __construct(
        private readonly Integration $integration,
    ) {}

    public static function for(Integration $integration): self
    {
        return new self($integration);
    }

    /**
     * GET {base}/categories.
     *
     * `description` dan `needs_observation` (opsional, v1.1) dipakai kartu
     * pilihan kategori di langkah `category_picker`; string kosong / false
     * bila tidak ada.
     *
     * @return list<array{key: string, name: string, active: bool, description: string, needs_observation: bool}>
     */
    public function categories(): array
    {
        $data = $this->data($this->send('get', 'categories'), 'categories');

        if (! array_is_list($data)) {
            throw $this->invalidResponse('categories');
        }

        $categories = [];
        foreach ($data as $category) {
            $key = is_array($category) && is_scalar($category['key'] ?? null) ? trim((string) $category['key']) : '';
            // Key harus muat di problem_categories.external_key dan unik;
            // duplikat setelah yang pertama diabaikan.
            if ($key === '' || mb_strlen($key) > self::MAX_CATEGORY_KEY_LENGTH || isset($categories[$key])) {
                continue;
            }

            // Karakter format tak terlihat (mis. U+202E pembalik arah) dibuang
            // agar nama kategori tidak bisa menyamar di tampilan.
            $name = is_scalar($category['name'] ?? null) ? trim((string) preg_replace('/\p{Cf}/u', '', (string) $category['name'])) : '';
            $categories[$key] = [
                'key' => $key,
                'name' => mb_substr($name !== '' ? $name : $key, 0, self::MAX_CATEGORY_NAME_LENGTH),
                'active' => (bool) ($category['active'] ?? true),
                'description' => is_scalar($category['description'] ?? null) ? trim((string) $category['description']) : '',
                'needs_observation' => ($category['needs_observation'] ?? false) === true,
            ];
        }

        return array_values($categories);
    }

    /**
     * GET {base}/forms/{category_key}: definisi form apa adanya
     * (key, title, description, downloads, fields).
     *
     * @return array<string, mixed>
     */
    public function form(string $categoryKey): array
    {
        $data = $this->data(
            $this->send('get', 'forms/'.rawurlencode($categoryKey)),
            'forms',
        );

        if (! is_array($data['fields'] ?? null)) {
            throw $this->invalidResponse('forms');
        }

        return $data;
    }

    /**
     * POST {base}/tickets (multipart). $payload berisi field non-file
     * (idempotency_key, helpdesk_ticket_number, category_key, title,
     * reporter[...], answers[...]); $files berbentuk sama dengan answers dan
     * berisi UploadedFile atau daftar UploadedFile (tipe "files").
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $files
     * @return array<string, mixed> TicketSnapshot ternormalisasi
     */
    public function submit(array $payload, array $files = []): array
    {
        $parts = [];
        foreach ($payload as $key => $value) {
            $this->appendParts($parts, (string) $key, $value);
        }
        $this->appendParts($parts, 'answers', $files);

        return $this->snapshot($this->send('post', 'tickets', $parts), 'tickets');
    }

    /**
     * GET {base}/tickets/{ref}.
     *
     * @return array<string, mixed> TicketSnapshot ternormalisasi
     */
    public function ticket(string $ref): array
    {
        return $this->snapshot(
            $this->send('get', 'tickets/'.rawurlencode($ref)),
            'tickets.show',
        );
    }

    /**
     * GET {base}/tickets (kontrak §3.5, v1.3): daftar tiket sistem tujuan
     * dari semua sumber, terbaru dulu. $params: page, per_page, q, status,
     * refs (daftar kode). Baris yang menyalahi kontrak dibuang, URL hanya
     * http(s), progres dibatasi 0..100.
     *
     * @param  array{page?: int, per_page?: int, q?: ?string, status?: ?string, refs?: ?list<string>}  $params
     * @return array{rows: list<array<string, mixed>>, meta: array{current_page: int, per_page: int, total: int, last_page: int, counts: array<string, int>}}
     *
     * @throws ExternalListUnsupportedException sistem belum menyediakan daftar (404/405)
     * @throws ExternalSystemException
     */
    public function tickets(array $params = []): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = min(self::MAX_LIST_PER_PAGE, max(1, (int) ($params['per_page'] ?? 25)));

        $query = ['page' => $page, 'per_page' => $perPage];

        $search = is_string($params['q'] ?? null) ? trim($params['q']) : '';
        if ($search !== '') {
            $query['q'] = mb_substr($search, 0, self::MAX_LIST_SEARCH_LENGTH);
        }

        $status = $params['status'] ?? null;
        if (is_string($status) && array_key_exists($status, ExternalTicketSnapshot::STATUS_MAP)) {
            $query['status'] = $status;
        }

        if (is_array($params['refs'] ?? null)) {
            $query['refs'] = array_values(array_slice(array_unique(array_filter(
                array_map(fn (mixed $ref): string => is_scalar($ref) ? trim((string) $ref) : '', $params['refs']),
                fn (string $ref): bool => $ref !== '',
            )), 0, self::MAX_LIST_REFS));
        }

        try {
            $response = $this->send('get', 'tickets', query: $query);
        } catch (ExternalNotFoundException $exception) {
            throw new ExternalListUnsupportedException('Sistem tujuan belum menyediakan daftar tiket.', 0, $exception);
        } catch (ExternalUnavailableException $exception) {
            // Modul lama hanya punya POST tickets: GET dibalas 405.
            if ($exception->getCode() === 405) {
                throw new ExternalListUnsupportedException('Sistem tujuan belum menyediakan daftar tiket.', 0, $exception);
            }

            throw $exception;
        }

        $body = $response->json();
        $data = data_get($body, 'data');
        if (! is_array($data) || ! array_is_list($data)) {
            throw $this->invalidResponse('tickets.index');
        }

        $rows = [];
        foreach ($data as $row) {
            $normalized = $this->listRow($row);
            if ($normalized !== null && ! isset($rows[$normalized['ref']])) {
                $rows[$normalized['ref']] = $normalized;
            }
        }

        $int = static fn (mixed $value, int $default): int => is_numeric($value) ? max(0, (int) $value) : $default;
        $meta = data_get($body, 'meta');
        $meta = is_array($meta) ? $meta : [];
        $total = $int($meta['total'] ?? null, count($rows));
        $metaPerPage = max(1, $int($meta['per_page'] ?? null, $perPage));

        $counts = [];
        foreach (array_keys(ExternalTicketSnapshot::STATUS_MAP) as $code) {
            $counts[$code] = $int(data_get($meta, 'counts.'.$code), 0);
        }

        return [
            'rows' => array_values($rows),
            'meta' => [
                'current_page' => max(1, $int($meta['current_page'] ?? null, $page)),
                'per_page' => $metaPerPage,
                'total' => $total,
                'last_page' => max(1, $int($meta['last_page'] ?? null, (int) ceil($total / $metaPerPage))),
                'counts' => $counts,
            ],
        ];
    }

    /**
     * Satu baris daftar tiket (kontrak §3.5); null bila menyalahi kontrak
     * (ref kosong/terlalu panjang atau kode status tidak dikenal).
     *
     * @return array<string, mixed>|null
     */
    private function listRow(mixed $row): ?array
    {
        if (! is_array($row)) {
            return null;
        }

        $ref = is_scalar($row['ref'] ?? null) ? trim((string) $row['ref']) : '';
        if ($ref === '' || mb_strlen($ref) > 100) {
            return null;
        }

        $code = is_scalar(data_get($row, 'status.code')) ? (string) data_get($row, 'status.code') : '';
        if (! array_key_exists($code, ExternalTicketSnapshot::STATUS_MAP)) {
            return null;
        }

        $text = static function (mixed $value, int $limit = 255): ?string {
            if (! is_scalar($value) || is_bool($value)) {
                return null;
            }

            // Karakter format tak terlihat (mis. U+202E) dibuang agar teks
            // dari sistem tujuan tidak bisa menyamar di tampilan.
            $value = trim((string) preg_replace('/\p{Cf}/u', '', (string) $value));

            return $value === '' ? null : mb_substr($value, 0, $limit);
        };

        $progress = $row['progress'] ?? null;
        $source = $row['source'] ?? null;

        return [
            'ref' => $ref,
            'url' => ExternalTicketSnapshot::httpUrl($row['url'] ?? null),
            'track_url' => ExternalTicketSnapshot::resolveTrackUrl($row['track_url'] ?? null, $this->integration->base_url),
            'title' => $text($row['title'] ?? null, 500),
            'category' => [
                'key' => $text(data_get($row, 'category.key'), self::MAX_CATEGORY_KEY_LENGTH),
                'name' => $text(data_get($row, 'category.name')),
            ],
            'reporter' => [
                'name' => $text(data_get($row, 'reporter.name')),
                'department' => $text(data_get($row, 'reporter.department')),
                'business_entity' => $text(data_get($row, 'reporter.business_entity')),
            ],
            'priority' => $text($row['priority'] ?? null, 50),
            'status' => [
                'code' => $code,
                'label' => $text(data_get($row, 'status.label'), 150) ?? $code,
            ],
            'progress' => is_numeric($progress) ? (int) max(0, min(100, round((float) $progress))) : null,
            'source' => in_array($source, ['web', 'helpdesk'], true) ? $source : null,
            'created_at' => ExternalTicketSnapshot::parseTime($row['created_at'] ?? null),
            'updated_at' => ExternalTicketSnapshot::parseTime($row['updated_at'] ?? null),
        ];
    }

    /**
     * PUT {base}/webhook (kontrak §4.1, opsional): daftarkan URL dan rahasia
     * webhook helpdesk di sistem eksternal, supaya admin tidak perlu
     * menyalinnya ke konfigurasi sistem itu. 404 = sistem belum mendukung.
     */
    public function registerWebhook(string $url, string $secret): void
    {
        $this->send('put', 'webhook', json: ['url' => $url, 'secret' => $secret]);
    }

    /**
     * POST {base}/webhook/test (kontrak §4.2, opsional): minta sistem
     * eksternal mengirim event "ping" bertanda tangan ke webhook helpdesk.
     *
     * @return array{delivered: bool, event_id: string, error: ?string}
     */
    public function testWebhook(): array
    {
        $data = $this->data($this->send('post', 'webhook/test', json: []), 'webhook.test');

        return [
            'delivered' => ($data['delivered'] ?? false) === true,
            'event_id' => is_scalar($data['event_id'] ?? null) ? (string) $data['event_id'] : '',
            'error' => is_scalar($data['error'] ?? null) ? (string) $data['error'] : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>|null  $multipart
     * @param  array<string, mixed>|null  $json
     * @param  array<string, mixed>|null  $query
     */
    private function send(string $method, string $path, ?array $multipart = null, ?array $json = null, ?array $query = null): Response
    {
        if (! $this->integration->is_active) {
            throw new ExternalUnavailableException('Integrasi '.$this->integration->name.' sedang nonaktif.');
        }

        $baseUrl = rtrim(trim((string) $this->integration->base_url), '/');
        if ($baseUrl === '') {
            throw new ExternalUnavailableException('Base URL integrasi belum diatur.');
        }

        $url = $baseUrl.'/'.$path;

        try {
            $request = $this->request();
            $response = match (true) {
                $multipart !== null => $request->asMultipart()->post($url, $multipart),
                $json !== null => $request->asJson()->send(strtoupper($method), $url, ['json' => $json]),
                $query !== null => $request->send(strtoupper($method), $url, ['query' => $query]),
                default => $request->send(strtoupper($method), $url),
            };
        } catch (ConnectionException $exception) {
            $this->logFailure($path, null, 'connection');

            throw new ExternalUnavailableException('Sistem tujuan tidak dapat dihubungi.', 0, $exception);
        } catch (Throwable $exception) {
            $this->logFailure($path, null, class_basename($exception));

            throw new ExternalUnavailableException('Gagal menghubungi sistem tujuan.', 0, $exception);
        }

        $status = $response->status();
        if ($response->successful()) {
            return $response;
        }

        if ($status === 422) {
            $body = $response->json();
            $errors = [];
            foreach ((array) data_get($body, 'errors', []) as $field => $messages) {
                $errors[(string) $field] = array_values(array_map(
                    'strval',
                    array_filter((array) $messages, 'is_scalar'),
                ));
            }

            throw new ExternalValidationException(
                is_string(data_get($body, 'message')) ? (string) data_get($body, 'message') : '',
                $errors,
            );
        }

        if ($status === 404) {
            throw new ExternalNotFoundException('Data tidak ditemukan di sistem tujuan.');
        }

        $this->logFailure($path, $status, 'http_error');

        throw new ExternalUnavailableException(match (true) {
            $status === 401, $status === 403 => 'Sistem tujuan menolak kredensial helpdesk (HTTP '.$status.').',
            default => 'Sistem tujuan membalas HTTP '.$status.'.',
        }, $status);
    }

    private function request(): PendingRequest
    {
        $timeout = $this->integration->timeoutSeconds();

        // Redirect tidak diikuti: respons 3xx bisa mengarahkan helpdesk
        // (dan token Bearer-nya) ke host lain, mis. alamat metadata cloud.
        return Http::withToken((string) $this->integration->token)
            ->withoutRedirecting()
            ->acceptJson()
            ->timeout($timeout)
            ->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $timeout));
    }

    /**
     * @return array<mixed>
     */
    private function data(Response $response, string $endpoint): array
    {
        $data = data_get($response->json(), 'data');
        if (! is_array($data)) {
            throw $this->invalidResponse($endpoint);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Response $response, string $endpoint): array
    {
        try {
            return ExternalTicketSnapshot::normalize(data_get($response->json(), 'data'));
        } catch (\InvalidArgumentException $exception) {
            throw $this->invalidResponse($endpoint, $exception);
        }
    }

    private function invalidResponse(string $endpoint, ?Throwable $previous = null): ExternalUnavailableException
    {
        $this->logFailure($endpoint, null, 'invalid_response');

        return new ExternalUnavailableException('Respons sistem tujuan tidak sesuai kontrak.', 0, $previous);
    }

    /**
     * Ratakan nilai bersarang menjadi bagian multipart dengan nama ala form
     * HTML: answers[proses][0][judul]; daftar file menjadi answers[key][].
     *
     * @param  list<array<string, mixed>>  $parts
     */
    private function appendParts(array &$parts, string $name, mixed $value): void
    {
        if ($value === null) {
            return;
        }

        if ($value instanceof UploadedFile) {
            $parts[] = $this->filePart($name, $value);

            return;
        }

        if (is_array($value)) {
            $isFileList = $value !== [] && array_is_list($value)
                && array_reduce($value, fn (bool $carry, mixed $item): bool => $carry && $item instanceof UploadedFile, true);

            foreach ($value as $key => $item) {
                $this->appendParts($parts, $isFileList ? $name.'[]' : $name.'['.$key.']', $item);
            }

            return;
        }

        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        }

        if (! is_scalar($value)) {
            return;
        }

        $parts[] = ['name' => $name, 'contents' => (string) $value];
    }

    /**
     * @return array<string, mixed>
     */
    private function filePart(string $name, UploadedFile $file): array
    {
        // Stream, bukan isi file utuh, agar lampiran besar tidak dimuat
        // seluruhnya ke memori sebelum diteruskan.
        $path = $file->getRealPath();
        $contents = is_string($path) && $path !== '' ? @fopen($path, 'rb') : false;
        if ($contents === false) {
            throw new ExternalUnavailableException('Lampiran '.$file->getClientOriginalName().' tidak dapat dibaca.');
        }

        return [
            'name' => $name,
            'contents' => $contents,
            'filename' => $file->getClientOriginalName(),
            'headers' => ['Content-Type' => $file->getClientMimeType() ?: 'application/octet-stream'],
        ];
    }

    private function logFailure(string $endpoint, ?int $status, string $reason): void
    {
        Log::warning('Permintaan ke sistem eksternal gagal.', [
            'integration_id' => $this->integration->getKey(),
            'endpoint' => $endpoint,
            'status' => $status,
            'reason' => $reason,
        ]);
    }
}
