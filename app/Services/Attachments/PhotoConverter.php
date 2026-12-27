<?php

namespace App\Services\Attachments;

use GdImage;

/**
 * Makes the JPEG that is kept of an uploaded photo: the right way up, no
 * larger than config/attachments.php says, and drawn anew, so nothing else in
 * the file (where and with what it was taken) is kept.
 */
final class PhotoConverter
{
    /**
     * @return string|null null when it is no readable JPEG, PNG or WebP, or has too many pixels to open
     */
    public function toJpeg(string $path): ?string
    {
        // Read from the header, before the pixels take any memory.
        [$width, $height, $type] = @getimagesize($path) ?: [0, 0, null];
        if ($width < 1 || $height < 1 || $width * $height > config()->integer('attachments.photo.max_pixels')) {
            return null;
        }
        $source = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
            default => false,
        };
        if ($source === false) {
            return null;
        }

        $photo = $this->fit($source, $width, $height);
        unset($source);
        if ($type === IMAGETYPE_JPEG) {
            $photo = $this->upright($photo, (int) ((@exif_read_data($path) ?: [])['Orientation'] ?? 1));
        }

        ob_start();
        imagejpeg($photo, null, config()->integer('attachments.photo.quality'));

        return (string) ob_get_clean();
    }

    /**
     * On white, as a JPEG has no transparency.
     */
    private function fit(GdImage $source, int $width, int $height): GdImage
    {
        $scale = min(1, config()->integer('attachments.photo.long_side') / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $photo = imagecreatetruecolor($newWidth, $newHeight);
        imagefill($photo, 0, 0, 0xFFFFFF);
        imagecopyresampled($photo, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $photo;
    }

    /**
     * @param  int  $orientation  EXIF: 1 upright, 3, 6 and 8 turned, 2, 4, 5 and 7 mirrored as well
     */
    private function upright(GdImage $photo, int $orientation): GdImage
    {
        $degrees = match ($orientation) {
            3 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };
        if ($degrees !== 0) {
            $photo = imagerotate($photo, $degrees, 0) ?: $photo;
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($photo, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        return $photo;
    }
}
