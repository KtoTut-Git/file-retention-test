<?php

namespace Tests\Unit;

use App\Models\StoredFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StoredFileTest extends TestCase
{
    public static function names(): array
    {
        return [
            'plain' => ['report.pdf', 'pdf', 'report.pdf'],
            'path traversal and html' => ['../../Звіт <2026>.pdf', 'pdf', 'Zvit _2026.pdf'],
            'only unsafe characters' => ['<>?.docx', 'docx', 'file.docx'],
            'extension comes from the record' => ['evil.php', 'pdf', 'evil.pdf'],
        ];
    }

    #[DataProvider('names')]
    public function test_safe_name(string $original, string $extension, string $expected): void
    {
        $file = new StoredFile(['original_name' => $original, 'extension' => $extension]);

        $this->assertSame($expected, $file->safeName());
    }

    public function test_path_depends_only_on_uuid(): void
    {
        $this->assertSame('uploads/0f8fad5b-d9cb-469f-a165-70867728950e', StoredFile::pathFor('0f8fad5b-d9cb-469f-a165-70867728950e'));
    }
}
