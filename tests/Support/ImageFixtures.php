<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

/** Small valid image uploads for tests that must not require the GD extension. */
final class ImageFixtures
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/8ioAAAAASUVORK5CYII=';

    public static function png(string $name = 'photo.png'): UploadedFile
    {
        $contents = base64_decode(self::PNG, true) ?: throw new \LogicException('Invalid PNG fixture.');

        return UploadedFile::fake()->createWithContent($name, $contents);
    }
}
