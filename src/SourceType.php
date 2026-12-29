<?php

declare(strict_types=1);

namespace DigitalSourceType;

use DOMDocument;
use DOMXPath;

/**
 * How a picture was made, by its own account, as a term of the IPTC list "Digital Source Type".
 *
 * The account is that of whoever wrote the file. The signature of Content Credentials is not
 * checked, and a picture without a note can still be made with AI.
 */
final class SourceType
{
    private const LIST = 'http://cv.iptc.org/newscodes/digitalsourcetype/';

    private const MADE = 'trainedAlgorithmicMedia';
    private const CHANGED = 'compositeWithTrainedAlgorithmicMedia';

    /** The terms and their English names, as published on 26 December 2026. */
    private const NAMES = [
        'digitalCapture' => 'Digital capture sampled from real life',
        'computationalCapture' => 'Multi-frame computational capture sampled from real life',
        'negativeFilm' => 'Digitised from a transparent negative',
        'positiveFilm' => 'Digitised from a transparent positive',
        'print' => 'Digitised from a non-transparent medium',
        'minorHumanEdits' => 'Original media with minor human edits',
        'humanEdits' => 'Human-edited media',
        self::CHANGED => 'Edited using Generative AI',
        'algorithmicallyEnhanced' => 'Algorithmically-altered media',
        'softwareImage' => 'Created by software',
        'digitalArt' => 'Digital art',
        'digitalCreation' => 'Digital creation',
        'dataDrivenMedia' => 'Data-driven media',
        self::MADE => 'Created using Generative AI',
        'algorithmicMedia' => 'Pure algorithmic media',
        'screenCapture' => 'Screen capture',
        'virtualRecording' => 'Virtual event recording',
        'composite' => 'Composite of elements',
        'compositeCapture' => 'Composite of captured elements',
        'compositeSynthetic' => 'Composite including generative AI elements',
    ];

    private const WITH_AI = [self::MADE, self::CHANGED, 'compositeSynthetic'];

    /** These say what was done to a picture, not where it comes from. */
    private const TOUCHES = ['minorHumanEdits', 'humanEdits', 'algorithmicallyEnhanced'];

    private const NAMESPACES = [
        'rdf' => 'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
        'iptc' => 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/',
        'aigc' => 'http://www.tc260.org.cn/ns/AIGC/1.0/',
    ];

    /** No picture needs more XMP packets, larger ones, or more texts than this. */
    private const PACKETS = 100;
    private const PACKET_SIZE = 4 * 1024 * 1024;
    private const TEXTS = 10000;

    /**
     * @param string $term The last part of the address of a term
     * @param string $foundIn Which note of the file says so, for people to read
     */
    private function __construct(public readonly string $term, public readonly string $foundIn)
    {
    }

    /** The source type of a picture file, or null when it says nothing that can be read. */
    public static function read(string $path): ?self
    {
        $notes = PictureNotes::of($path);
        if (!$notes) {
            return null;
        }
        $texts = $notes->texts;
        $comment = $texts['comment'] ?? '';
        $xmp = self::documents($notes->xmp);

        $answers = array_filter([
            'Content Credentials' => self::fromTerms(
                array_filter(self::textsAfter($notes->c2pa, 'digitalSourceType'), fn (string $link) => str_contains($link, '/digitalsourcetype/'))
            ),
            'IPTC photo metadata' => self::fromTerms(self::property($xmp, 'iptc:DigitalSourceType')),
            'Stable Diffusion settings' => self::fromSettings($texts['parameters'] ?? '') ?? self::fromSettings($comment),
            'ComfyUI workflow' => self::fromWorkflow($texts['prompt'] ?? ''),
            'AIGC label' => self::fromAigcLabel(
                [...self::property($xmp, 'aigc:AIGC'), $texts['AIGC'] ?? '', str_contains($comment, 'AIGC') ? $comment : '']
            ),
        ]);
        // The note of a camera or a scanner can be older than a change with AI.
        $foundIn = array_key_first(array_intersect($answers, self::WITH_AI) ?: $answers);

        return $foundIn === null ? null : new self($answers[$foundIn], $foundIn);
    }

    public function uri(): string
    {
        return self::LIST . $this->term;
    }

    public function name(): string
    {
        return self::NAMES[$this->term];
    }

    /**
     * One term for all of them. Content Credentials hold one for each step they record.
     *
     * @param array<string> $links Addresses of terms, or their last parts alone
     */
    private static function fromTerms(array $links): ?string
    {
        $terms = array_intersect(array_keys(self::NAMES), array_map('basename', $links));
        $origins = array_values(array_diff($terms, self::TOUCHES) ?: $terms);
        if (count($origins) > 1) {
            // A picture that was changed with AI, or several origins that no single term covers.
            return array_intersect($origins, self::WITH_AI) ? self::CHANGED : null;
        }

        return $origins[0] ?? null;
    }

    /** The settings line that Stable Diffusion programs write. */
    private static function fromSettings(string $settings): ?string
    {
        if (!str_contains($settings, 'Steps: ') || !str_contains($settings, 'Sampler: ')) {
            return null;
        }

        // Set when there was a picture to start from, and for the second pass over a large one.
        return str_contains($settings, 'Denoising strength: ') && !str_contains($settings, 'Hires ') ? self::CHANGED : self::MADE;
    }

    /** ComfyUI keeps its steps: it made the picture itself only when one of them is a sampler. */
    private static function fromWorkflow(string $steps): ?string
    {
        $kinds = implode(' ', self::textsAfter($steps, '"class_type"'));
        if (!str_contains($kinds, 'Sampler')) {
            return null;
        }

        return str_contains($kinds, 'LoadImage') ? self::CHANGED : self::MADE;
    }

    /**
     * The label of the Chinese standard GB 45438-2025: 1 stands for "made with AI", 2 and 3 for guesses.
     *
     * @param list<string> $labels
     */
    private static function fromAigcLabel(array $labels): ?string
    {
        foreach ($labels as $label) {
            if ((self::textsAfter($label, '"Label"', 1)[0] ?? null) === '1') {
                return self::MADE;
            }
        }

        return null;
    }

    /**
     * @param list<string> $packets
     * @return list<DOMXPath>
     */
    private static function documents(array $packets): array
    {
        $documents = [];
        foreach (array_slice($packets, 0, self::PACKETS) as $packet) {
            $packet = trim($packet, " \t\r\n\0\u{FEFF}");
            $document = new DOMDocument();
            // A packet that defines its own words could grow without end. In UTF-16 it could hide that, so only UTF-8 is read.
            if ($packet === '' || strlen($packet) > self::PACKET_SIZE || str_contains($packet, "\0")
                || stripos($packet, '<!DOCTYPE') !== false
                || !@$document->loadXML($packet, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                continue;
            }
            $xpath = new DOMXPath($document);
            foreach (self::NAMESPACES as $prefix => $address) {
                $xpath->registerNamespace($prefix, $address);
            }
            $documents[] = $xpath;
        }

        return $documents;
    }

    /**
     * The values of an XMP property of the picture itself, not of the pictures it was made from.
     *
     * @param list<DOMXPath> $documents
     * @return list<string>
     */
    private static function property(array $documents, string $name): array
    {
        $values = [];
        $picture = '//rdf:RDF/rdf:Description';
        foreach ($documents as $xpath) {
            foreach ($xpath->query("$picture/@$name | $picture/$name//text() | $picture/$name/@rdf:resource") as $node) {
                $values[] = trim($node->nodeValue);
            }
        }

        return array_values(array_filter($values, 'strlen'));
    }

    /**
     * The text behind every `$key`, in CBOR or in JSON, the two forms these marks are written in.
     *
     * @return list<string>
     */
    private static function textsAfter(string $data, string $key, int $most = self::TEXTS): array
    {
        $texts = [];
        for ($at = 0; count($texts) < $most && ($at = strpos($data, $key, $at)) !== false;) {
            $at += strlen($key);
            $head = ord($data[$at] ?? "\0");
            if ($head >= 0x60 && $head <= 0x77) {
                // CBOR writes the length of a text in front of it.
                $texts[] = substr($data, $at + 1, $head - 0x60);
                $at += 1 + $head - 0x60;
            } elseif ($head === 0x78) {
                $length = ord($data[$at + 1] ?? "\0");
                $texts[] = substr($data, $at + 2, $length);
                $at += 2 + $length;
            } elseif (preg_match('/\G"?\s*:\s*"([^"]*)"/', $data, $found, 0, $at)) {
                $texts[] = $found[1];
                $at += strlen($found[0]);
            }
            $at = min($at, strlen($data));
        }

        return $texts;
    }
}
