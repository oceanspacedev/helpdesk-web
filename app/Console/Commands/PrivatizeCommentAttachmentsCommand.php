<?php

namespace App\Console\Commands;

use App\Models\Comment;
use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class PrivatizeCommentAttachmentsCommand extends Command
{
    protected $signature = 'helpdesk:privatize-comment-attachments';

    protected $description = 'Pindahkan direktori lampiran komentar lama dari disk publik ke disk privat';

    public function handle(): int
    {
        $source = Storage::disk('public')->path(Comment::ATTACHMENT_DIRECTORY);
        if (! file_exists($source) && ! is_link($source)) {
            $this->info('Direktori lampiran komentar publik tidak ada. Tidak ada berkas yang perlu dipindahkan.');

            return self::SUCCESS;
        }

        $destination = Storage::disk('private')->path(Comment::ATTACHMENT_DIRECTORY);
        if (! is_dir($source) || is_link($source) || file_exists($destination) || is_link($destination)) {
            $this->error('Periksa direktori sumber dan tujuan. Sumber harus berupa direktori biasa dan tujuan harus belum ada.');

            return self::FAILURE;
        }

        $entries = new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            if ($entry->isLink()) {
                $this->error('Lampiran lama mengandung symlink. Periksa targetnya sebelum pemindahan.');

                return self::FAILURE;
            }
        }

        // Rename the entire tree on the same filesystem, retaining the paths in comments.attachments.
        if (! File::moveDirectory($source, $destination)) {
            $this->error('Gagal memindahkan direktori. Periksa izin tulis dan pastikan kedua disk berada di filesystem yang sama.');

            return self::FAILURE;
        }

        $this->info('Direktori lampiran komentar telah dipindahkan ke disk privat.');

        return self::SUCCESS;
    }
}
