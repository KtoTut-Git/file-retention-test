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

    function addRow(file) {
        const $row = $(
            '<li class="list-group-item upload-row">' +
                '<div class="d-flex align-items-start gap-3">' +
                    '<div class="flex-grow-1 min-w-0 text-break"><span class="name"></span>' +
                        '<div class="progress mt-2" role="progressbar" style="height: 6px"><div class="progress-bar" style="width: 0%"></div></div>' +
                        '<div class="small mt-1 status text-secondary">Waiting...</div>' +
                    '</div>' +
                    '<small class="size text-secondary text-nowrap text-end flex-shrink-0"></small>' +
                    '<div class="actions text-end flex-shrink-0"></div>' +
                '</div>' +
            '</li>'
        );
        $row.find('.name').text(file.name);
        $row.find('.size').text(formatSize(file.size));
        $results.prepend($row);
        return $row;
    }

    function setStatus($row, cssClass, message) {
        $row.find('.status').removeClass('text-secondary text-success text-danger text-warning').addClass(cssClass).text(message);
    }

    function finish($row, ok, message) {
        $row.find('.progress').remove();
        setStatus($row, ok ? 'text-success' : 'text-danger', message);
    }

    function markUploaded($row, data) {
        const $link = $('<a></a>').attr('href', data.download_url).text(data.name);
        $row.find('.name').empty().append($link);
        $row.find('.actions').append(
            $('<button type="button" class="btn btn-sm btn-link link-danger p-0 js-delete" title="Delete" aria-label="Delete file">' +
                '<i class="bi bi-trash" aria-hidden="true"></i></button>').data({ url: data.delete_url, name: data.name })
        );
        const expires = new Date(data.expires_at).toLocaleString();
        finish($row, true, 'Uploaded. Will be deleted at ' + expires + '.');
    }

    function markDeleted($row, note) {
        $row.addClass('list-group-item-secondary text-body-secondary');
        $row.find('.name').text($row.find('.name').text());
        $row.find('.actions').empty();
        setStatus($row, 'text-secondary', note ? 'Deleted. ' + note : 'Deleted');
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
            const message = (json.errors && json.errors.file && json.errors.file[0])
                || json.message
                || (xhr.status === 413 ? 'The file is too large.' : 'Upload failed (HTTP ' + xhr.status + ').');
            finish($row, false, message);
        });
    }

    function addFiles(fileList) {
        Array.from(fileList).forEach(function (file) {
            const $row = addRow(file);
            const error = clientError(file);
            if (error) {
                finish($row, false, error);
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
                if (response.file_deleted) {
                    markDeleted($row, response.status === 'done' ? '' : response.message);
                } else {
                    $button.prop('disabled', false);
                    setStatus($row, 'text-warning', response.message);
                }
            })
            .fail(function (xhr) {
                if (xhr.status === 404) {
                    markDeleted($row, 'The file was already deleted.');
                    return;
                }
                $button.prop('disabled', false);
                setStatus($row, 'text-danger', (xhr.responseJSON && xhr.responseJSON.message) || 'Delete failed.');
            });
    });
});
