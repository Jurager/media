<?php

namespace Jurager\Media\Tests\Feature;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Jurager\Media\Conversions\Conversion;
use Jurager\Media\Enums\ConversionStatus;
use Jurager\Media\Jobs\PerformConversionsJob;
use Jurager\Media\Support\ConverterRegistry;
use Jurager\Media\Support\PathGenerator;
use Jurager\Media\Tests\Fixtures\Product;
use Jurager\Media\Tests\TestCase;
use League\Flysystem\UnableToWriteFile;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class MediaStorageFailureTest extends TestCase
{
    public static function failedWrites(): array
    {
        return [
            'the disk returns false' => [false],
            'the disk throws' => [true],
        ];
    }

    #[DataProvider('failedWrites')]
    public function test_an_upload_that_is_not_written_leaves_no_media(bool $throws): void
    {
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('deleteDirectory')->andReturnTrue();
        $put = $disk->shouldReceive('put');
        $throws ? $put->andThrow(UnableToWriteFile::atLocation('photo.txt')) : $put->andReturnFalse();
        Storage::set('local', $disk);

        $this->assertThrows(
            fn () => Product::create()->addMedia(UploadedFile::fake()->createWithContent('photo.txt', 'photo'))->toMediaCollection('gallery'),
            RuntimeException::class,
        );

        $this->assertDatabaseCount('media', 0);
    }

    public function test_a_conversion_that_is_not_written_is_marked_failed(): void
    {
        Storage::fake('local');
        $media = Product::create()->addMedia(UploadedFile::fake()->image('photo.png', 20, 20))->toMediaCollection('gallery');
        $media->conversions()->create(['name' => 'thumb', 'disk' => 'local']);

        $disk = Mockery::mock(Storage::disk('local'));
        $disk->shouldReceive('put')->andReturnFalse();
        Storage::set('local', $disk);

        $job = new PerformConversionsJob($media, [(new Conversion('thumb'))->contain(10, 10)->format('webp')]);

        $this->assertThrows(fn () => $job->handle(app(ConverterRegistry::class), app(PathGenerator::class)), RuntimeException::class);

        $conversion = $media->conversions()->sole();
        $this->assertSame(ConversionStatus::Failed, $conversion->status);
        $this->assertStringContainsString('Unable to write', $conversion->error_message);
    }
}
