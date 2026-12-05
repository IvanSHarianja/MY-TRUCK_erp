<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Kompres gambar bukti (transfer / nota / kuitansi) saat diunggah — masukan
 * 2026-12-05: foto HP 3–5 MB memberatkan penyimpanan server.
 *
 *  - sisi terpanjang maks. MAX_SIDE px (tetap terbaca untuk nota & struk)
 *  - disimpan JPEG kualitas QUALITY; orientasi foto HP (EXIF) diluruskan
 *  - PNG transparan tetap PNG (dikompres level 9)
 *  - hasil lebih besar dari aslinya / bukan gambar / GD gagal → simpan file asli
 *
 * Hanya memakai ekstensi GD (sudah ada di server), tanpa library tambahan.
 */
final class ImageCompressor
{
    public const MAX_SIDE = 1600;
    public const QUALITY = 75;

    /** Simpan file unggahan ke disk/direktori, terkompres bila gambar. @return string path relatif di disk */
    public static function store(UploadedFile $file, string $disk, ?string $directory): string
    {
        $directory = trim((string) $directory, '/');
        $result = self::compress($file->getRealPath());

        if ($result === null) {
            return $file->store($directory, $disk);   // bukan gambar / gagal → perilaku lama
        }

        [$bytes, $ext] = $result;
        $path = ($directory !== '' ? $directory . '/' : '') . Str::ulid() . '.' . $ext;
        Storage::disk($disk)->put($path, $bytes);

        return $path;
    }

    /**
     * Kompres file gambar.
     *
     * @param  bool  $keepFormat  true = format & ekstensi tetap (kompres ulang file lama di tempat)
     * @return array{0: string, 1: string}|null [isi baru, ekstensi] — null bila tidak lebih kecil / bukan gambar
     */
    public static function compress(string $absolutePath, bool $keepFormat = false): ?array
    {
        if (! function_exists('imagecreatefromstring') || ! is_file($absolutePath)) {
            return null;
        }
        $info = @getimagesize($absolutePath);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return null;
        }
        // Batas aman memori GD (±4 byte/piksel): tolak gambar raksasa (> 40 MP).
        if ($info[0] * $info[1] > 40_000_000) {
            return null;
        }

        $original = (string) file_get_contents($absolutePath);
        $img = @imagecreatefromstring($original);
        if (! $img) {
            return null;
        }

        $img = self::fixOrientation($img, $absolutePath, $info[2]);
        $img = self::resize($img);

        $transparent = $info[2] !== IMAGETYPE_JPEG && self::hasTransparency($img);
        $asPng = $transparent || ($keepFormat && $info[2] === IMAGETYPE_PNG);
        if ($keepFormat && $info[2] === IMAGETYPE_WEBP) {
            return self::smaller(self::encode($img, 'webp'), $original, 'webp');
        }

        return $asPng
            ? self::smaller(self::encode($img, 'png'), $original, 'png')
            : self::smaller(self::encode($img, 'jpg'), $original, 'jpg');
    }

    private static function smaller(?string $bytes, string $original, string $ext): ?array
    {
        return $bytes !== null && strlen($bytes) < strlen($original) ? [$bytes, $ext] : null;
    }

    private static function encode(\GdImage $img, string $format): ?string
    {
        ob_start();
        $ok = match ($format) {
            'png'  => imagepng($img, null, 9),
            'webp' => function_exists('imagewebp') && imagewebp($img, null, self::QUALITY),
            default => (function () use ($img) {
                // Latar putih untuk piksel transparan (PNG/WebP → JPEG).
                $w = imagesx($img);
                $h = imagesy($img);
                $canvas = imagecreatetruecolor($w, $h);
                imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
                imagecopy($canvas, $img, 0, 0, 0, 0, $w, $h);
                imageinterlace($canvas, true);   // progressive JPEG
                $r = imagejpeg($canvas, null, self::QUALITY);

                return $r;
            })(),
        };
        $bytes = ob_get_clean();

        return $ok && $bytes !== false && $bytes !== '' ? $bytes : null;
    }

    private static function resize(\GdImage $img): \GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $longest = max($w, $h);
        if ($longest <= self::MAX_SIDE) {
            return $img;
        }
        $scale = self::MAX_SIDE / $longest;
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return $dst;
    }

    /** Foto HP sering tersimpan miring + tag EXIF Orientation; GD tidak membacanya. */
    private static function fixOrientation(\GdImage $img, string $path, int $type): \GdImage
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return $img;
        }
        $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        $rotated = match ($orientation) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => null,
        };
        if ($rotated) {

            return $rotated;
        }

        return $img;
    }

    private static function hasTransparency(\GdImage $img): bool
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $stepX = max(1, intdiv($w, 50));
        $stepY = max(1, intdiv($h, 50));
        for ($y = 0; $y < $h; $y += $stepY) {
            for ($x = 0; $x < $w; $x += $stepX) {
                if (((imagecolorat($img, $x, $y) >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }

        return false;
    }
}
