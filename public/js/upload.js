$(function () {
    const $form = $('#upload-form');
    const $input = $('#file-input');
    const $button = $('#upload-button');
    const $results = $('#upload-results');
    const maxBytes = Number($form.data('max-bytes'));
    const allowed = ['pdf', 'docx'];

    function formatSize(bytes) {
        return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.ceil(bytes / 1024) + ' KB';
    }

    function addRow(file) {
        const $row = $(
            '<li class="list-group-item">' +
                '<div class="d-flex justify-content-between"><span class="name text-break"></span><small class="text-secondary size"></small></div>' +
                '<div class="progress mt-2" role="progressbar" style="height: 6px"><div class="progress-bar" style="width: 0%"></div></div>' +
                '<div class="small mt-1 status text-secondary">Waiting...</div>' +
            '</li>'
        );
        $row.find('.name').text(file.name);
        $row.find('.size').text(formatSize(file.size));
        $results.prepend($row);
        return $row;
    }

    function finish($row, ok, message) {
        $row.find('.progress').remove();
        $row.find('.status').removeClass('text-secondary').addClass(ok ? 'text-success' : 'text-danger').text(message);
    }

    // Client-side checks are only for quick feedback; the server validates the real MIME type.
    function clientError(file) {
        const ext = file.name.split('.').pop().toLowerCase();
        if (!allowed.includes(ext)) {
            return 'Only PDF and DOCX files are allowed.';
        }
        if (file.size > maxBytes) {
            return 'The file must not be larger than ' + formatSize(maxBytes) + '.';
        }
        return null;
    }

    function upload(file) {
        const $row = addRow(file);
        const error = clientError(file);
        if (error) {
            finish($row, false, error);
            return $.Deferred().resolve().promise();
        }

        const data = new FormData();
        data.append('file', file);

        return $.ajax({
            url: $form.data('url'),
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
            const expires = new Date(response.data.expires_at).toLocaleString();
            finish($row, true, 'Uploaded. Will be deleted at ' + expires + '.');
        }).fail(function (xhr) {
            const json = xhr.responseJSON || {};
            const message = (json.errors && json.errors.file && json.errors.file[0])
                || json.message
                || (xhr.status === 413 ? 'The file is too large.' : 'Upload failed (HTTP ' + xhr.status + ').');
            finish($row, false, message);
        });
    }

    $form.on('submit', function (e) {
        e.preventDefault();
        const files = Array.from($input[0].files);
        if (!files.length) {
            return;
        }

        $button.prop('disabled', true);
        // Sequential uploads keep progress readable and avoid parallel 10 MB requests.
        files.reduce(function (chain, file) {
            return chain.then(function () {
                return upload(file).then(null, function () { return $.Deferred().resolve(); });
            });
        }, $.Deferred().resolve().promise()).always(function () {
            $button.prop('disabled', false);
            $input.val('');
        });
    });
});
