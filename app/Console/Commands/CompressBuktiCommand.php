<?php

namespace App\Console\Commands;

use App\Support\ImageCompressor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Kompres gambar bukti yang SUDAH tersimpan (sebelum kompresi otomatis ada).
 * File ditimpa di tempat dengan nama & format yang sama, jadi path di database
 * tidak berubah. File yang tidak bisa diperkecil dibiarkan.
 * Default hanya pratinjau; tambah --simpan untuk benar-benar menimpa.
 */
class CompressBuktiCommand extends Command
{
    protected $signature = 'bukti:kompres
        {--folder=bukti-tf : Folder di disk public}
        {--simpan : Benar-benar menimpa file (tanpa ini hanya pratinjau)}';

    protected $description = 'Kompres gambar bukti transfer / nota yang sudah diunggah (maks. 1600 px, kualitas 75).';

    public function handle(): int
    {
        $disk = Storage::disk('public');
        $files = collect($disk->allFiles((string) $this->option('folder')))
            ->filter(fn ($f) => preg_match('/\.(jpe?g|png|webp)$/i', $f))->values();

        $before = 0;
        $after = 0;
        $changed = 0;
        $bar = $this->output->createProgressBar($files->count());
        foreach ($files as $f) {
            $abs = $disk->path($f);
            $size = (int) filesize($abs);
            $before += $size;
            $result = ImageCompressor::compress($abs, keepFormat: true);
            if ($result === null) {
                $after += $size;
            } else {
                $after += strlen($result[0]);
                $changed++;
                if ($this->option('simpan')) {
                    $disk->put($f, $result[0]);
                }
            }
            $bar->advance();
        }
        $bar->finish();
        $this->newLine(2);

        $mb = fn ($b) => number_format($b / 1048576, 1, ',', '.') . ' MB';
        $this->info("{$files->count()} gambar, {$changed} bisa diperkecil: {$mb($before)} → {$mb($after)} (hemat {$mb($before - $after)}).");
        if (! $this->option('simpan')) {
            $this->comment('Pratinjau saja. Jalankan ulang dengan --simpan untuk menimpa file.');
        }

        return self::SUCCESS;
    }
}
