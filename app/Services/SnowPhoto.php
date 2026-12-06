<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
    The photo of a snow report.

    The report page reads the position and time in the browser and sends a smaller copy without
    metadata. Anything else that sends a photo (a chat bot, a script) may send the original, so
    its EXIF is read here as well. Before it is stored, the photo is turned upright, made smaller
    and saved again without its metadata, so no phone's details end up on the public map.
*/
class SnowPhoto
{
    // GD keeps about 4 bytes a pixel: 16 MP is some 64 MB, within PHP's usual 128 MB with room for the copy
    public const MAX_PIXELS = 16000000;

    /**
     * Position and time from the photo's EXIF, each null when missing.
     *
     * @return array{lat: ?float, lon: ?float, taken_at: ?Carbon, orientation: int}
     */
    public static function read(string $path, string $timezone): array
    {
        $result = ['lat' => null, 'lon' => null, 'taken_at' => null, 'orientation' => 1];
        if (! function_exists('exif_read_data')) {
            return $result;
        }
        $exif = @exif_read_data($path);
        if (! is_array($exif)) {
            return $result;
        }
        if (isset($exif['Orientation'])) {
            $result['orientation'] = (int) $exif['Orientation'];
        }
        if (isset($exif['GPSLatitude'], $exif['GPSLongitude'])) {
            $lat = self::degrees($exif['GPSLatitude'], $exif['GPSLatitudeRef'] ?? 'N', 'S');
            $lon = self::degrees($exif['GPSLongitude'], $exif['GPSLongitudeRef'] ?? 'E', 'W');
            // a camera without a fix writes zeros
            if ($lat !== null and $lon !== null and ($lat != 0 or $lon != 0)) {
                $result['lat'] = $lat;
                $result['lon'] = $lon;
            }
        }
        $time = $exif['DateTimeOriginal'] ?? ($exif['DateTime'] ?? null);
        if (is_string($time) and preg_match('/^(\d{4}):(\d\d):(\d\d) (\d\d:\d\d:\d\d)/', $time, $m)) {
            $offset = $exif['OffsetTimeOriginal'] ?? null;
            // without an offset the photo's time is the map's own local time
            $zone = (is_string($offset) and preg_match('/^[+-]\d\d:\d\d$/', $offset)) ? $offset : $timezone;
            try {
                $result['taken_at'] = Carbon::parse("{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}", $zone)->utc();
            } catch (\Throwable $e) {
                $result['taken_at'] = null;
            }
        }

        return $result;
    }

    /**
     * EXIF keeps degrees, minutes and seconds as three "numerator/denominator" texts.
     */
    private static function degrees($parts, $ref, string $negative_ref): ?float
    {
        if (! is_array($parts) or count($parts) < 3) {
            return null;
        }
        $values = [];
        foreach (array_slice(array_values($parts), 0, 3) as $part) {
            $value = self::rational($part);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }
        $degrees = $values[0] + $values[1] / 60 + $values[2] / 3600;
        if (is_string($ref) and strtoupper(trim($ref)) === $negative_ref) {
            $degrees = -$degrees;
        }

        return $degrees;
    }

    private static function rational($value): ?float
    {
        if (is_int($value) or is_float($value)) {
            return (float) $value;
        }
        if (! is_string($value)) {
            return null;
        }
        $parts = explode('/', $value);
        if (count($parts) == 1 and is_numeric($parts[0])) {
            return (float) $parts[0];
        }
        if (count($parts) != 2 or ! is_numeric($parts[0]) or ! is_numeric($parts[1]) or (float) $parts[1] == 0) {
            return null;
        }

        return (float) $parts[0] / (float) $parts[1];
    }

    /**
     * Stores the photo in storage/app/public/uploads and returns its file name: turned upright, shrunk
     * to $size and saved again as a JPEG without metadata. Null when GD cannot open it (no GD, or a
     * format this GD lacks): the original, with the phone's GPS and details, is never published.
     */
    public static function store(UploadedFile $file, int $orientation, int $size): ?string
    {
        $image = self::load($file);
        if ($image === null) {
            return null;
        }
        // made smaller first, so that turning it upright works on the small copy
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $size / max($width, $height));
        if ($scale < 1) {
            $resized = imagescale($image, (int) round($width * $scale), (int) round($height * $scale), IMG_BICUBIC);
            if ($resized !== false) {
                $image = $resized;
            }
        }
        $image = self::upright($image, $orientation);
        $name = 'snow-'.Str::random(32).'.jpg';
        ob_start();
        imagejpeg($image, null, 82);
        Storage::put('public/uploads/'.$name, ob_get_clean());

        return $name;
    }

    private static function load(UploadedFile $file): ?\GdImage
    {
        // opened from the file, so that the upload is not held in memory next to the picture
        $open = ['image/jpeg' => 'imagecreatefromjpeg', 'image/png' => 'imagecreatefrompng', 'image/webp' => 'imagecreatefromwebp'][$file->getMimeType()] ?? null;
        $image = ($open and function_exists($open)) ? @$open($file->getRealPath()) : false;

        return $image === false ? null : $image;
    }

    /**
     * EXIF orientation 1-8: how the camera was held. Lost when the photo is saved again, so applied first.
     */
    private static function upright(\GdImage $image, int $orientation): \GdImage
    {
        // mirrored ones are flipped first: 5 is a flip and a quarter turn clockwise, 7 the other diagonal
        if (in_array($orientation, [4, 5], true)) {
            imageflip($image, IMG_FLIP_VERTICAL);
        } elseif (in_array($orientation, [2, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        // imagerotate() turns counter-clockwise
        $angle = match ($orientation) {
            3 => 180,
            5, 6, 7 => 270,
            8 => 90,
            default => 0,
        };
        if ($angle) {
            $rotated = imagerotate($image, $angle, 0);
            if ($rotated !== false) {
                $image = $rotated;
            }
        }

        return $image;
    }
}
