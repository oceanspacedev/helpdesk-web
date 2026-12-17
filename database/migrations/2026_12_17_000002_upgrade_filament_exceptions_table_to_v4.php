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
            if ($isMysql) {
                $table->longText('trace')->change();
                $table->string('path', 2048)->change();
                $table->string('ip', 45)->nullable()->change();
                $table->longText('headers')->nullable()->change();
                $table->longText('cookies')->nullable()->change();
                $table->longText('body')->nullable()->change();
                $table->longText('query')->nullable()->change();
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
     * @return list<array{file: string, line: int, class: ?string, type: ?string, function: ?string, args: array}>
     */
    private function parseLegacyTrace(string $trace, string $fallbackFile, int $fallbackLine): array
    {
        $frames = [];

        foreach (preg_split('/\r\n|\r|\n/', $trace) ?: [] as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }

            $file = null;
            $lineNumber = 0;
            $call = '';

            if (preg_match('/^#\d+\s+(.+)\((\d+)\):\s*(.*)$/', $line, $match) === 1) {
                $file = $match[1];
                $lineNumber = (int) $match[2];
                $call = $match[3];
            } elseif (preg_match('/^#\d+\s+\[internal function\]:\s*(.*)$/', $line, $match) === 1) {
                $file = '[internal function]';
                $lineNumber = 0;
                $call = $match[1];
            } else {
                continue;
            }

            [$class, $type, $function] = $this->parseCall($call);

            $frames[] = [
                'file' => $file,
                'line' => $lineNumber,
                'class' => $class,
                'type' => $type,
                'function' => $function,
                'args' => [],
            ];
        }

        if ($frames === []) {
            $frames[] = [
                'file' => $fallbackFile !== '' ? $fallbackFile : '[unknown file]',
                'line' => $fallbackLine,
                'class' => null,
                'type' => null,
                'function' => null,
                'args' => [],
            ];
        }

        return $frames;
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private function parseCall(string $call): array
    {
        if (preg_match('/^([^(:]+)(::|->)([^(]+)/', $call, $match) === 1) {
            return [$match[1], $match[2], trim($match[3])];
        }

        if (preg_match('/^([^(]+)/', $call, $match) === 1) {
            $fn = trim($match[1]);

            return [null, null, $fn !== '' ? $fn : null];
        }

        return [null, null, null];
    }
};
