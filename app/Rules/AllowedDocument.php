<?php

namespace App\Rules;

use Closure;
use finfo;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Accepts only PDF and DOCX: the client extension must match the real (magic-bytes) MIME type.
 * DOCX is a ZIP container that fileinfo often reports as application/zip,
 * so for DOCX the archive must also contain word/document.xml.
 */
class AllowedDocument implements ValidationRule
{
    public const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** @var array<string, list<string>> extension => accepted real MIME types */
    public const ALLOWED = [
        'pdf' => ['application/pdf'],
        'docx' => [self::DOCX_MIME, 'application/zip'],
    ];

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

        if ($extension === 'docx' && ! self::isWordArchive($value->getRealPath())) {
            $fail('The file is not a valid DOCX document.');
        }
    }

    public static function detectMime(string $path): string
    {
        return (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
    }

    private static function isWordArchive(string $path): bool
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        $hasDocument = $zip->locateName('word/document.xml') !== false;
        $zip->close();

        return $hasDocument;
    }
}
