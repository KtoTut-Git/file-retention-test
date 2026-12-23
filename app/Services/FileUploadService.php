<?php

namespace App\Services;

use App\Enums\FileAction;
use App\Enums\OperationStatus;
use App\Models\FileOperationLog;
use App\Models\StoredFile;
use App\Rules\AllowedDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class FileUploadService
{
    public const DISK = 'local';
    private const WRITE_TRIES = 3;
    private const WRITE_RETRY_DELAY_MS = 200;

    /**
     * Saves the file under a UUID name and registers it; the operation log row is written first (in_process).
     *
     * @throws Throwable when the file cannot be stored; the log row is left in "error" with details
     */
    public function store(UploadedFile $file): StoredFile
    {
        $uuid = (string) Str::uuid();
        $originalName = $file->getClientOriginalName();
        $size = (int) $file->getSize();

        $log = FileOperationLog::create([
            'batch_id' => (string) Str::uuid(),
            'file_uuid' => $uuid,
            'original_name' => $originalName,
            'size' => $size,
            'action' => FileAction::Upload,
            'status_id' => OperationStatus::InProcess,
            'attempt' => 1,
            'uniq_key' => FileOperationLog::uniqKey(FileAction::Upload, $uuid),
        ]);

        Log::info('file.upload.start', ['log_id' => $log->id, 'uuid' => $uuid, 'name' => $originalName, 'size' => $size]);

        $disk = Storage::disk(self::DISK);

        try {
            retry(self::WRITE_TRIES, function () use ($disk, $file, $uuid) {
                if ($disk->putFileAs(StoredFile::DIRECTORY, $file, $uuid) === false) {
                    throw new RuntimeException('Failed to write file to disk.');
                }
            }, self::WRITE_RETRY_DELAY_MS);

            $extension = strtolower($file->getClientOriginalExtension());
            $storedFile = StoredFile::create([
                'uuid' => $uuid,
                'original_name' => $originalName,
                'extension' => $extension,
                // DOCX structure is already verified by AllowedDocument; store its canonical type instead of application/zip.
                'mime_type' => $extension === 'docx' ? AllowedDocument::DOCX_MIME : AllowedDocument::detectMime($file->getRealPath()),
                'size' => $size,
                'expires_at' => now()->addHours(StoredFile::TTL_HOURS),
            ]);
        } catch (Throwable $e) {
            $disk->delete(StoredFile::pathFor($uuid));
            $log->markFailed($e->getMessage(), false);
            Log::error('file.upload.error', ['log_id' => $log->id, 'uuid' => $uuid, 'error' => $e->getMessage()]);

            throw $e;
        }

        $log->markDone();
        Log::info('file.upload.done', ['log_id' => $log->id, 'uuid' => $uuid]);

        return $storedFile;
    }
}
