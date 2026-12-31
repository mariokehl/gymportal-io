<?php

namespace App\Services;

use App\Models\Gym;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Renders the images an Apple Wallet pass has to bring along.
 *
 * Works with the uploaded logo only. The app icon is an arbitrary URL entered
 * by the operator, which the server must not fetch (SSRF).
 */
class WalletPassImageService
{
    private const LOGO_POINTS = 50;

    private const ICON_POINTS = 29;

    /**
     * Drawn larger and scaled down, since GD does not smooth the circle.
     */
    private const OVERSAMPLING = 4;

    /**
     * Larger uploads would take too much memory once decoded.
     */
    private const MAX_SOURCE_PIXELS = 16_000_000;

    private const FONT = 'vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf';

    /**
     * @return array<string, string> PNG contents by file name
     */
    public function appleImages(Gym $gym): array
    {
        $source = $this->uploadedLogo($gym);
        $images = [];

        foreach ([1 => '', 2 => '@2x', 3 => '@3x'] as $scale => $suffix) {
            $images["logo{$suffix}.png"] = $this->render($gym, $source, self::LOGO_POINTS * $scale, true);
            // iOS rounds the corners of the icon itself.
            $images["icon{$suffix}.png"] = $this->render($gym, $source, self::ICON_POINTS * $scale, false);
        }

        return $images;
    }

    private function uploadedLogo(Gym $gym): ?GdImage
    {
        if (! $gym->logo_path || str_starts_with($gym->logo_path, 'http')) {
            return null;
        }

        $contents = Storage::disk('public')->get($gym->logo_path);
        $size = $contents ? @getimagesizefromstring($contents) : false;

        if (! $size || $size[0] * $size[1] > self::MAX_SOURCE_PIXELS) {
            return null;
        }

        $image = @imagecreatefromstring($contents);
        if (! $image) {
            return null;
        }

        imagepalettetotruecolor($image);

        return $image;
    }

    private function render(Gym $gym, ?GdImage $source, int $size, bool $circle): string
    {
        $large = $size * self::OVERSAMPLING;
        $canvas = $this->transparentCanvas($large);
        $fill = $this->color($canvas, $gym->background_color ?: '#ffffff');

        imagealphablending($canvas, true);
        if ($circle) {
            imagefilledellipse($canvas, intdiv($large, 2), intdiv($large, 2), $large - 1, $large - 1, $fill);
        } else {
            imagefilledrectangle($canvas, 0, 0, $large, $large, $fill);
        }

        if ($source) {
            $this->drawLogo($canvas, $source, $large, $circle);
        } else {
            $this->drawInitial($canvas, $gym, $large);
        }

        $image = $this->transparentCanvas($size);
        imagecopyresampled($image, $canvas, 0, 0, 0, 0, $size, $size, $large, $large);

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function drawLogo(GdImage $canvas, GdImage $source, int $size, bool $circle): void
    {
        $width = imagesx($source);
        $height = imagesy($source);

        // Inside the circle the corners of the logo must not stick out.
        $scale = $size * 0.92 / ($circle ? hypot($width, $height) : max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        imagecopyresampled(
            $canvas,
            $source,
            intdiv($size - $targetWidth, 2),
            intdiv($size - $targetHeight, 2),
            0,
            0,
            $targetWidth,
            $targetHeight,
            $width,
            $height
        );
    }

    private function drawInitial(GdImage $canvas, Gym $gym, int $size): void
    {
        $font = base_path(self::FONT);
        if (! is_file($font)) {
            return;
        }

        $initial = Str::upper(Str::substr($gym->name, 0, 1));
        $fontSize = $size * 0.4;
        $box = imagettfbbox($fontSize, 0, $font, $initial);

        imagettftext(
            $canvas,
            $fontSize,
            0,
            (int) round(($size - $box[2] - $box[0]) / 2),
            (int) round(($size - $box[7] - $box[1]) / 2),
            $this->color($canvas, $gym->primary_color ?: '#1f2937'),
            $font,
            $initial
        );
    }

    private function transparentCanvas(int $size): GdImage
    {
        $canvas = imagecreatetruecolor($size, $size);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 255, 255, 255, 127));

        return $canvas;
    }

    private function color(GdImage $image, string $hex): int
    {
        [$red, $green, $blue] = sscanf($hex, '#%02x%02x%02x');

        return imagecolorallocate($image, (int) $red, (int) $green, (int) $blue);
    }
}
