<?php

declare(strict_types=1);

namespace DigitalSourceType\Tests;

use DigitalSourceType\SourceType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/pictures.php';
require_once __DIR__ . '/../src/PictureNotes.php';
require_once __DIR__ . '/../src/SourceType.php';

final class SourceTypeTest extends TestCase
{
    private const C2PA_BOX = "\xD8\xFE\xC3\xD6\x1B\x0E\x48\x3C\x92\x97\x58\x28\x87\x7E\xC4\x81";
    private const SETTINGS = "a red fox\nNegative prompt: blur\nSteps: 20, Sampler: Euler a, CFG scale: 7, Seed: 1";

    private static function read(string $bytes): ?string
    {
        $file = tempnam(sys_get_temp_dir(), 'picture');
        try {
            file_put_contents($file, $bytes);
            $type = SourceType::read($file);

            return $type ? "$type->term, $type->foundIn" : null;
        } finally {
            unlink($file);
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function pictures(): iterable
    {
        $made = credentials('trainedAlgorithmicMedia');
        $note = xmp('Iptc4xmpExt:DigitalSourceType="' . SOURCE . 'trainedAlgorithmicMedia"');
        $exif = fn (string $comment) => "Exif\0\0MM\0*" . $comment;
        $utf16 = fn (string $order) => "UNICODE\0" . mb_convert_encoding(self::SETTINGS, $order, 'UTF-8');
        $adobe = "http://ns.adobe.com/xap/1.0/\0";
        $longer = "http://ns.adobe.com/xmp/extension/\0" . str_repeat('A', 32) . pack('N', strlen($note));

        yield 'JPEG, Content Credentials' => [jpegWithCredentials($made, 60000), 'trainedAlgorithmicMedia, Content Credentials'];
        yield 'JPEG, Content Credentials in many pieces' => [jpegWithCredentials($made, 7), 'trainedAlgorithmicMedia, Content Credentials'];
        yield 'JPEG, IPTC' => [jpeg(segment(0xE1, $adobe . $note)), 'trainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'JPEG, IPTC in the second packet, pieces out of order' => [
            jpeg(
                segment(0xE1, $adobe . xmp()),
                segment(0xE1, $longer . pack('N', 100) . substr($note, 100)),
                segment(0xE1, $longer . pack('N', 0) . substr($note, 0, 100)),
            ),
            'trainedAlgorithmicMedia, IPTC photo metadata',
        ];
        yield 'JPEG, settings as UTF-16BE' => [jpeg(segment(0xE1, $exif($utf16('UTF-16BE')))), 'trainedAlgorithmicMedia, Stable Diffusion settings'];
        yield 'JPEG, settings as UTF-16LE' => [jpeg(segment(0xE1, $exif($utf16('UTF-16LE')))), 'trainedAlgorithmicMedia, Stable Diffusion settings'];
        yield 'JPEG, settings as ASCII' => [jpeg(segment(0xE1, $exif("ASCII\0\0\0" . self::SETTINGS))), 'trainedAlgorithmicMedia, Stable Diffusion settings'];
        yield 'JPEG, label without a name for its letters' => [jpeg(segment(0xE1, $exif('{"AIGC":{"Label":"1"}}'))), 'trainedAlgorithmicMedia, AIGC label'];
        yield 'PNG, Content Credentials' => [png(chunk('caBX', $made)), 'trainedAlgorithmicMedia, Content Credentials'];
        yield 'PNG, IPTC' => [png(chunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0$note")), 'trainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'PNG, IPTC, packed' => [png(chunk('iTXt', "XML:com.adobe.xmp\0\1\0en\0Notiz\0" . gzcompress($note))), 'trainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'PNG, IPTC, written by ImageMagick' => [png(rawProfile('xmp', $note)), 'trainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'PNG, settings, written by ImageMagick' => [png(rawProfile('exif', $exif($utf16('UTF-16BE')))), 'trainedAlgorithmicMedia, Stable Diffusion settings'];
        yield 'PNG, settings' => [png(chunk('tEXt', "parameters\0" . self::SETTINGS)), 'trainedAlgorithmicMedia, Stable Diffusion settings'];
        yield 'PNG, settings, packed' => [png(chunk('zTXt', "parameters\0\0" . gzcompress(self::SETTINGS))), 'trainedAlgorithmicMedia, Stable Diffusion settings'];
        yield 'PNG, settings in EXIF' => [png(chunk('eXIf', "MM\0*" . $utf16('UTF-16BE'))), 'trainedAlgorithmicMedia, Stable Diffusion settings'];
        yield 'PNG, label' => [png(chunk('tEXt', "AIGC\0{\"Label\": \"1\"}")), 'trainedAlgorithmicMedia, AIGC label'];
        yield 'WebP, Content Credentials' => [webp('C2PA', $made), 'trainedAlgorithmicMedia, Content Credentials'];
        yield 'WebP, IPTC' => [webp('XMP ', $note), 'trainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'WebP, settings' => [webp('EXIF', "MM\0*" . $utf16('UTF-16BE')), 'trainedAlgorithmicMedia, Stable Diffusion settings'];
        yield 'TIFF, Content Credentials' => [tiff([52545 => $made]), 'trainedAlgorithmicMedia, Content Credentials'];
        yield 'TIFF, IPTC' => [tiff([700 => $note]), 'trainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'TIFF of a Mac, IPTC' => [tiff([270 => 'a red fox', 700 => $note], true), 'trainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'AVIF, Content Credentials' => [avif(box('uuid', self::C2PA_BOX . "\0\0\0\0manifest\0" . str_repeat("\0", 8) . $made)), 'trainedAlgorithmicMedia, Content Credentials'];
        yield 'AVIF, IPTC' => [avif(box('mdat', "one item$note another")), 'trainedAlgorithmicMedia, IPTC photo metadata'];

        yield 'nothing said' => [jpeg(segment(0xE1, $adobe . xmp())), null];
        yield 'not a picture' => ['Steps: 20, Sampler: Euler a', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('pictures')]
    public function testFindsTheNoteInEveryKindOfFile(string $bytes, ?string $expected): void
    {
        self::assertSame($expected, self::read($bytes));
    }

    /** Warnings count as failures too, see phpunit.xml.dist. */
    #[DataProvider('pictures')]
    public function testReadsNothingWrongInFilesThatAreCutOff(string $bytes, ?string $expected): void
    {
        for ($end = 0; $end <= strlen($bytes); $end++) {
            self::assertContains(self::read(substr($bytes, 0, $end)), [null, $expected]);
        }
    }

    /** @return iterable<array{list<string>, ?string}> */
    public static function steps(): iterable
    {
        yield [['trainedAlgorithmicMedia'], 'trainedAlgorithmicMedia'];
        yield [['trainedAlgorithmicMedia', 'humanEdits'], 'trainedAlgorithmicMedia'];
        yield [['digitalCapture', 'trainedAlgorithmicMedia'], 'compositeWithTrainedAlgorithmicMedia'];
        yield [['compositeSynthetic'], 'compositeSynthetic'];
        yield [['digitalCapture'], 'digitalCapture'];
        yield [['digitalCapture', 'humanEdits', 'algorithmicallyEnhanced'], 'digitalCapture'];
        yield [['humanEdits'], 'humanEdits'];
        yield [['negativeFilm', 'digitalCreation'], null];
        yield [['empty'], null];
        yield [['notInTheList'], null];
    }

    /** @param list<string> $steps */
    #[DataProvider('steps')]
    public function testFindsOneTermForAllSteps(array $steps, ?string $term): void
    {
        $expected = $term ? "$term, Content Credentials" : null;
        self::assertSame($expected, self::read(png(chunk('caBX', credentials(...$steps)))));

        $json = array_map(fn ($word) => '{"digitalSourceType" : "' . SOURCE . $word . '"}', $steps);
        self::assertSame($expected, self::read(png(chunk('caBX', implode(',', $json)))), 'in JSON');
    }

    public function testBelievesAChangeWithAiMoreThanTheNoteOfTheScanner(): void
    {
        $scan = chunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0" . xmp('Iptc4xmpExt:DigitalSourceType="' . SOURCE . 'negativeFilm"'));
        $camera = chunk('caBX', credentials('digitalCapture'));
        $program = chunk('tEXt', "parameters\0" . self::SETTINGS . ', Denoising strength: 0.4');

        self::assertSame('negativeFilm, IPTC photo metadata', self::read(png($scan)));
        self::assertSame('digitalCapture, Content Credentials', self::read(png($camera, $scan)));
        self::assertSame('compositeWithTrainedAlgorithmicMedia, Stable Diffusion settings', self::read(png($camera, $scan, $program)));
    }

    public function testKnowsTheAddressAndTheNameOfTheTerm(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'picture');
        file_put_contents($file, tiff([700 => xmp('Iptc4xmpExt:DigitalSourceType="' . SOURCE . 'negativeFilm"')]));
        $type = SourceType::read($file);
        unlink($file);

        self::assertSame(SOURCE . 'negativeFilm', $type->uri());
        self::assertSame('Digitised from a transparent negative', $type->name());
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function xmpForms(): iterable
    {
        $link = SOURCE . 'compositeWithTrainedAlgorithmicMedia';
        $name = 'Iptc4xmpExt:DigitalSourceType';
        yield 'attribute' => ["$name='$link'", '', 'compositeWithTrainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'element' => ['', "<$name>\n  $link\n</$name>", 'compositeWithTrainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'link' => ['', "<$name rdf:resource='$link'/>", 'compositeWithTrainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'list' => ['', "<$name><rdf:Bag><rdf:li>$link</rdf:li></rdf:Bag></$name>", 'compositeWithTrainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'one word' => ["$name='trainedAlgorithmicMedia'", '', 'trainedAlgorithmicMedia, IPTC photo metadata'];
        yield 'of a picture that this one was made from' => [
            '',
            "<Iptc4xmpExt:From rdf:parseType='Resource'><rdf:Description $name='$link'/></Iptc4xmpExt:From>",
            null,
        ];
        yield 'Chinese label' => ['TC260:AIGC="{&quot;Label&quot;:&quot;1&quot;}"', '', 'trainedAlgorithmicMedia, AIGC label'];
        yield 'Chinese label, a guess' => ['TC260:AIGC="{&quot;Label&quot;:&quot;2&quot;}"', '', null];
    }

    #[DataProvider('xmpForms')]
    public function testReadsEveryFormOfXmp(string $attributes, string $properties, ?string $expected): void
    {
        self::assertSame($expected, self::read(webp('XMP ', xmp($attributes, $properties))));
    }

    public function testRefusesXmpThatDefinesItsOwnWords(): void
    {
        $packet = '<!DOCTYPE x [<!ENTITY a "trainedAlgorithmicMedia">]>' . xmp("Iptc4xmpExt:DigitalSourceType='&a;'");
        self::assertNull(self::read(webp('XMP ', $packet)));
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function programs(): iterable
    {
        $step = fn (string $kind) => "\"1\": {\"inputs\": {}, \"class_type\": \"$kind\"}, ";
        yield 'second pass over a large picture' => ['parameters', self::SETTINGS . ', Denoising strength: 0.4, Hires upscale: 2', 'trainedAlgorithmicMedia, Stable Diffusion settings'];
        yield 'from another picture' => ['parameters', self::SETTINGS . ', Denoising strength: 0.4', 'compositeWithTrainedAlgorithmicMedia, Stable Diffusion settings'];
        yield 'other steps' => ['parameters', 'Steps: wash, dry, fold', null];
        yield 'ComfyUI' => ['prompt', $step('KSampler'), 'trainedAlgorithmicMedia, ComfyUI workflow'];
        yield 'ComfyUI, from another picture' => ['prompt', $step('LoadImage') . $step('SamplerCustomAdvanced'), 'compositeWithTrainedAlgorithmicMedia, ComfyUI workflow'];
        yield 'ComfyUI, only made smaller' => ['prompt', $step('LoadImage') . $step('ImageScale'), null];
    }

    #[DataProvider('programs')]
    public function testReadsTheNotesOfPrograms(string $name, string $text, ?string $expected): void
    {
        self::assertSame($expected, self::read(png(chunk('tEXt', "$name\0$text"))));
    }

    /** @return iterable<string, array{string}> */
    public static function hostile(): iterable
    {
        $long = "\0\0\0\1free";
        yield 'AVIF, a box longer than any file' => [avif() . $long . "\x7F" . str_repeat("\xFF", 7)];
        yield 'AVIF, a box cut off in its length' => [avif() . $long];
        yield 'PNG, small texts that unpack to 160 MB' => [
            png(...array_fill(0, 10, chunk('zTXt', "XML:com.adobe.xmp\0\0" . gzcompress(str_repeat(' ', 16000000))))),
        ];
        yield 'PNG, a thousand texts that are too long' => [
            png(str_repeat(chunk('zTXt', "parameters\0\0" . gzcompress(str_repeat(' ', 20000000))), 1000)),
        ];
        yield 'PNG, a profile that unpacks to 16 MB of digits' => [
            png(chunk('zTXt', "Raw profile type exif\0\0" . gzcompress("\nexif\n8000000\n" . str_repeat('20', 8000000)))),
        ];
        yield 'PNG, texts with names nobody asked for' => [
            png(...array_map(fn (int $i) => chunk('zTXt', "a$i\0\0" . gzcompress(str_repeat(' ', 16000000))), range(1, 10))),
        ];
        yield 'PNG, a million labels' => [png(chunk('zTXt', "AIGC\0\0" . gzcompress(str_repeat("\"Label\"\x78\xFF", 1000000))))];
        yield 'PNG, a million source types' => [png(chunk('caBX', str_repeat("digitalSourceType\x78\xFF", 800000)))];
        yield 'JPEG, ten million fill bytes' => ["\xFF\xD8" . str_repeat("\xFF", 10000000)];
        $entry = pack('vvVV', 700, 1, 12000000, 0);
        yield 'TIFF, ten thousand notes in one place' => ["II*\0" . pack('Vv', 8, 10000) . str_repeat($entry, 10000) . str_repeat(' ', 12000000)];
        $words = '<!DOCTYPE x [<!ENTITY a "trainedAlgorithmicMedia">]>' . xmp('Iptc4xmpExt:DigitalSourceType="&a;"');
        yield 'WebP, words of its own in UTF-16' => [webp('XMP ', "\xFE\xFF" . mb_convert_encoding($words, 'UTF-16BE', 'UTF-8'))];
    }

    #[DataProvider('hostile')]
    public function testStaysCalm(string $bytes): void
    {
        $file = tempnam(sys_get_temp_dir(), 'mark');
        file_put_contents($file, $bytes);
        unset($bytes);
        // Older PHP cannot tell the memory of this reading from the memory of the test file.
        $canTell = function_exists('memory_reset_peak_usage');
        $canTell && memory_reset_peak_usage();
        $before = memory_get_usage();
        $start = microtime(true);
        try {
            self::assertNull(SourceType::read($file));
        } finally {
            unlink($file);
        }
        self::assertLessThan(3, microtime(true) - $start);
        $canTell && self::assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before);
    }
}
