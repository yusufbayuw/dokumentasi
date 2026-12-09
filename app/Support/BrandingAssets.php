<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

final class BrandingAssets
{
    public static function managed(string $path): bool
    {
        return preg_match('~\Abranding/[a-f0-9]{32}\.png\z~D', $path) === 1;
    }

    public static function exists(string $path): bool
    {
        return self::managed($path) ? Storage::disk('local')->exists($path) : is_file(public_path($path));
    }

    /** Only re-encoded raster images are stored, never the original upload. */
    public static function store(string $source): string
    {
        $bytes = @file_get_contents($source, false, null, 0, 1048577);
        if ($bytes === false || strlen($bytes) > 1048576) {
            throw new AaaInventoryException('Ukuran gambar maksimal 1 MiB.');
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)
            || min($info[0], $info[1]) < 1 || max($info[0], $info[1]) > 2048) {
            throw new AaaInventoryException('Gunakan PNG, JPEG atau WebP dengan dimensi maksimal 2048 × 2048 piksel.');
        }
        if (! function_exists('imagecreatefromstring') || ! ($image = @imagecreatefromstring($bytes))) {
            throw new AaaInventoryException('Gambar tidak dapat diproses. Pastikan dukungan GD tersedia.');
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        try {
            $ok = imagepng($image);
            $png = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (! $ok || ! is_string($png) || strlen($png) > 4194304) {
            throw new AaaInventoryException('Gambar hasil pemrosesan terlalu besar.');
        }
        $path = 'branding/'.bin2hex(random_bytes(16)).'.png';
        if (! Storage::disk('local')->put($path, $png)) {
            throw new AaaInventoryException('Gambar tidak dapat disimpan.');
        }

        return $path;
    }

    public static function response(string $filename)
    {
        $path = 'branding/'.$filename;
        abort_unless(self::managed($path) && self::exists($path), 404);

        return Storage::disk('local')->response($path, $filename, [
            'Content-Type'=>'image/png',
            'X-Content-Type-Options'=>'nosniff',
            'Cache-Control'=>'public, max-age=31536000, immutable',
        ]);
    }
}
