$(function () {
    const $alerts = $('#alerts');
    const $tbody = $('#files-table tbody');
    const AUTO_HIDE_MS = 5000;

    function withPeriod(text) {
        return /[.!?]$/.test(text) ? text : text + '.';
    }

    function removeRow($row) {
        $row.remove();
        if (!$tbody.children('tr').length) {
            $tbody.append('<tr><td colspan="5" class="text-center text-secondary py-4">No files yet.</td></tr>');
        }
    }

    /**
     * @param {string} type Bootstrap alert type
     * @param {Array<string|Node>} parts strings are inserted as text, nodes as is
     * @param {boolean} persistent errors stay until closed by the user
     */
    function showAlert(type, parts, persistent) {
        const $alert = $('<div class="alert alert-dismissible fade show" role="alert">' +
            '<span></span><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>');
        $alert.addClass('alert-' + type).find('span').append(parts.map(function (part) {
            return typeof part === 'string' ? document.createTextNode(part) : part;
        }));
        $alerts.prepend($alert);

        if (!persistent) {
            // Each alert has its own timer, so a series of deletions does not pile up messages.
            setTimeout(function () {
                $alert.fadeOut(600, function () { $alert.remove(); });
            }, AUTO_HIDE_MS);
        }
    }

    $('#files-table').on('click', '.js-delete', function () {
        const $button = $(this);
        const $row = $button.closest('tr');
        const name = $row.data('name');
        if (!window.confirm('Delete "' + name + '"?')) {
            return;
        }

        $button.prop('disabled', true);

        $.ajax({ url: $button.data('url'), method: 'DELETE', dataType: 'json' })
            .done(function (response) {
                const at = AppTime.element(response.deleted_at || new Date(), 'clock');
                if (response.file_deleted) {
                    $row.fadeOut(200, function () { removeRow($row); });
                    if (response.status === 'done') {
                        showAlert('success', [name + ' deleted at ', at, '. Notification queued.'], false);
                    } else {
                        showAlert('warning', [name + ' deleted at ', at, '. The notification will be retried automatically.'], false);
                    }
                    return;
                }

                $button.prop('disabled', false);
                if (response.status === 'in_process') {
                    showAlert('warning', [name + ': deletion is already in progress (', at, ').'], false);
                } else {
                    showAlert('danger', [name + ': deletion failed at ', at, '. It will be retried automatically.'], true);
                }
            })
            .fail(function (xhr) {
                const at = AppTime.element(new Date(), 'clock');
                if (xhr.status === 404) {
                    removeRow($row);
                    showAlert('info', [name + ' was already deleted (checked at ', at, ').'], false);
                    return;
                }
                $button.prop('disabled', false);
                showAlert('danger', [name + ': delete failed at ', at, ': ' +
                    withPeriod((xhr.responseJSON && xhr.responseJSON.message) || 'HTTP ' + xhr.status)], true);
            });
    });
});
