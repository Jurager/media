<?php

namespace Jurager\Media\Tests\Feature;

use GdImage;
use Intervention\Image\Exceptions\DecoderException;
use Jurager\Media\Processors\BitmapImageProcessor;
use Jurager\Media\Processors\ProcessResult;
use Jurager\Media\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class BitmapImageProcessorTest extends TestCase
{
    private const array RED = [255, 0, 0];

    private const array GREEN = [0, 255, 0];

    private const array BLUE = [0, 0, 255];

    private const array WHITE = [255, 255, 255];

    private array $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', array_filter(array_unique($this->files), 'is_file'));

        parent::tearDown();
    }

    #[DataProvider('orientations')]
    public function test_exif_orientation_is_applied_before_exif_is_stripped(int $orientation, array $size, array $quadrants): void
    {
        $path = $this->jpegWithOrientation($orientation);

        $result = $this->process($path, 'image/jpeg');
        $image = imagecreatefromjpeg($result->path);
        [$width, $height] = $size;

        $this->assertSame([$width, $height], [imagesx($image), imagesy($image)]);
        $this->assertSame(['width' => $width, 'height' => $height], $result->properties);
        $this->assertArrayNotHasKey('Orientation', exif_read_data($result->path));

        foreach ([[1, 1], [3, 1], [1, 3], [3, 3]] as $index => [$column, $row]) {
            $color = imagecolorsforindex($image, imagecolorat($image, intdiv($width * $column, 4), intdiv($height * $row, 4)));

            $this->assertEqualsWithDelta($quadrants[$index], [$color['red'], $color['green'], $color['blue']], 20);
        }
    }

    /** Displayed quadrants (top left, top right, bottom left, bottom right) of a red, green, blue, white source. */
    public static function orientations(): array
    {
        return [
            'as stored' => [1, [64, 32], [self::RED, self::GREEN, self::BLUE, self::WHITE]],
            'mirrored' => [2, [64, 32], [self::GREEN, self::RED, self::WHITE, self::BLUE]],
            'upside down' => [3, [64, 32], [self::WHITE, self::BLUE, self::GREEN, self::RED]],
            'flipped' => [4, [64, 32], [self::BLUE, self::WHITE, self::RED, self::GREEN]],
            'transposed' => [5, [32, 64], [self::RED, self::BLUE, self::GREEN, self::WHITE]],
            'rotated clockwise' => [6, [32, 64], [self::BLUE, self::RED, self::WHITE, self::GREEN]],
            'transversed' => [7, [32, 64], [self::WHITE, self::GREEN, self::BLUE, self::RED]],
            'rotated counterclockwise' => [8, [32, 64], [self::GREEN, self::WHITE, self::RED, self::BLUE]],
        ];
    }

    public function test_undecodable_image_is_rejected_without_leaving_a_temp_file(): void
    {
        $path = $this->tempFile();
        file_put_contents($path, str_repeat('not an image', 10));
        $before = glob(sys_get_temp_dir().'/jurager_media_exif_*');

        try {
            $this->process($path, 'image/jpeg');
            $this->fail('A broken file must not be accepted.');
        } catch (DecoderException) {
            $this->assertSame($before, glob(sys_get_temp_dir().'/jurager_media_exif_*'));
        }
    }

    public function test_file_is_left_as_is_when_stripping_is_disabled(): void
    {
        config(['media.strip_exif' => false]);
        $path = $this->jpegWithOrientation(6);

        $result = $this->process($path, 'image/jpeg');

        $this->assertSame($path, $result->path);
        $this->assertSame(['width' => 64, 'height' => 32], $result->properties);
    }

    private function process(string $path, string $mimeType): ProcessResult
    {
        $result = (new BitmapImageProcessor)->process($path, $mimeType);
        $this->files[] = $result->path;

        return $result;
    }

    /** A 64x32 JPEG with four colored quadrants and the orientation tag a phone camera writes. */
    private function jpegWithOrientation(int $orientation): string
    {
        $source = imagecreatetruecolor(64, 32);

        foreach ([[0, 0, self::RED], [32, 0, self::GREEN], [0, 16, self::BLUE], [32, 16, self::WHITE]] as [$x, $y, $rgb]) {
            imagefilledrectangle($source, $x, $y, $x + 31, $y + 15, imagecolorallocate($source, ...$rgb));
        }

        $path = $this->store($source, 'imagejpeg');
        $jpeg = file_get_contents($path);
        $exif = "Exif\0\0II".pack('vVv', 42, 8, 1).pack('vvVvvV', 0x0112, 3, 1, $orientation, 0, 0);

        file_put_contents($path, substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2));

        return $path;
    }

    private function store(GdImage $image, string $writer): string
    {
        $path = $this->tempFile();
        $writer($image, $path);

        return $path;
    }

    private function tempFile(): string
    {
        return $this->files[] = tempnam(sys_get_temp_dir(), 'media_test_');
    }
}
