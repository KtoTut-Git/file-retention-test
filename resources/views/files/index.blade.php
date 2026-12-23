@extends('layouts.app')

@section('title', 'Files')

@push('styles')
    <style>
        #files-table .file-name { min-width: 12rem; }
        #alerts .alert { overflow-wrap: anywhere; }
        /* Below lg the relative hint goes under the date so that the table fits 768 px. */
        @media (max-width: 991.98px) {
            #files-table .expires-cell .js-relative { display: block; }
        }
        /* Below md the table must fit 375 px without scrolling: tighter cells, smaller date. */
        @media (max-width: 767.98px) {
            #files-table > :not(caption) > * > * { padding: .5rem .375rem; }
            #files-table .file-name { min-width: 10rem; }
            #files-table .expires-cell { font-size: .875em; }
        }
    </style>
@endpush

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
                    <th class="text-end d-none d-md-table-cell">Size</th>
                    <th class="d-none d-md-table-cell">Uploaded</th>
                    <th>Deleted automatically</th>
                    <th class="text-end"><span class="d-none d-md-inline">Actions</span><span class="visually-hidden d-md-none">Actions</span></th>
                </tr>
                </thead>
                <tbody>
                @forelse($files as $file)
                    <tr data-name="{{ $file->safeName() }}">
                        <td>
                            <div class="file-name d-flex align-items-start gap-1">
                                <div class="name-clamp">
                                    <a href="{{ route('files.download', $file) }}" title="{{ $file->safeName() }}">{{ $file->safeName() }}</a>
                                </div>
                                <span class="badge text-bg-secondary ms-1 mt-1 text-uppercase flex-shrink-0 d-none d-md-inline-block">{{ $file->extension }}</span>
                            </div>
                            <div class="small text-secondary d-md-none">{{ strtoupper($file->extension) }} &middot; {{ $file->humanSize() }}</div>
                        </td>
                        <td class="text-end text-nowrap d-none d-md-table-cell">{{ $file->humanSize() }}</td>
                        <td class="text-nowrap d-none d-md-table-cell">@include('files.partials.time', ['at' => $file->created_at])</td>
                        <td class="text-nowrap expires-cell">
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
