$(function () {
    const $alerts = $('#alerts');
    const $tbody = $('#files-table tbody');

    function removeRow($row) {
        $row.remove();
        if (!$tbody.children('tr').length) {
            $tbody.append('<tr><td colspan="5" class="text-center text-secondary py-4">No files yet.</td></tr>');
        }
    }

    function showAlert(type, text) {
        const $alert = $('<div class="alert alert-dismissible fade show" role="alert">' +
            '<span></span><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>');
        $alert.addClass('alert-' + type).find('span').text(text);
        $alerts.prepend($alert);
    }

    $('#files-table').on('click', '.js-delete', function () {
        const $button = $(this);
        const $row = $button.closest('tr');
        if (!window.confirm('Delete "' + $row.data('name') + '"?')) {
            return;
        }

        $button.prop('disabled', true).text('Deleting...');

        $.ajax({ url: $button.data('url'), method: 'DELETE', dataType: 'json' })
            .done(function (response) {
                if (response.file_deleted) {
                    $row.fadeOut(200, function () { removeRow($row); });
                    showAlert(response.status === 'done' ? 'success' : 'warning', response.message);
                } else {
                    $button.prop('disabled', false).text('Delete');
                    showAlert('warning', response.message);
                }
            })
            .fail(function (xhr) {
                const removed = xhr.status === 404;
                if (removed) {
                    removeRow($row);
                } else {
                    $button.prop('disabled', false).text('Delete');
                }
                showAlert(removed ? 'info' : 'danger',
                    removed ? 'The file was already deleted.' : ((xhr.responseJSON && xhr.responseJSON.message) || 'Delete failed.'));
            });
    });
});
