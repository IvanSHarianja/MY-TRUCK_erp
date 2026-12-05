<?php

namespace Tests\Feature;

use App\Support\ImageCompressor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Kompresi gambar bukti saat upload & untuk file lama (masukan 2026-12-05). */
class ImageCompressorTest extends TestCase
{
    /** Foto "HP" besar berisi derau (sulit dikompres) — mirip foto struk asli. */
    private function photo(int $w, int $h, string $format = 'jpg', bool $alpha = false): string
    {
        $img = imagecreatetruecolor($w, $h);
        if ($alpha) {
            imagealphablending($img, false);
            imagesavealpha($img, true);
            imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        }
        mt_srand(42);
        for ($i = 0; $i < 20000; $i++) {
            $c = imagecolorallocatealpha($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255), $alpha ? mt_rand(0, 60) : 0);
            imagefilledrectangle($img, $x = mt_rand(0, $w), $y = mt_rand(0, $h), $x + mt_rand(2, 30), $y + mt_rand(2, 30), $c);
        }
        $path = tempnam(sys_get_temp_dir(), 'img') . '.' . $format;
        $format === 'png' ? imagepng($img, $path, 0) : imagejpeg($img, $path, 100);

        return $path;
    }

    public function test_upload_gambar_besar_dikompres_dan_diperkecil(): void
    {
        Storage::fake('public');
        $src = $this->photo(4000, 3000);
        $file = new UploadedFile($src, 'struk.jpg', 'image/jpeg', null, true);

        $path = ImageCompressor::store($file, 'public', 'bukti-tf/1/2026/12');

        $this->assertStringStartsWith('bukti-tf/1/2026/12/', $path);
        $this->assertStringEndsWith('.jpg', $path);
        $saved = Storage::disk('public')->path($path);
        [$w, $h] = getimagesize($saved);
        $this->assertSame([1600, 1200], [$w, $h], 'sisi terpanjang 1600 px, rasio tetap');
        $this->assertLessThan(filesize($src) / 3, filesize($saved));
    }

    public function test_png_screenshot_jadi_jpeg_png_transparan_tetap_png(): void
    {
        Storage::fake('public');
        $shot = new UploadedFile($this->photo(1080, 1920, 'png'), 'ss.png', 'image/png', null, true);
        $this->assertStringEndsWith('.jpg', ImageCompressor::store($shot, 'public', 'bukti-tf'));

        $logo = new UploadedFile($this->photo(800, 800, 'png', alpha: true), 'cap.png', 'image/png', null, true);
        $this->assertStringEndsWith('.png', ImageCompressor::store($logo, 'public', 'bukti-tf'));
    }

    public function test_bukan_gambar_disimpan_apa_adanya(): void
    {
        Storage::fake('public');
        $file = UploadedFile::fake()->createWithContent('nota.pdf', '%PDF-1.4 contoh');

        $path = ImageCompressor::store($file, 'public', 'bukti-tf');

        $this->assertSame('%PDF-1.4 contoh', Storage::disk('public')->get($path));
    }

    public function test_command_kompres_file_lama_tanpa_ganti_nama(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('bukti-tf/1/2026/08/lama.jpg', file_get_contents($this->photo(3000, 2000)));
        $before = Storage::disk('public')->size('bukti-tf/1/2026/08/lama.jpg');

        $this->artisan('bukti:kompres')->assertSuccessful();
        $this->assertSame($before, Storage::disk('public')->size('bukti-tf/1/2026/08/lama.jpg'), 'pratinjau tidak mengubah file');

        $this->artisan('bukti:kompres', ['--simpan' => true])->assertSuccessful();
        $this->assertLessThan($before, Storage::disk('public')->size('bukti-tf/1/2026/08/lama.jpg'));
        $this->assertSame(1600, getimagesize(Storage::disk('public')->path('bukti-tf/1/2026/08/lama.jpg'))[0]);
    }
}
