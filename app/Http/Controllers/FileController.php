<?php

namespace App\Http\Controllers;

use App\Enums\FileAction;
use App\Enums\OperationStatus;
use App\Http\Requests\UploadFileRequest;
use App\Models\FileOperationLog;
use App\Models\StoredFile;
use App\Services\FileDeletionService;
use App\Services\FileUploadService;
use App\Support\FileState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class FileController extends Controller
{
    private const PER_PAGE = 50;
    /** Limits of GET /files/state: known uuids accepted per request, new files returned per response. */
    private const STATE_MAX_UUIDS = 100;
    private const STATE_MAX_NEW = 20;

    public function index(): View
    {
        $files = StoredFile::query()->latest('id')->paginate(self::PER_PAGE);

        return view('files.index', [
            'files' => $files,
            'operations' => $this->deleteOperations($files->pluck('uuid')),
            // New files from other tabs are added live only on the first page.
            'live' => $files->currentPage() === 1,
            'lastId' => (int) StoredFile::max('id'),
        ]);
    }

    /** One table row, rendered by the same partial as the page, for rows added without a reload. */
    public function row(StoredFile $file): View
    {
        return view('files.partials.row', [
            'file' => $file,
            'state' => FileState::of(true, $this->deleteOperations(collect([$file->uuid]))->get($file->uuid)),
        ]);
    }

    /**
     * Polling endpoint: the state of the files a page knows (by uuid) and, with after_id, files newer than
     * that id which the page does not know yet (newest first). Uses only indexed lookups.
     */
    public function state(Request $request): JsonResponse
    {
        $data = $request->validate([
            'uuids' => ['array', 'max:'.self::STATE_MAX_UUIDS],
            'uuids.*' => ['uuid'],
            'after_id' => ['nullable', 'integer', 'min:0'],
        ]);
        $uuids = collect($data['uuids'] ?? [])->unique()->values();

        $existing = StoredFile::whereIn('uuid', $uuids)->pluck('uuid')->flip();
        $operations = $this->deleteOperations($uuids);
        $states = $uuids->mapWithKeys(fn (string $uuid) => [
            $uuid => FileState::of($existing->has($uuid), $operations->get($uuid)),
        ]);

        $response = ['files' => (object) $states->all()];

        if (array_key_exists('after_id', $data) && $data['after_id'] !== null) {
            $newer = StoredFile::where('id', '>', $data['after_id'])
                ->orderByDesc('id')
                ->limit(self::STATE_MAX_NEW)
                ->get(['id', 'uuid']);
            $response['new'] = $newer->reject(fn (StoredFile $f) => $uuids->contains($f->uuid))
                ->map(fn (StoredFile $f) => ['uuid' => $f->uuid, 'row_url' => route('files.row', $f)])
                ->values();
            $response['last_id'] = max((int) $data['after_id'], (int) $newer->max('id'));
        }

        return response()->json($response);
    }

    /**
     * @param  Collection<int, string>  $uuids
     * @return Collection<string, FileOperationLog> keyed by file uuid
     */
    private function deleteOperations(Collection $uuids): Collection
    {
        if ($uuids->isEmpty()) {
            return collect();
        }

        return FileOperationLog::where('action', FileAction::Delete)
            ->whereIn('file_uuid', $uuids)
            ->get(['file_uuid', 'status_id', 'next_attempt_at', 'updated_at'])
            ->keyBy('file_uuid');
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
                'restore_url' => route('files.restore', $file->uuid),
                'row_url' => route('files.row', $file),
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
        $log = $deletions->scheduleManual($file);

        if ($log->status_id === OperationStatus::Scheduled) {
            return response()->json([
                'status' => $log->status_id->code(),
                'file_deleted' => false,
                'delete_at' => $log->next_attempt_at->toIso8601String(),
                'deleted_at' => null,
                'message' => 'Deletion scheduled; it can be undone until then.',
            ], 202);
        }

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

    /** Undo of a scheduled deletion; refused with 409 once the deletion has started (or was never scheduled). */
    public function restore(string $uuid, FileDeletionService $deletions): JsonResponse
    {
        if ($deletions->restore($uuid)) {
            return response()->json(['status' => 'restored', 'message' => 'Deletion cancelled.']);
        }

        $operation = FileOperationLog::where('uniq_key', FileOperationLog::uniqKey(FileAction::Delete, $uuid))->first();

        return response()->json([
            'status' => $operation?->status_id->code(),
            'message' => $operation
                ? 'Deletion has already started; the file can no longer be restored.'
                : 'This file is not scheduled for deletion.',
        ], 409);
    }
}
