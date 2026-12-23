<?php

namespace App\Rules;

use Closure;
use finfo;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Accepts only PDF and DOCX.
 *
 * PDF: the real (magic-bytes) MIME type must be application/pdf.
 * DOCX: the decision is made by the archive structure (opens as ZIP, contains
 * [Content_Types].xml and word/document.xml). fileinfo only recognises OOXML when the
 * document parts come first in the archive; Word often writes directory entries first,
 * and then fileinfo reports application/zip or application/octet-stream. So for DOCX
 * the detected MIME is only used to reject content that is clearly something else
 * (text, PDF, images, other OOXML types).
 */
class AllowedDocument implements ValidationRule
{
    public const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** @var array<string, list<string>> extension => detected MIME types that may pass to the next check */
    public const ALLOWED = [
        'pdf' => ['application/pdf'],
        'docx' => [self::DOCX_MIME, 'application/zip', 'application/octet-stream'],
    ];

    /** @var list<string> entries every DOCX package must contain */
    public const DOCX_REQUIRED_ENTRIES = ['[Content_Types].xml', 'word/document.xml'];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail('The :attribute could not be uploaded.');

            return;
        }

        $extension = strtolower($value->getClientOriginalExtension());
        if (! isset(self::ALLOWED[$extension])) {
            $fail('Only PDF and DOCX files are allowed.');

            return;
        }

        $mime = self::detectMime($value->getRealPath());
        if (! in_array($mime, self::ALLOWED[$extension], true)) {
            $fail("The file content does not match the .{$extension} extension (detected: {$mime}).");

            return;
        }

        if ($extension === 'docx' && ! self::isWordPackage($value->getRealPath())) {
            $fail('The file is not a valid DOCX document.');
        }
    }

    public static function detectMime(string $path): string
    {
        return (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
    }

    private static function isWordPackage(string $path): bool
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        foreach (self::DOCX_REQUIRED_ENTRIES as $entry) {
            if ($zip->locateName($entry) === false) {
                $zip->close();

                return false;
            }
        }
        $zip->close();

        return true;
    }
}
