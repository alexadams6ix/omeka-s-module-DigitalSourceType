<?php

declare(strict_types=1);

/**
 * Small picture files that hold nothing but notes, built byte by byte.
 */

const SOURCE = 'http://cv.iptc.org/newscodes/digitalsourcetype/';

/** A record of Content Credentials with one step for each source type, in CBOR as programs write it. */
function credentials(string ...$sourceTypes): string
{
    $steps = '';
    foreach ($sourceTypes as $sourceType) {
        $link = SOURCE . $sourceType;
        // The next key starts with a byte that is a letter as well.
        $steps .= "\x71digitalSourceType\x78" . chr(strlen($link)) . $link . "\x6dsoftwareAgent\x64Test";
    }

    return pack('N', 8 + strlen($steps)) . 'jumb' . $steps;
}

function xmp(string $attributes = '', string $properties = ''): string
{
    return '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
        . '<rdf:Description rdf:about="" xmlns:Iptc4xmpExt="http://iptc.org/std/Iptc4xmpExt/2008-02-29/"'
        . " xmlns:TC260=\"http://www.tc260.org.cn/ns/AIGC/1.0/\" $attributes>$properties</rdf:Description></rdf:RDF></x:xmpmeta>";
}

function segment(int $marker, string $note): string
{
    return "\xFF" . chr($marker) . pack('n', strlen($note) + 2) . $note;
}

function jpeg(string ...$segments): string
{
    return "\xFF\xD8" . segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0") . implode('', $segments) . "\xFF\xDA\0\2pixels\xFF\xD9";
}

/** Content Credentials in a JPEG are cut into pieces, and each repeats the head of the box. */
function jpegWithCredentials(string $box, int $size): string
{
    $pieces = [];
    foreach (str_split(substr($box, 8), $size) as $number => $piece) {
        $pieces[] = segment(0xEB, 'JP' . pack('nN', 1, $number + 1) . substr($box, 0, 8) . $piece);
    }

    return jpeg(...$pieces);
}

function chunk(string $kind, string $note): string
{
    return pack('N', strlen($note)) . $kind . $note . pack('N', crc32($kind . $note));
}

function png(string ...$chunks): string
{
    return "\x89PNG\r\n\x1A\n" . chunk('IHDR', str_repeat("\0", 13)) . implode('', $chunks) . chunk('IDAT', 'pixels') . chunk('IEND', '');
}

function webp(string $kind, string $note): string
{
    $chunks = 'VP8 ' . pack('V', 5) . "pixel\0" . $kind . pack('V', strlen($note)) . $note . (strlen($note) % 2 ? "\0" : '');

    return 'RIFF' . pack('V', 4 + strlen($chunks)) . 'WEBP' . $chunks;
}

function box(string $kind, string $content): string
{
    return pack('N', 8 + strlen($content)) . $kind . $content;
}

function avif(string ...$boxes): string
{
    return box('ftyp', 'avif' . "\0\0\0\0" . 'mif1') . implode('', $boxes) . box('mdat', 'pixels');
}

/** @param array<int, string> $notes by tag, in the order of bytes that Macs or PCs began with */
function tiff(array $notes, bool $mac = false): string
{
    [$short, $long] = $mac ? ['n', 'N'] : ['v', 'V'];
    $index = pack($short, count($notes) + 1) . pack("$short$short$long$long", 256, 4, 1, 1);
    $data = '';
    $start = 8 + 2 + 12 * (count($notes) + 1) + 4;
    foreach ($notes as $tag => $note) {
        $index .= pack("$short$short$long$long", $tag, 1, strlen($note), $start + strlen($data));
        $data .= $note;
    }

    return ($mac ? "MM\0*" : "II*\0") . pack($long, 8) . $index . pack($long, 0) . $data;
}

/** The way ImageMagick keeps a note in a PNG file. */
function rawProfile(string $name, string $note): string
{
    $digits = chunk_split(bin2hex($note), 72, "\n");

    return chunk('zTXt', "Raw profile type $name\0\0" . gzcompress("\n$name\n" . sprintf('%8d', strlen($note)) . "\n$digits"));
}
