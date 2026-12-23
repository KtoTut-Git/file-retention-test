@extends('layouts.app')

@section('title', 'Files')

@section('content')
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h4 mb-0">Uploaded files</h1>
        <a href="{{ route('files.create') }}" class="btn btn-primary btn-sm">Upload</a>
    </div>

    <div id="alerts"></div>

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" id="files-table">
                <thead class="table-light">
                <tr>
                    <th>Name</th>
                    <th class="text-end">Size</th>
                    <th>Uploaded</th>
                    <th>Deleted automatically</th>
                    <th class="text-end">Actions</th>
                </tr>
                </thead>
                <tbody>
                @forelse($files as $file)
                    <tr data-name="{{ $file->safeName() }}">
                        <td class="text-break">
                            <a href="{{ route('files.download', $file) }}">{{ $file->safeName() }}</a>
                            <span class="badge text-bg-secondary ms-1 text-uppercase">{{ $file->extension }}</span>
                        </td>
                        <td class="text-end text-nowrap">{{ $file->humanSize() }}</td>
                        <td class="text-nowrap">@include('files.partials.time', ['at' => $file->created_at])</td>
                        <td class="text-nowrap">
                            @include('files.partials.time', ['at' => $file->expires_at])
                            <small class="text-secondary js-relative" data-until="{{ $file->expires_at->toIso8601String() }}"></small>
                        </td>
                        <td class="text-end">
                            <button type="button" class="btn btn-sm btn-link link-danger p-0 js-delete"
                                    title="Delete" aria-label="Delete file"
                                    data-url="{{ route('files.destroy', $file) }}"><i class="bi bi-trash" aria-hidden="true"></i></button>
                        </td>
                    </tr>
                @empty
                    <tr class="js-empty"><td colspan="5" class="text-center text-secondary py-4">No files yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $files->links('pagination::bootstrap-5') }}</div>
@endsection

@push('scripts')
    <script src="{{ asset('js/files.js') }}"></script>
@endpush
