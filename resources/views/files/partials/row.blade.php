{{-- One row of the Files table; also served by GET /files/{uuid}/row for rows added without a reload. --}}
@php($pending = $state['state'] !== \App\Support\FileState::ACTIVE)
<tr data-uuid="{{ $file->uuid }}" data-name="{{ $file->safeName() }}" data-state="{{ $state['state'] }}"
    @class(['table-secondary text-body-secondary' => $pending])>
    <td>
        <div class="file-name d-flex align-items-start gap-1">
            <div class="name-clamp">
                <a href="{{ route('files.download', $file) }}" title="{{ $file->safeName() }}">{{ $file->safeName() }}</a>
            </div>
            <span class="badge text-bg-secondary ms-1 mt-1 text-uppercase flex-shrink-0 d-none d-md-inline-block">{{ $file->extension }}</span>
        </div>
        <div class="small text-secondary d-md-none">{{ strtoupper($file->extension) }} &middot; {{ $file->humanSize() }}</div>
        <div class="small text-secondary js-row-note">@if($state['state'] === \App\Support\FileState::SCHEDULED)<span class="js-countdown" data-until="{{ $state['delete_at'] }}">Deleting at {{ \Illuminate\Support\Carbon::parse($state['delete_at'])->utc()->format('Y.m.d H:i:s') }} UTC</span>@elseif($state['state'] === \App\Support\FileState::DELETING)Deleting...@endif</div>
    </td>
    <td class="text-end text-nowrap d-none d-md-table-cell">{{ $file->humanSize() }}</td>
    <td class="text-nowrap d-none d-md-table-cell">@include('files.partials.time', ['at' => $file->created_at])</td>
    <td class="text-nowrap expires-cell">
        @include('files.partials.time', ['at' => $file->expires_at])
        <small class="text-secondary js-relative" data-until="{{ $file->expires_at->toIso8601String() }}"></small>
    </td>
    <td class="text-end">
        <button type="button" @class(['btn btn-sm btn-link link-danger p-0 js-delete', 'd-none' => $pending])
                title="Delete" aria-label="Delete file"
                data-url="{{ route('files.destroy', $file) }}"><i class="bi bi-trash" aria-hidden="true"></i></button>
        <button type="button" @class(['btn btn-sm btn-link link-secondary p-0 js-restore', 'd-none' => $state['state'] !== \App\Support\FileState::SCHEDULED])
                title="Undo" aria-label="Undo delete"
                data-url="{{ route('files.restore', $file->uuid) }}"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i></button>
    </td>
</tr>
