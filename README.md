# Digital Source Type (module for Omeka S)

Some picture files say how they were made: with a camera, as a scan of a print or a negative, or with generative AI.
This module reads that note when a picture is added and writes it into the metadata of the media, as a term of the
IPTC list [Digital Source Type](https://cv.iptc.org/newscodes/digitalsourcetype/).

Visitors then see "Digital Source Type: Created using Generative AI" on the page of the media, the term is part of the
JSON-LD that Omeka S gives out, and the advanced search finds every picture with the same term.

## What it reads

JPEG, PNG, WebP, TIFF and AVIF files. The module looks at the notes in the file, never at the picture itself.

| Note in the file | Written by, for example | Term |
| --- | --- | --- |
| IPTC field "Digital Source Type" (XMP) | photo editors, AI services | the term in the field |
| Content Credentials (C2PA) | cameras, AI services | the term of the recorded steps |
| Settings of Stable Diffusion programs | AUTOMATIC1111, Forge | made or edited with generative AI |
| Workflow of ComfyUI | ComfyUI | made or edited with generative AI |
| Chinese AIGC label (GB 45438-2025) | AI services in China | made with generative AI |

When several notes disagree, one that names generative AI wins, because the note of a camera or scanner can be older
than the change. Each value has an annotation that says which note it comes from.

## Installing

You need Omeka S 4.2 or later.

1. Download `DigitalSourceType-1.0.2.zip` from the
   [releases](https://github.com/alexadams6ix/omeka-s-module-DigitalSourceType/releases), unpack it in the `modules`
   folder of your site, and install the module on the page "Modules".
2. The module adds the vocabulary "IPTC Photo Metadata Extension" with one property, "Digital Source Type", unless your
   site has it already. On the settings page you can choose another property, such as `digitalSourceType` of schema.org.
3. To read the pictures that are in your collection already, tick "Read the pictures that are here already" on the same
   page. A job does this in the background. It works when the files are kept on the server itself, which is what Omeka S
   does by default.

A value that somebody typed is never changed: the module only fills the property when it is empty. You can correct or
delete what it wrote like any other value.

To find all pictures made with AI, open the advanced search for media and choose the property "Digital Source Type",
"is exactly", `http://cv.iptc.org/newscodes/digitalsourcetype/trainedAlgorithmicMedia`.

## What it does not do

- It does not detect AI. A picture without a note stays without a value, and many AI pictures carry no note, for example
  after a social network has saved them again.
- It does not check signatures. The value repeats what the file says. The module
  [Content Credentials (C2PA)](https://omeka.org/s/modules/ContentCredentials/) verifies the signature and keeps the
  evidence, and both can be used together.
- It does not read films, sound or PDF files.
- It opens no connection to other servers, and it does not change your files.

## Uninstalling

The module goes, and the property and the values stay, because they are part of your metadata. To remove them as well,
delete the vocabulary "IPTC Photo Metadata Extension" on the page "Vocabularies".

## Tests

Each change is tested in a fresh Omeka S 4.2.1 and 4.3.0, where a browser installs the module, adds pictures and runs the
job. The reader is tested on PHP 8.1, 8.3 and 8.5. The code was written with AI assistance (Claude Code).

Something is read wrongly? Please [open an issue](https://github.com/alexadams6ix/omeka-s-module-DigitalSourceType/issues)
and attach the picture if you may share it, or write to support@imagera.ai.

## Who makes it

The team of [imagera.ai](https://imagera.ai), an AI studio for pictures, video, voice and music. Imagera writes the IPTC
field into the pictures people make with it, where the format allows it. The module works without an account and has
nothing to do with the studio otherwise. MIT license.
