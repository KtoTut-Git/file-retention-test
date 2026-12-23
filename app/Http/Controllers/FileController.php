<?php

namespace App\Http\Controllers;

use App\Http\Requests\UploadFileRequest;
use App\Services\FileUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Throwable;

class FileController extends Controller
{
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
                'expires_at' => $file->expires_at->toIso8601String(),
            ],
        ], 201);
    }
}
