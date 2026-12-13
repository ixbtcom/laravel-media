<?php

declare(strict_types=1);

namespace Elegantly\Media\Helpers;

use Elegantly\Media\Helpers\Contracts\HasDimension;
use Imagick;
use ImagickException;
use XMLReader;

class Image implements HasDimension
{
    private const SVG_HEADER_MAX_BYTES = 262144;

    public static function dimension(string $path): ?Dimension
    {
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $mime = File::mimeType($path);

        if (self::isSvg($path, $mime)) {
            return self::svgDimension($path);
        }

        return self::rasterDimension($path) ?? self::imagickDimension($path);
    }

    private static function isSvg(string $path, ?string $mime): bool
    {
        if ($mime === 'image/svg+xml' || $mime === 'image/svg') {
            return true;
        }

        if ($mime !== null && str_starts_with($mime, 'image/')) {
            return false;
        }

        return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'svg';
    }

    private static function rasterDimension(string $path): ?Dimension
    {
        $info = @getimagesize($path);

        if (! is_array($info)) {
            return null;
        }

        $width = $info[0];
        $height = $info[1];

        if ($width <= 0 || $height <= 0) {
            return null;
        }

        if (self::isRotated90Or270($path, $info[2])) {
            return new Dimension(width: $height, height: $width);
        }

        return new Dimension(width: $width, height: $height);
    }

    private static function isRotated90Or270(string $path, int $imageType): bool
    {
        if (! function_exists('exif_read_data')) {
            return false;
        }

        if (! in_array($imageType, [IMAGETYPE_JPEG, IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM], true)) {
            return false;
        }

        $exif = @exif_read_data($path, 'IFD0');

        if (! is_array($exif)) {
            return false;
        }

        $orientation = $exif['Orientation'] ?? null;

        return is_numeric($orientation) && in_array((int) $orientation, [5, 6, 7, 8], true);
    }

    private static function svgDimension(string $path): ?Dimension
    {
        if (! class_exists(XMLReader::class)) {
            return null;
        }

        $contents = @file_get_contents($path, false, null, 0, self::SVG_HEADER_MAX_BYTES);

        if (! is_string($contents) || trim($contents) === '') {
            return null;
        }

        $reader = new XMLReader;

        if (! @$reader->XML($contents, null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return null;
        }

        try {
            while (@$reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }

                if (strtolower($reader->localName) !== 'svg') {
                    return null;
                }

                $width = self::parseSvgLength($reader->getAttribute('width'));
                $height = self::parseSvgLength($reader->getAttribute('height'));
                [$viewBoxWidth, $viewBoxHeight] = self::parseSvgViewBox(
                    $reader->getAttribute('viewBox') ?? $reader->getAttribute('viewbox')
                );

                if ($width !== null && $height !== null) {
                    return new Dimension(width: $width, height: $height);
                }

                if ($viewBoxWidth !== null && $viewBoxHeight !== null) {
                    if ($width !== null) {
                        $derivedHeight = self::normalizePositiveNumber((float) $width * ((float) $viewBoxHeight / (float) $viewBoxWidth));

                        return $derivedHeight !== null ? new Dimension(width: $width, height: $derivedHeight) : null;
                    }

                    if ($height !== null) {
                        $derivedWidth = self::normalizePositiveNumber((float) $height * ((float) $viewBoxWidth / (float) $viewBoxHeight));

                        return $derivedWidth !== null ? new Dimension(width: $derivedWidth, height: $height) : null;
                    }

                    return new Dimension(width: $viewBoxWidth, height: $viewBoxHeight);
                }

                return null;
            }
        } finally {
            $reader->close();
        }

        return null;
    }

    private static function parseSvgLength(?string $value): int|float|null
    {
        if ($value === null) {
            return null;
        }

        if (! preg_match('/^\s*\+?((?:\d+(?:\.\d+)?|\.\d+)(?:e[+-]?\d+)?)\s*(px|pt|pc|in|cm|mm|q)?\s*$/i', $value, $matches)) {
            return null;
        }

        $number = (float) $matches[1];
        $unit = strtolower($matches[2] ?? '');

        $px = match ($unit) {
            '', 'px' => $number,
            'in' => $number * 96.0,
            'cm' => $number * (96.0 / 2.54),
            'mm' => $number * (96.0 / 25.4),
            'pt' => $number * (96.0 / 72.0),
            'pc' => $number * 16.0,
            'q' => $number * (96.0 / 101.6),
            default => null,
        };

        return $px !== null ? self::normalizePositiveNumber($px) : null;
    }

    /**
     * @return array{0: int|float|null, 1: int|float|null}
     */
    private static function parseSvgViewBox(?string $value): array
    {
        if ($value === null) {
            return [null, null];
        }

        $number = '[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:e[+-]?\d+)?';

        if (! preg_match("/^\s*{$number}(?:\s*,\s*|\s+){$number}(?:\s*,\s*|\s+)({$number})(?:\s*,\s*|\s+)({$number})\s*$/i", $value, $matches)) {
            return [null, null];
        }

        $width = self::normalizePositiveNumber((float) $matches[1]);
        $height = self::normalizePositiveNumber((float) $matches[2]);

        if ($width === null || $height === null) {
            return [null, null];
        }

        return [$width, $height];
    }

    private static function normalizePositiveNumber(float $value): int|float|null
    {
        if (! is_finite($value) || $value <= 0.0) {
            return null;
        }

        if (fmod($value, 1.0) === 0.0 && $value <= PHP_INT_MAX) {
            return (int) $value;
        }

        return $value;
    }

    private static function imagickDimension(string $path): ?Dimension
    {
        if (! class_exists(Imagick::class)) {
            return null;
        }

        $realPath = realpath($path);

        if ($realPath === false) {
            return null;
        }

        $imagick = new Imagick;

        try {
            if (! $imagick->pingImage($realPath)) {
                return null;
            }

            $width = $imagick->getImageWidth();
            $height = $imagick->getImageHeight();

            if ($width <= 0 || $height <= 0) {
                return null;
            }

            if (in_array($imagick->getImageOrientation(), [
                Imagick::ORIENTATION_LEFTTOP,
                Imagick::ORIENTATION_RIGHTTOP,
                Imagick::ORIENTATION_RIGHTBOTTOM,
                Imagick::ORIENTATION_LEFTBOTTOM,
            ], true)) {
                return new Dimension(width: $height, height: $width);
            }

            return new Dimension(width: $width, height: $height);
        } catch (ImagickException) {
            return null;
        } finally {
            $imagick->clear();
        }
    }
}
