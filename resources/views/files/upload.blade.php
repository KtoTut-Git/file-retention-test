@extends('layouts.app')

@section('title', 'Upload')

@push('styles')
    <style>
        .drop-zone { transition: background-color .15s, border-color .15s; border: 2px dashed transparent; }
        .drop-zone.is-dragover { border-color: var(--bs-primary); background-color: var(--bs-primary-bg-subtle); }
        .drop-target { border: 2px dashed var(--bs-border-color); }
        .drop-zone.is-dragover .drop-target { border-color: var(--bs-primary); }
        .upload-row .min-w-0 { min-width: 0; }
        .upload-row .wrap-anywhere { overflow-wrap: anywhere; }
        .upload-row .name, .upload-row .state-icon, .upload-row .size, .upload-row .actions { line-height: 1.5rem; }
        .upload-row .meta { width: 4.5rem; }
        .upload-row .status:empty { display: none; }
        .upload-row .actions { width: 1.5rem; }
    </style>
@endpush

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card shadow-sm drop-zone" id="drop-zone"
                 data-url="{{ route('files.store') }}" data-max-bytes="{{ $maxSizeKb * 1024 }}"
                 data-state-url="{{ route('files.state') }}">
                <div class="card-body">
                    <h1 class="h4 mb-3">Upload documents</h1>
                    <p class="text-secondary small mb-3">
                        PDF or DOCX, up to {{ intdiv($maxSizeKb, 1024) }} MB each.
                        Files are deleted automatically {{ \App\Models\StoredFile::TTL_HOURS }} hours after upload.
                    </p>
                    <div class="drop-target rounded-3 p-4 text-center">
                        <i class="bi bi-cloud-arrow-up fs-1 text-secondary" aria-hidden="true"></i>
                        <div class="mt-1">
                            <button type="button" class="btn btn-primary" id="choose-button">Choose files</button>
                        </div>
                        <div class="small text-secondary mt-2">or drop files here</div>
                        <input type="file" class="d-none" id="file-input" multiple
                               accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document">
                    </div>
                    <ul class="list-group mt-3" id="upload-results"></ul>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/file-sync.js') }}"></script>
    <script src="{{ asset('js/upload.js') }}"></script>
@endpush
