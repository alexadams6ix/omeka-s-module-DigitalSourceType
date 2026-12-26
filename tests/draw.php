<?php

/**
 * Draws small pictures and puts a note into most of them, for the test inside Omeka S.
 * php tests/draw.php <folder>
 */

declare(strict_types=1);

require __DIR__ . '/pictures.php';

function drawn(callable $write, int $red, int $green, int $blue): string
{
    $image = imagecreatetruecolor(900, 600);
    imagefilledrectangle($image, 0, 0, 900, 600, imagecolorallocate($image, $red, $green, $blue));
    imagefilledellipse($image, 640, 220, 260, 260, imagecolorallocate($image, 255, 226, 170));
    imagefilledrectangle($image, 0, 430, 900, 600, imagecolorallocate($image, $red >> 1, $green >> 1, $blue >> 1));
    ob_start();
    $write($image);

    return ob_get_clean();
}

function notedPng(string $picture, string ...$chunks): string
{
    // The notes go behind the first chunk, which has 25 bytes.
    return substr($picture, 0, 33) . implode('', $chunks) . substr($picture, 33);
}

function notedJpeg(string $picture, string ...$segments): string
{
    return "\xFF\xD8" . implode('', $segments) . substr($picture, 2);
}

$iptc = fn (string $term) => xmp('Iptc4xmpExt:DigitalSourceType="' . SOURCE . $term . '"');
$settings = 'a red fox\nSteps: 20, Sampler: Euler a, CFG scale: 7, Seed: 1, Denoising strength: 0.4';
$png = drawn('imagepng', 52, 78, 128);
$jpeg = drawn('imagejpeg', 150, 74, 66);

foreach ([
    'made-with-ai.png' => notedPng($png, chunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . $iptc('trainedAlgorithmicMedia'))),
    'signed.jpg' => notedJpeg($jpeg, segment(0xEB, 'JP' . pack('nN', 1, 1) . credentials('trainedAlgorithmicMedia'))),
    'changed-with-ai.png' => notedPng($png, chunk('tEXt', "parameters\0$settings")),
    'negative.tif' => tiff([700 => $iptc('negativeFilm')]),
    'says-nothing.jpg' => $jpeg,
    'cut-off.png' => substr(notedPng($png, chunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . $iptc('print'))), 0, 150),
] as $name => $bytes) {
    file_put_contents("$argv[1]/$name", $bytes);
}
