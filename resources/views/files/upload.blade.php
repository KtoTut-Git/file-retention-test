@extends('layouts.app')

@section('title', 'Upload')

@section('content')
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card shadow-sm">
                <div class="card-body">
                    <h1 class="h4 mb-3">Upload documents</h1>
                    <p class="text-secondary small mb-3">
                        PDF or DOCX, up to {{ intdiv($maxSizeKb, 1024) }} MB each.
                        Files are deleted automatically {{ \App\Models\StoredFile::TTL_HOURS }} hours after upload.
                    </p>
                    <form id="upload-form" data-url="{{ route('files.store') }}" data-max-bytes="{{ $maxSizeKb * 1024 }}">
                        <div class="input-group">
                            <input type="file" class="form-control" id="file-input" name="file" multiple
                                   accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document">
                            <button type="submit" class="btn btn-primary" id="upload-button">Upload</button>
                        </div>
                    </form>
                    <ul class="list-group mt-3" id="upload-results"></ul>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/upload.js') }}"></script>
@endpush
