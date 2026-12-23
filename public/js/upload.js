$(function () {
    const $zone = $('#drop-zone');
    const $input = $('#file-input');
    const $results = $('#upload-results');
    const maxBytes = Number($zone.data('max-bytes'));
    const allowed = ['pdf', 'docx'];
    // Sequential uploads keep progress readable and avoid parallel 10 MB requests;
    // files added while an upload runs are appended to the same chain.
    let queue = $.Deferred().resolve().promise();
    let dragDepth = 0;

    function formatSize(bytes) {
        return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.ceil(bytes / 1024) + ' KB';
    }

    // State icon before the file name: [classes, title / aria-label]
    const STATES = {
        uploaded: ['bi-check-circle text-success', 'Uploaded'],
        rejected: ['bi-x-circle text-danger', 'Rejected'],
        uploadFailed: ['bi-x-circle text-danger', 'Upload failed'],
        deleted: ['bi-dash-circle text-secondary', 'Deleted'],
        deleteFailed: ['bi-exclamation-circle text-danger', 'Delete failed'],
        deletePending: ['bi-exclamation-circle text-warning', 'Deletion in progress']
    };

    function addRow(file) {
        const $row = $(
            '<li class="list-group-item upload-row">' +
                '<div class="d-flex align-items-start gap-3">' +
                    '<div class="flex-grow-1 min-w-0 wrap-anywhere">' +
                        '<div class="d-flex"><i class="state-icon bi d-none me-1 flex-shrink-0" role="img"></i>' +
                            '<div class="name-clamp min-w-0"><span class="name"></span></div></div>' +
                        '<div class="progress mt-2" role="progressbar" style="height: 6px"><div class="progress-bar" style="width: 0%"></div></div>' +
                        '<div class="small mt-1 status text-secondary">Waiting...</div>' +
                    '</div>' +
                    '<div class="meta text-end flex-shrink-0">' +
                        '<small class="size d-block text-secondary text-nowrap"></small>' +
                        '<small class="event-time d-block text-secondary text-nowrap"></small>' +
                    '</div>' +
                    '<div class="actions text-end flex-shrink-0"></div>' +
                '</div>' +
            '</li>'
        );
        $row.find('.name').text(file.name).attr('title', file.name);
        $row.find('.size').text(formatSize(file.size));
        $results.prepend($row);
        return $row;
    }

    function withPeriod(text) {
        return /[.!?]$/.test(text) ? text : text + '.';
    }

    /** @param {string|Array<string|Node>} message strings are inserted as text, nodes (e.g. <time>) as is */
    function setStatus($row, cssClass, message) {
        const parts = Array.isArray(message) ? message : [message];
        $row.find('.status').removeClass('text-secondary text-success text-danger text-warning').addClass(cssClass)
            .empty().append(parts.map(function (part) {
                return typeof part === 'string' ? document.createTextNode(part) : part;
            }));
    }

    /** Sets the state icon, the left-hand text and the time of the event under the file size. */
    function setState($row, state, cssClass, message, at) {
        const icon = STATES[state];
        $row.find('.state-icon').attr({ class: 'state-icon bi me-1 flex-shrink-0 ' + icon[0], title: icon[1], 'aria-label': icon[1] });
        $row.find('.progress').remove();
        setStatus($row, cssClass, message);
        $row.find('.event-time').empty().append(AppTime.element(at, 'clock'));
    }

    function reject($row, reason) {
        setState($row, 'rejected', 'text-danger', withPeriod(reason), new Date());
    }

    function markUploaded($row, data) {
        const $link = $('<a></a>').attr({ href: data.download_url, title: data.name }).text(data.name);
        $row.find('.name').empty().attr('title', data.name).append($link);
        $row.find('.actions').append(
            $('<button type="button" class="btn btn-sm btn-link link-danger p-0 js-delete" title="Delete" aria-label="Delete file">' +
                '<i class="bi bi-trash" aria-hidden="true"></i></button>').data({ url: data.delete_url, name: data.name })
        );
        setState($row, 'uploaded', 'text-success', ['Will be deleted at ', AppTime.element(data.expires_at, 'local')], data.uploaded_at);
    }

    function markDeleted($row, at, note) {
        $row.addClass('list-group-item-secondary text-body-secondary');
        $row.find('.name').text($row.find('.name').text());
        $row.find('.actions').empty();
        setState($row, 'deleted', 'text-secondary', note || '', at);
    }

    // Client-side checks are only for quick feedback; the server validates every file again.
    function clientError(file) {
        const ext = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';
        if (!allowed.includes(ext)) {
            return 'Only PDF and DOCX files are allowed.';
        }
        if (file.size > maxBytes) {
            return 'The file must not be larger than ' + formatSize(maxBytes) + '.';
        }
        return null;
    }

    function upload(file, $row) {
        const data = new FormData();
        data.append('file', file);
        setStatus($row, 'text-secondary', 'Uploading...');

        return $.ajax({
            url: $zone.data('url'),
            method: 'POST',
            data: data,
            processData: false,
            contentType: false,
            dataType: 'json',
            xhr: function () {
                const xhr = new window.XMLHttpRequest();
                xhr.upload.addEventListener('progress', function (e) {
                    if (e.lengthComputable) {
                        $row.find('.progress-bar').css('width', Math.round(e.loaded / e.total * 100) + '%');
                    }
                });
                return xhr;
            }
        }).done(function (response) {
            markUploaded($row, response.data);
        }).fail(function (xhr) {
            const json = xhr.responseJSON || {};
            if (xhr.status === 422 || xhr.status === 413) {
                reject($row, (json.errors && json.errors.file && json.errors.file[0]) || json.message || 'The file is too large.');
                return;
            }
            setState($row, 'uploadFailed', 'text-danger', withPeriod(json.message || 'Upload failed (HTTP ' + xhr.status + ')'), new Date());
        });
    }

    function addFiles(fileList) {
        Array.from(fileList).forEach(function (file) {
            const $row = addRow(file);
            const error = clientError(file);
            if (error) {
                reject($row, error);
                return;
            }
            queue = queue.then(function () {
                return upload(file, $row).then(null, function () { return $.Deferred().resolve(); });
            });
        });
    }

    $('#choose-button').on('click', function () {
        $input.trigger('click');
    });

    $input.on('change', function () {
        addFiles(this.files);
        // Reset so that choosing the same file again fires "change" (e.g. re-upload after delete).
        $input.val('');
    });

    function hasFiles(e) {
        const types = e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.types;
        return !!types && Array.from(types).includes('Files');
    }

    $zone.on('dragenter', function (e) {
        if (!hasFiles(e)) {
            return;
        }
        e.preventDefault();
        dragDepth++;
        $zone.addClass('is-dragover');
    }).on('dragover', function (e) {
        if (hasFiles(e)) {
            e.preventDefault();
            e.originalEvent.dataTransfer.dropEffect = 'copy';
        }
    }).on('dragleave', function () {
        dragDepth = Math.max(0, dragDepth - 1);
        if (!dragDepth) {
            $zone.removeClass('is-dragover');
        }
    }).on('drop', function (e) {
        e.preventDefault();
        dragDepth = 0;
        $zone.removeClass('is-dragover');
        addFiles(e.originalEvent.dataTransfer.files);
    });

    // A file dropped next to the card must not make the browser navigate away to it.
    $(document).on('dragover drop', function (e) {
        if (hasFiles(e)) {
            e.preventDefault();
        }
    });

    $results.on('click', '.js-delete', function () {
        const $button = $(this);
        const $row = $button.closest('li');
        if (!window.confirm('Delete "' + $button.data('name') + '"?')) {
            return;
        }

        $button.prop('disabled', true);
        $.ajax({ url: $button.data('url'), method: 'DELETE', dataType: 'json' })
            .done(function (response) {
                const at = response.deleted_at || new Date();
                if (response.file_deleted) {
                    markDeleted($row, at, response.status === 'done' ? '' : 'The notification will be retried automatically.');
                    return;
                }
                $button.prop('disabled', false);
                if (response.status === 'in_process') {
                    setState($row, 'deletePending', 'text-warning', 'Deletion is already in progress.', at);
                } else {
                    setState($row, 'deleteFailed', 'text-danger', 'Deletion failed; it will be retried automatically.', at);
                }
            })
            .fail(function (xhr) {
                if (xhr.status === 404) {
                    markDeleted($row, new Date(), 'The file was already deleted.');
                    return;
                }
                $button.prop('disabled', false);
                setState($row, 'deleteFailed', 'text-danger',
                    withPeriod((xhr.responseJSON && xhr.responseJSON.message) || 'Delete failed (HTTP ' + xhr.status + ')'), new Date());
            });
    });
});
