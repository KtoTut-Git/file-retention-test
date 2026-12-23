<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;
use ZipArchive;

/** Builds real files with real magic bytes, so validation sees the same MIME types as in production. */
class Documents
{
    public const PDF = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

    public static function pdf(string $name = 'report.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::PDF);
    }

    /** @param array<string, string> $entries zip entries (path => content) */
    public static function zip(string $name, array $entries): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($entries as $entry => $content) {
            if (str_ends_with($entry, '/')) {
                $zip->addEmptyDir(rtrim($entry, '/'));

                continue;
            }
            $zip->addFromString($entry, $content);
        }
        $zip->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    public static function docx(string $name = 'letter.docx'): UploadedFile
    {
        return self::zip($name, [
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>',
        ]);
    }

    /**
     * Mirrors the entry layout of a real Word-saved DOCX: directory entries first,
     * [Content_Types].xml and word/document.xml near the end. With this layout
     * fileinfo cannot see the OOXML signature and reports application/octet-stream.
     * Entry sizes follow the real file; the content is filler.
     */
    public static function wordSavedDocx(string $name = 'resume.docx'): UploadedFile
    {
        $layout = [
            '_rels/' => 0, '_rels/.rels' => 590,
            'customXml/' => 0, 'customXml/item1.xml' => 242, 'customXml/itemProps1.xml' => 341,
            'customXml/_rels/' => 0, 'customXml/_rels/item1.xml.rels' => 296,
            'docProps/' => 0, 'docProps/app.xml' => 1000, 'docProps/core.xml' => 407,
            'word/' => 0, 'word/endnotes.xml' => 1554, 'word/fontTable.xml' => 2549, 'word/footnotes.xml' => 1560,
            'word/media/' => 0, 'word/media/image1.png' => 4337, 'word/numbering.xml' => 3972,
            'word/settings.xml' => 3394, 'word/styles.xml' => 22567, 'word/stylesWithEffects.xml' => 23320,
            'word/theme/' => 0, 'word/theme/theme1.xml' => 6746, 'word/webSettings.xml' => 419,
            'word/_rels/' => 0, '[Content_Types].xml' => 2052, 'word/media/image2.jpg' => 25719,
            'word/_rels/document.xml.rels' => 1868, 'word/document.xml' => 15014,
        ];

        $entries = [];
        foreach ($layout as $entry => $size) {
            $entries[$entry] = substr(str_repeat('<a b="c"/>', intdiv($size, 10) + 1), 0, $size);
        }

        return self::zip($name, $entries);
    }
}
