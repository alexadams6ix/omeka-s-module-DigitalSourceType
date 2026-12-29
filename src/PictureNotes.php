<?php

declare(strict_types=1);

namespace DigitalSourceType;

/**
 * The notes inside a JPEG, PNG, WebP, TIFF or AVIF file that can say where the picture comes from.
 * The pixels are never decoded.
 */
final class PictureNotes
{
    /** The notes of one picture together: what is longer is cut off, in bytes. */
    private const LIMIT = 16 * 1024 * 1024;

    /** A file with more pieces than this was made to keep a server busy. */
    private const PIECES = 100000;

    /** The texts of PNG files that can hold a mark. */
    private const NAMES = ['parameters', 'prompt', 'AIGC', 'comment'];

    private int $room = self::LIMIT;

    private int $pieces = 0;

    /** The boxes of Content Credentials, a record in the C2PA format. */
    public string $c2pa = '';

    /** @var list<string> XMP packets */
    public array $xmp = [];

    /** @var array<string, string> The text notes of PNG files, and the comment field of EXIF as `comment` */
    public array $texts = [];

    /** @param resource $file */
    private function __construct(private $file)
    {
    }

    /** The notes of a picture, or null when the file is none in one of these formats. */
    public static function of(string $path): ?self
    {
        $file = is_file($path) ? @fopen($path, 'rb') : false;
        if (!$file) {
            return null;
        }

        try {
            $notes = new self($file);
            $head = $notes->bytes(0, 12);
            match (true) {
                str_starts_with($head, "\xFF\xD8\xFF") => $notes->readJpeg(),
                str_starts_with($head, "\x89PNG\r\n\x1A\n") => $notes->readPng(),
                str_starts_with($head, 'RIFF') && substr($head, 8) === 'WEBP' => $notes->readWebp(),
                in_array(substr($head, 0, 4), ["II*\0", "MM\0*"], true) => $notes->readTiff(str_pad($head, 12, "\0")),
                substr($head, 4, 4) === 'ftyp' => $notes->readAvif(),
                default => $notes = null,
            };

            return $notes;
        } finally {
            fclose($file);
        }
    }

    private function bytes(int $start, int $length): string
    {
        if ($length < 1 || fseek($this->file, $start) !== 0) {
            return '';
        }

        return (string) stream_get_contents($this->file, min($length, self::LIMIT));
    }

    /** The part of a note there is still room for. */
    private function keep(string $note): string
    {
        $note = strlen($note) > $this->room ? substr($note, 0, $this->room) : $note;
        $this->room -= strlen($note);

        return $note;
    }

    /** The first bytes of the next piece of the file, or nothing at its end. */
    private function head(int $at, int $length): string
    {
        return ++$this->pieces > self::PIECES ? '' : $this->bytes($at, $length);
    }

    private static function number(string $bytes, int $start = 0): int
    {
        return unpack('N', str_pad(substr($bytes, $start, 4), 4, "\0"))[1];
    }

    private function readJpeg(): void
    {
        $longXmp = $boxes = [];
        $at = 2;
        while (strlen($head = $this->head($at, 4)) === 4 && $head[0] === "\xFF") {
            $marker = ord($head[1]);
            if ($marker === 0xFF) {
                $at++;
                continue;
            }
            // The pixels begin, or the picture ends: no notes after this.
            if ($marker === 0xDA || $marker === 0xD9) {
                break;
            }

            $length = ord($head[2]) << 8 | ord($head[3]);
            if ($marker === 0xE1) {
                $note = $this->bytes($at + 4, $length - 2);
                if (str_starts_with($note, "http://ns.adobe.com/xap/1.0/\0")) {
                    $this->xmp[] = $this->keep(substr($note, 29));
                } elseif (str_starts_with($note, "http://ns.adobe.com/xmp/extension/\0")) {
                    // A checksum, the full length and the place of this piece go ahead of it.
                    $longXmp[self::number($note, 71)] = $this->keep(substr($note, 75));
                } elseif (str_starts_with($note, "Exif\0")) {
                    $this->readExif($note);
                }
            } elseif ($marker === 0xEB) {
                $note = $this->bytes($at + 4, $length - 2);
                if (str_starts_with($note, 'JP')) {
                    // A long box is cut into numbered pieces, and each repeats the head of the box.
                    $piece = self::number($note, 4);
                    $boxes[substr($note, 2, 6)] = $this->keep(substr($note, $piece > 1 ? 16 : 8));
                }
            }
            $at += 2 + max($length, 2);
        }

        ksort($boxes, SORT_STRING);
        $this->c2pa = implode('', $boxes);
        if ($longXmp) {
            ksort($longXmp);
            $this->xmp[] = implode('', $longXmp);
        }
    }

    private function readPng(): void
    {
        $at = 8;
        while (strlen($head = $this->head($at, 8)) === 8) {
            $length = self::number($head);
            $kind = substr($head, 4);
            if ($kind === 'caBX') {
                $this->c2pa .= $this->keep($this->bytes($at + 8, $length));
            } elseif ($kind === 'eXIf') {
                $this->readExif($this->bytes($at + 8, $length));
            } elseif (in_array($kind, ['iTXt', 'tEXt', 'zTXt'], true)) {
                $this->readPngText($kind, $this->bytes($at + 8, $length));
            } elseif ($kind === 'IEND') {
                break;
            }
            $at += 12 + $length;
        }
    }

    private function readPngText(string $kind, string $note): void
    {
        [$name, $text] = explode("\0", $note, 2) + [1 => ''];
        $isXmp = $name === 'XML:com.adobe.xmp';
        $isProfile = str_starts_with($name, 'Raw profile type ');
        if (!$isXmp && !$isProfile && !in_array($name, self::NAMES, true)) {
            return;
        }
        $packed = $kind === 'zTXt';
        if ($kind === 'iTXt') {
            $packed = ($text[0] ?? '') === "\1";
            // The way it is packed, the language, and the name in that language.
            $text = explode("\0", substr($text, 2), 3)[2] ?? '';
        } elseif ($packed) {
            $text = substr($text, 1);
        }
        if ($packed) {
            // Not every server can unpack, and a small file can unpack to a very large one.
            $text = $this->room > 0 && function_exists('gzuncompress') ? @gzuncompress($text, $this->room) : '';
            if ($text === false) {
                // The work was done all the same, so a thousand of these must not get the full room each.
                $this->room = intdiv($this->room, 2);
                $text = '';
            }
        }
        $text = $this->keep($text);

        if ($isXmp) {
            $this->xmp[] = $text;
        } elseif ($isProfile) {
            // ImageMagick writes a note as text: its name, its length and its bytes in hexadecimal digits.
            $text = explode("\n", ltrim($text), 3)[2] ?? '';
            $text = (string) @hex2bin(preg_replace('/\s+/', '', $text));
            str_ends_with($name, 'xmp') ? $this->xmp[] = $text : $this->readExif($text);
        } else {
            $this->texts[$name] = $text;
        }
    }

    private function readWebp(): void
    {
        $at = 12;
        while (strlen($head = $this->head($at, 8)) === 8) {
            $length = unpack('V', substr($head, 4))[1];
            match (substr($head, 0, 4)) {
                'XMP ' => $this->xmp[] = $this->keep($this->bytes($at + 8, $length)),
                'C2PA' => $this->c2pa .= $this->keep($this->bytes($at + 8, $length)),
                'EXIF' => $this->readExif($this->bytes($at + 8, $length)),
                default => null,
            };
            $at += 8 + $length + ($length & 1);
        }
    }

    private function readTiff(string $head): void
    {
        [$short, $long] = $head[0] === 'M' ? ['n', 'N'] : ['v', 'V'];
        $at = unpack($long, $head, 4)[1];
        $entries = unpack($short, str_pad($this->bytes($at, 2), 2, "\0"))[1];
        foreach (str_split($this->bytes($at + 2, 12 * $entries), 12) as $entry) {
            $entry = unpack("{$short}tag/{$short}kind/{$long}length/{$long}place", str_pad($entry, 12, "\0"));
            match ($entry['tag']) {
                700 => $this->xmp[] = $this->keep($this->bytes($entry['place'], min($entry['length'], $this->room))),
                52545 => $this->c2pa .= $this->keep($this->bytes($entry['place'], min($entry['length'], $this->room))),
                default => null,
            };
        }
    }

    private function readAvif(): void
    {
        $at = 0;
        while (strlen($head = $this->head($at, 24)) >= 8) {
            $length = self::number($head);
            if ($length === 1 && strlen($head) >= 16) {
                $length = unpack('J', substr($head, 8, 8))[1];
            }
            if (substr($head, 4, 4) === 'uuid' && substr($head, 8, 16) === hex2bin('d8fec3d61b0e483c92975828877ec481')) {
                $this->c2pa .= $this->keep($this->bytes($at + 24, $length ? $length - 24 : self::LIMIT));
            }
            // The last box may leave its length open. No file is longer than the largest number.
            if ($length < 8 || $length > PHP_INT_MAX - $at) {
                break;
            }
            $at += $length;
        }

        // XMP is stored as plain text, wherever the index of the file puts it.
        if (preg_match_all('~<x:xmpmeta\b.*?</x:xmpmeta>~s', $this->bytes(0, self::LIMIT), $packets)) {
            $this->xmp = array_map($this->keep(...), array_slice($packets[0], 0, 100));
        }
    }

    /** The comment field, where Stable Diffusion programs keep their settings. */
    private function readExif(string $note): void
    {
        if (($at = strpos($note, "UNICODE\0")) !== false) {
            $comment = substr($note, $at + 8);
            $order = str_starts_with($comment, "\0") ? 'UTF-16BE' : 'UTF-16LE';
            $this->texts['comment'] = mb_convert_encoding($comment, 'UTF-8', $order);
        } elseif (($at = strpos($note, "ASCII\0\0\0")) !== false) {
            $this->texts['comment'] = substr($note, $at + 8);
        } elseif (($at = strpos($note, '{"AIGC"')) !== false) {
            $this->texts['comment'] = substr($note, $at);
        }
    }
}
