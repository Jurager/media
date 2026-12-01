<?php

namespace Jurager\Media\Processors;

use Intervention\Image\Exceptions\DecoderException;
use Jurager\Media\Contracts\FileProcessor;
use Jurager\Media\Support\ImageManagerFactory;

class BitmapImageProcessor implements FileProcessor
{
    public function process(string $filePath, string $mimeType): ProcessResult
    {
        // GIF carries no EXIF, and re-encoding it — especially with the GD driver,
        // which reads a single frame — would flatten animation. Never re-encode it.
        $isGif = str_contains($mimeType, 'gif');

        if (config('media.strip_exif', true) && ! $isGif) {
            $filePath = $this->stripExif($filePath, $mimeType);
        }

        return new ProcessResult($filePath, $this->extractProperties($filePath));
    }

    private function extractProperties(string $filePath): array
    {
        $size = @getimagesize($filePath);

        if ($size === false) {
            return [];
        }

        return ['width' => $size[0], 'height' => $size[1]];
    }

    private function stripExif(string $filePath, string $mimeType): string
    {
        if ($mimeType === 'image/jpeg' && config('media.image_driver', 'gd') !== 'imagick') {
            return $this->stripJpegExif($filePath);
        }

        $image = ImageManagerFactory::make()->read($filePath);

        $encoded = match (true) {
            str_contains($mimeType, 'png') => $image->toPng(),
            str_contains($mimeType, 'gif') => $image->toGif(),
            str_contains($mimeType, 'webp') => $image->toWebp(90),
            str_contains($mimeType, 'avif') => $image->toAvif(90),
            default => $image->toJpeg(95),
        };

        $tmpFile = tempnam(sys_get_temp_dir(), 'jurager_media_exif_');
        file_put_contents($tmpFile, (string) $encoded);

        return $tmpFile;
    }

    /** Intervention holds up to four bitmaps for a rotated JPEG; this holds two and writes the same bytes. */
    private function stripJpegExif(string $filePath): string
    {
        $image = @imagecreatefromjpeg($filePath);

        if ($image === false) {
            throw new DecoderException('Unable to decode input');
        }

        $orientation = function_exists('exif_read_data')
            ? @exif_read_data($filePath, null, true)['IFD0']['Orientation'] ?? 1
            : 1;

        // imagerotate() turns counterclockwise
        [$angle, $flip] = match ($orientation) {
            2 => [0, IMG_FLIP_HORIZONTAL],
            3 => [0, IMG_FLIP_BOTH],
            4 => [0, IMG_FLIP_VERTICAL],
            5 => [270, IMG_FLIP_HORIZONTAL],
            6 => [270, null],
            7 => [90, IMG_FLIP_HORIZONTAL],
            8 => [90, null],
            default => [0, null],
        };

        if ($angle !== 0) {
            [$horizontal, $vertical] = imageresolution($image);

            $image = imagerotate($image, $angle, 0);
            imageresolution($image, $horizontal, $vertical);
        }

        if ($flip !== null) {
            imageflip($image, $flip);
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'jurager_media_exif_');
        imagejpeg($image, $tmpFile, 95);

        return $tmpFile;
    }
}
