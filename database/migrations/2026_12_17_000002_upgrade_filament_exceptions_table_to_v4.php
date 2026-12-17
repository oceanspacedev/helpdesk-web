<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'filament_exceptions_table';

    /**
     * Menyamakan tabel filament_exceptions_table dengan skema dan format
     * JSON stack trace milik bezhansalleh/filament-exceptions v4 agar record
     * lama tetap bisa dibuka pada halaman ViewException.
     */
    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        $hasRouteContext = Schema::hasColumn(self::TABLE, 'route_context');
        $hasRouteParameters = Schema::hasColumn(self::TABLE, 'route_parameters');
        $hasMarkdown = Schema::hasColumn(self::TABLE, 'markdown');
        $isMysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

        Schema::table(self::TABLE, function (Blueprint $table) use (
            $hasRouteContext,
            $hasRouteParameters,
            $hasMarkdown,
            $isMysql,
        ): void {
            // Paket v4 menyimpan null untuk ip, headers, cookies, body, dan
            // query yang kosong, jadi kolomnya nullable di semua driver.
            if ($isMysql) {
                $table->longText('trace')->change();
                $table->string('path', 2048)->change();
                $table->string('ip', 45)->nullable()->change();
            } else {
                $table->string('ip')->nullable()->change();
            }

            foreach (['headers', 'cookies', 'body', 'query'] as $column) {
                $table->longText($column)->nullable()->change();
            }

            if (! $hasRouteContext) {
                $table->json('route_context')->nullable()->after('cookies');
            }

            if (! $hasRouteParameters) {
                $table->json('route_parameters')->nullable()->after('route_context');
            }

            if (! $hasMarkdown) {
                $table->longText('markdown')->nullable()->after('route_parameters');
            }
        });

        DB::table(self::TABLE)
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $updates = [];

                    if (! $this->isNonEmptyJsonArray($row->trace)) {
                        $frames = $this->parseLegacyTrace(
                            is_string($row->trace) ? $row->trace : '',
                            is_string($row->file) ? $row->file : '',
                            (int) ($row->line ?? 0),
                        );

                        $encoded = json_encode($frames, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                        if ($encoded !== false) {
                            $updates['trace'] = $encoded;
                        }
                    }

                    if ($row->body === '') {
                        $updates['body'] = null;
                    }

                    if ($updates !== []) {
                        DB::table(self::TABLE)->where('id', $row->id)->update($updates);
                    }
                }
            });
    }

    public function down(): void
    {
        // Tidak ada yang dikembalikan supaya log exception tidak hilang atau terpotong.
    }

    private function isNonEmptyJsonArray(mixed $value): bool
    {
        if (! is_string($value) || $value === '') {
            return false;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) && json_last_error() === JSON_ERROR_NONE && $decoded !== [];
    }

    /**
     * Mengubah teks getTraceAsString() ke bentuk FlattenException::getTrace()
     * yang dibaca ViewException: frame pertama adalah lokasi exception
     * dilempar, lalu satu frame per baris `#N file(line): call` atau
     * `#N [internal function]: call`. Baris lain (misalnya `#N {main}`)
     * disimpan utuh di `file` supaya tetap terlihat.
     *
     * @return list<array{file: string, line: int, class: ?string, type: ?string, function: ?string, args: list<array{0: string, 1: mixed}>}>
     */
    private function parseLegacyTrace(string $trace, string $file, int $line): array
    {
        $frames = [$this->frame($file !== '' ? $file : '[unknown file]', $line)];

        foreach (preg_split('/\R/', $trace) ?: [] as $rawLine) {
            $text = trim($rawLine);
            if ($text === '') {
                continue;
            }

            if (preg_match('/^#\d+\s+(?:(?<internal>\[internal function\])|(?<file>.+?)\((?<line>\d+)\)):\s*(?<call>.*)$/', $text, $match) === 1) {
                $frames[] = $this->frame(
                    $match['internal'] !== '' ? $match['internal'] : $match['file'],
                    (int) $match['line'],
                    ...$this->parseCall($match['call']),
                );

                continue;
            }

            $frames[] = $this->frame((string) preg_replace('/^#\d+\s+/', '', $text), 0);
        }

        return $frames;
    }

    /**
     * @param  list<array{0: string, 1: mixed}>  $args
     * @return array{file: string, line: int, class: ?string, type: ?string, function: ?string, args: list<array{0: string, 1: mixed}>}
     */
    private function frame(string $file, int $line, ?string $class = null, ?string $type = null, ?string $function = null, array $args = []): array
    {
        return [
            'file' => $file,
            'line' => $line,
            'class' => $class,
            'type' => $type,
            'function' => $function,
            'args' => $args,
        ];
    }

    /**
     * `Class->method(args)`, `Class::method(args)`, `function(args)`, atau
     * closure PHP 8.4 seperti `{closure:App\Foo::bar():12}(args)`.
     *
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: list<array{0: string, 1: mixed}>}
     */
    private function parseCall(string $call): array
    {
        if (preg_match('/^(?:(?<class>[^\s({]+?)(?<type>::|->))?(?<function>\{.*?\}(?=\()|[^\s(]+)\((?<args>.*)\)$/', $call, $match) !== 1) {
            return [null, null, $call !== '' ? $call : null, []];
        }

        return [
            $match['class'] !== '' ? $match['class'] : null,
            $match['type'] !== '' ? $match['type'] : null,
            $match['function'],
            $this->parseArgs($match['args']),
        ];
    }

    /**
     * Argumen getTraceAsString() sebagai pasangan [tipe, nilai] seperti
     * FlattenException. String disimpan apa adanya, termasuk tanda kutip dan
     * potongan `...`.
     *
     * @return list<array{0: string, 1: mixed}>
     */
    private function parseArgs(string $args): array
    {
        preg_match_all("/'.*?'(?=,\s|$)|Object\([^)]*\)|[^,\s][^,]*/", $args, $matches);

        return array_map(fn (string $arg): array => match (true) {
            str_starts_with($arg, 'Object(') && str_ends_with($arg, ')') => ['object', substr($arg, 7, -1)],
            $arg === 'NULL' => ['null', null],
            $arg === 'true', $arg === 'false' => ['boolean', $arg === 'true'],
            $arg === 'Array' => ['array', []],
            preg_match('/^-?\d+$/', $arg) === 1 => ['integer', (int) $arg],
            is_numeric($arg) => ['float', (float) $arg],
            default => ['string', $arg],
        }, array_map('trim', $matches[0]));
    }
};
