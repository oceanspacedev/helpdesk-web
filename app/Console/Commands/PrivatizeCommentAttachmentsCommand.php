<?php

namespace App\Console\Commands;

use App\Models\Comment;
use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class PrivatizeCommentAttachmentsCommand extends Command
{
    protected $signature = 'helpdesk:privatize-comment-attachments';

    protected $description = 'Pindahkan direktori lampiran komentar lama dari disk publik ke disk privat, lalu periksa gambar sisipan lama di isi komentar';

    public function handle(): int
    {
        $moved = $this->moveAttachmentDirectory();
        $inlineMedia = $this->publicInlineMedia();

        if ($inlineMedia !== []) {
            $this->error(count($inlineMedia).' berkas sisipan di isi komentar masih terbuka di disk publik:');
            $this->table(['ID komentar', 'Path di disk publik'], $inlineMedia);
            $this->line('Pindahkan atau hapus berkas di atas dari disk publik, pastikan URL lamanya tidak lagi bisa dibuka, lalu jalankan ulang perintah ini.');

            return self::FAILURE;
        }

        if ($moved) {
            $this->info('Tidak ada berkas sisipan komentar yang masih terbuka di disk publik.');
        }

        return $moved ? self::SUCCESS : self::FAILURE;
    }

    /**
     * False bila direktori masih ada di disk publik dan tidak dipindahkan.
     */
    private function moveAttachmentDirectory(): bool
    {
        $source = Storage::disk('public')->path(Comment::ATTACHMENT_DIRECTORY);
        if (! file_exists($source) && ! is_link($source)) {
            $this->info('Direktori lampiran komentar publik tidak ada. Tidak ada berkas yang perlu dipindahkan.');

            return true;
        }

        $destination = Storage::disk('private')->path(Comment::ATTACHMENT_DIRECTORY);
        if (! is_dir($source) || is_link($source) || file_exists($destination) || is_link($destination)) {
            $this->error('Periksa direktori sumber dan tujuan. Sumber harus berupa direktori biasa dan tujuan harus belum ada.');

            return false;
        }

        $entries = new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            if ($entry->isLink()) {
                $this->error('Lampiran lama mengandung symlink. Periksa targetnya sebelum pemindahan.');

                return false;
            }
        }

        // Rename the entire tree on the same filesystem, retaining the paths in comments.attachments.
        if (! File::moveDirectory($source, $destination)) {
            $this->error('Gagal memindahkan direktori. Periksa izin tulis dan pastikan kedua disk berada di filesystem yang sama.');

            return false;
        }

        $this->info('Direktori lampiran komentar telah dipindahkan ke disk privat.');

        return true;
    }

    /**
     * Editor komentar lama (RichEditor tanpa pengaturan lampiran) menyimpan
     * gambar sisipan di disk publik, di luar direktori lampiran, dan menaruh
     * URL-nya di isi komentar. Yang dilaporkan hanya berkas yang masih ada di
     * disk publik, dari host mana pun URL itu ditulis, termasuk milik komentar
     * yang sudah dihapus.
     *
     * @return list<array{0: int, 1: string}>
     */
    private function publicInlineMedia(): array
    {
        $disk = Storage::disk('public');
        $urlPath = trim((string) parse_url((string) config('filesystems.disks.public.url'), PHP_URL_PATH), '/');
        $prefix = '/'.($urlPath !== '' ? $urlPath : 'storage').'/';
        $pattern = '~'.preg_quote($prefix, '~').'([^"\'\s<>?#)\\\\]+)~';
        $found = [];

        Comment::withTrashed()
            // Saringan kasar saja: di JSON Trix garis miringnya ter-escape, jadi hanya segmen terakhir yang dicari.
            ->where('comment', 'like', '%'.basename($prefix).'%')
            ->select(['id', 'comment'])
            ->chunkById(500, function (Collection $comments) use ($disk, $pattern, &$found): void {
                foreach ($comments as $comment) {
                    // Atribut data-trix-attachment menyimpan URL yang sama sebagai JSON ber-entity.
                    $body = str_replace('\\/', '/', html_entity_decode((string) $comment->comment, ENT_QUOTES | ENT_HTML5));
                    preg_match_all($pattern, $body, $matches);

                    foreach (array_unique($matches[1]) as $match) {
                        $path = rawurldecode($match);

                        if (! str_contains($path, '..') && $disk->fileExists($path)) {
                            $found[] = [(int) $comment->getKey(), $path];
                        }
                    }
                }
            });

        return $found;
    }
}
