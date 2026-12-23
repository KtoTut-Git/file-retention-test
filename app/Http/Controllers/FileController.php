<?php

namespace App\Http\Controllers;

use App\Enums\DeletionReason;
use App\Enums\OperationStatus;
use App\Http\Requests\UploadFileRequest;
use App\Models\StoredFile;
use App\Services\FileDeletionService;
use App\Services\FileUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class FileController extends Controller
{
    private const PER_PAGE = 50;

    public function index(): View
    {
        return view('files.index', [
            'files' => StoredFile::query()->latest('id')->paginate(self::PER_PAGE),
        ]);
    }

    public function create(): View
    {
        return view('files.upload', ['maxSizeKb' => UploadFileRequest::MAX_SIZE_KB]);
    }

    public function store(UploadFileRequest $request, FileUploadService $uploads): JsonResponse
    {
        try {
            $file = $uploads->store($request->file('file'));
        } catch (Throwable) {
            return response()->json(['message' => 'The file could not be saved. Please try again.'], 500);
        }

        return response()->json([
            'data' => [
                'uuid' => $file->uuid,
                'name' => $file->safeName(),
                'size' => $file->size,
                'uploaded_at' => $file->created_at->toIso8601String(),
                'expires_at' => $file->expires_at->toIso8601String(),
                'download_url' => route('files.download', $file),
                'delete_url' => route('files.destroy', $file),
            ],
        ], 201);
    }

    public function download(StoredFile $file): StreamedResponse
    {
        $disk = Storage::disk(FileUploadService::DISK);
        abort_unless($disk->exists($file->path()), 404);

        return $disk->download($file->path(), $file->safeName(), ['Content-Type' => $file->mime_type]);
    }

    public function destroy(StoredFile $file, FileDeletionService $deletions): JsonResponse
    {
        $log = $deletions->delete($file, DeletionReason::Manual);
        $fileGone = ! StoredFile::where('uuid', $file->uuid)->exists();

        $message = match (true) {
            $log->status_id === OperationStatus::Done => 'File deleted, notification queued.',
            $log->status_id === OperationStatus::InProcess => 'Deletion is already in progress.',
            $fileGone => 'File deleted; the notification will be retried automatically.',
            default => 'Deletion failed; it will be retried automatically.',
        };

        return response()->json([
            'status' => $log->status_id->code(),
            'file_deleted' => $fileGone,
            'deleted_at' => $fileGone ? $log->updated_at->toIso8601String() : null,
            'message' => $message,
        ], $log->status_id === OperationStatus::Done ? 200 : 202);
    }
}
