<?php

declare(strict_types=1);

use Elegantly\Media\Database\Factories\MediaFactory;
use Elegantly\Media\Helpers\Dimension;
use Elegantly\Media\Helpers\Image;
use Elegantly\Media\Models\Media;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Storage;

function createTempImageFile(string $contents, string $suffix = ''): string
{
    $path = tempnam(sys_get_temp_dir(), 'laravel-media-img-');

    if ($path === false) {
        throw new RuntimeException('Failed to create temporary file.');
    }

    if ($suffix !== '') {
        $renamed = $path.$suffix;
        rename($path, $renamed);
        $path = $renamed;
    }

    file_put_contents($path, $contents);

    return $path;
}

function createJpegWithExifOrientation(int $width, int $height, int $orientation): string
{
    $gd = imagecreatetruecolor($width, $height);

    if ($gd === false) {
        throw new RuntimeException('Failed to create GD image.');
    }

    ob_start();
    imagejpeg($gd, null, 90);
    $jpeg = (string) ob_get_clean();

    // Minimal valid TIFF header (little-endian) + 1 IFD0 entry: Orientation (tag 0x0112, SHORT, count 1).
    $tiff = 'II'
        .pack('v', 42)
        .pack('V', 8)
        .pack('v', 1)
        .pack('vvVV', 0x0112, 3, 1, $orientation)
        .pack('V', 0);

    $exifPayload = "Exif\0\0".$tiff;
    $app1 = "\xFF\xE1".pack('n', strlen($exifPayload) + 2).$exifPayload;

    return createTempImageFile(substr($jpeg, 0, 2).$app1.substr($jpeg, 2), '.jpg');
}

it('reads dimensions of raster images', function () {
    expect(Image::dimension($this->getTestFile('images/1.jpg')))
        ->toBeInstanceOf(Dimension::class)
        ->width->toBe(279)
        ->height->toBe(279);

    expect(Image::dimension($this->getTestFile('images/800x900.png')))
        ->toBeInstanceOf(Dimension::class)
        ->width->toBe(800)
        ->height->toBe(900);

    expect(Image::dimension($this->getTestFile('images/240x183.gif')))
        ->toBeInstanceOf(Dimension::class)
        ->width->toBe(240)
        ->height->toBe(183);

    if (function_exists('imagewebp')) {
        $gd = imagecreatetruecolor(64, 36);
        if ($gd !== false) {
            ob_start();
            imagewebp($gd);
            $webp = (string) ob_get_clean();
            $path = createTempImageFile($webp, '.webp');

            try {
                expect(Image::dimension($path))
                    ->toBeInstanceOf(Dimension::class)
                    ->width->toBe(64)
                    ->height->toBe(36);
            } finally {
                @unlink($path);
            }
        }
    }
});

it('respects EXIF orientation when reading JPEG dimensions', function (int $orientation, int $expectedWidth, int $expectedHeight) {
    $path = createJpegWithExifOrientation(40, 20, $orientation);

    try {
        $dimension = Image::dimension($path);

        expect($dimension)
            ->toBeInstanceOf(Dimension::class)
            ->width->toBe($expectedWidth)
            ->height->toBe($expectedHeight);
    } finally {
        @unlink($path);
    }
})->with([
    'normal (1)' => [1, 40, 20],
    'rotated 180 (3)' => [3, 40, 20],
    'transpose (5)' => [5, 20, 40],
    'rotated 90 cw (6)' => [6, 20, 40],
    'transverse (7)' => [7, 20, 40],
    'rotated 270 cw (8)' => [8, 20, 40],
]);

it('reads dimensions of SVG files without relying on Imagick or GD', function (string $svg, int|float $expectedWidth, int|float $expectedHeight, string $suffix = '.svg') {
    $path = createTempImageFile($svg, $suffix);

    try {
        $dimension = Image::dimension($path);

        expect($dimension)
            ->toBeInstanceOf(Dimension::class)
            ->width->toBe($expectedWidth)
            ->height->toBe($expectedHeight);
    } finally {
        @unlink($path);
    }
})->with([
    'explicit width and height with viewBox' => [
        '<svg width="136" height="43" viewBox="0 0 843 225" fill="none" xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>',
        136,
        43,
    ],
    'viewBox only with xml declaration' => [
        '<?xml version="1.0" encoding="UTF-8"?><svg id="_Layer_1" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32"/></svg>',
        32,
        32,
    ],
    'percentage width and height falls back to viewBox' => [
        '<svg width="100%" height="100%" viewBox="0 0 800 600" xmlns="http://www.w3.org/2000/svg"></svg>',
        800,
        600,
    ],
    'negative viewBox origin with commas' => [
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-10, -20, 64, 32"></svg>',
        64,
        32,
    ],
    'width only derives height from viewBox' => [
        '<svg width="200" viewBox="0 0 100 50" xmlns="http://www.w3.org/2000/svg"></svg>',
        200,
        100,
    ],
    'height only derives width from viewBox' => [
        '<svg height="100" viewBox="0 0 100 50" xmlns="http://www.w3.org/2000/svg"></svg>',
        200,
        100,
    ],
    'px units and decimals' => [
        '<svg width="32.5px" height="16.25px" xmlns="http://www.w3.org/2000/svg"></svg>',
        32.5,
        16.25,
    ],
    'absolute CSS units (in)' => [
        '<svg width="2in" height="1in" xmlns="http://www.w3.org/2000/svg"></svg>',
        192,
        96,
    ],
    'temp SVG file without extension' => [
        '<svg width="32" height="32" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg"></svg>',
        32,
        32,
        '',
    ],
    'SVG filename with URI-special characters' => [
        '<svg width="48" height="24" xmlns="http://www.w3.org/2000/svg"></svg>',
        48,
        24,
        '#icon%20test.svg',
    ],
    'large SVG exceeding header read buffer' => [
        '<?xml version="1.0"?><svg width="136" height="43" viewBox="0 0 843 225" xmlns="http://www.w3.org/2000/svg"><path d="'.str_repeat('M0 0 ', 70000).'"/></svg>',
        136,
        43,
    ],
]);

it('returns null instead of throwing for dimensionless SVG, corrupt images, or missing files', function (string $contents, string $suffix) {
    $path = createTempImageFile($contents, $suffix);

    try {
        expect(Image::dimension($path))->toBeNull();
    } finally {
        @unlink($path);
    }
})->with([
    'SVG without width, height, or viewBox' => [
        '<svg xmlns="http://www.w3.org/2000/svg"><circle r="10"/></svg>',
        '.svg',
    ],
    'SVG with zero dimensions' => [
        '<svg width="0" height="0" viewBox="0 0 0 0" xmlns="http://www.w3.org/2000/svg"></svg>',
        '.svg',
    ],
    'malformed SVG' => [
        '<svg width="32" height="32" xmlns="http://www.w3.org/2000/svg"',
        '.svg',
    ],
    'corrupt PNG bytes' => [
        "\x89PNG\r\n\x1a\nnot-a-valid-png",
        '.png',
    ],
]);

it('returns null for a missing file path', function () {
    expect(Image::dimension(sys_get_temp_dir().'/nonexistent-'.uniqid().'.svg'))->toBeNull();
});

it('stores a viewBox-only SVG without reporting any exception', function () {
    $reported = [];
    $handler = app(ExceptionHandler::class);
    $spy = new class($handler, $reported) implements ExceptionHandler
    {
        /** @param array<int, Throwable> $reported */
        public function __construct(
            private readonly ExceptionHandler $inner,
            public array &$reported,
        ) {}

        public function report(Throwable $e): void
        {
            $this->reported[] = $e;
            $this->inner->report($e);
        }

        public function shouldReport(Throwable $e): bool
        {
            return $this->inner->shouldReport($e);
        }

        public function render($request, Throwable $e)
        {
            return $this->inner->render($request, $e);
        }

        public function renderForConsole($output, Throwable $e): void
        {
            $this->inner->renderForConsole($output, $e);
        }
    };
    app()->instance(ExceptionHandler::class, $spy);

    Storage::fake('media');

    $path = createTempImageFile(
        '<?xml version="1.0" encoding="UTF-8"?><svg id="_Layer_1" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32"/></svg>',
        '.svg',
    );

    try {
        /** @var Media $media */
        $media = MediaFactory::new()->make();
        $media->storeFile(file: $path, disk: 'media');

        expect($reported)->toBe([])
            ->and($media->mime_type)->toBe('image/svg+xml')
            ->and($media->width)->toBe(32)
            ->and($media->height)->toBe(32)
            ->and($media->aspect_ratio)->toBe(1.0);
    } finally {
        @unlink($path);
    }
});
