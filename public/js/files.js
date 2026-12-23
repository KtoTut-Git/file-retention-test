$(function () {
    const $alerts = $('#alerts');
    const $table = $('#files-table');
    const $tbody = $table.find('tbody');
    const live = Number($table.data('live')) === 1;
    let lastId = Number($table.data('last-id')) || 0;
    const AUTO_HIDE_MS = 5000;

    function withPeriod(text) {
        return /[.!?]$/.test(text) ? text : text + '.';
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
            // Each alert has its own timer, so a series of actions does not pile up messages.
            setTimeout(function () {
                $alert.fadeOut(600, function () { $alert.remove(); });
            }, AUTO_HIDE_MS);
        }
    }

    function rowOf(uuid) {
        return $tbody.children('tr').filter(function () { return this.dataset.uuid === uuid; });
    }

    // --- Row states: active, scheduled (countdown + Undo), deleting, deleted -------------------------------

    function setActive($row) {
        $row.attr('data-state', 'active').removeClass('table-secondary text-body-secondary');
        $row.find('.js-row-note').empty();
        $row.find('.js-delete').removeClass('d-none').prop('disabled', false);
        $row.find('.js-restore').addClass('d-none').prop('disabled', false);
    }

    function setScheduled($row, deleteAt) {
        $row.attr('data-state', 'scheduled').addClass('table-secondary text-body-secondary');
        const $countdown = $('<span class="js-countdown"></span>').attr('data-until', deleteAt);
        $row.find('.js-row-note').empty().append($countdown);
        AppTime.refreshRelative($row[0]);
        $row.find('.js-delete').addClass('d-none');
        $row.find('.js-restore').removeClass('d-none').prop('disabled', false);
    }

    function setDeleting($row) {
        $row.attr('data-state', 'deleting').addClass('table-secondary text-body-secondary');
        $row.find('.js-row-note').text('Deleting...');
        $row.find('.js-delete, .js-restore').addClass('d-none');
    }

    function setDeleted($row, deletedAt) {
        $row.attr('data-state', 'deleted').addClass('table-secondary text-body-secondary');
        const $link = $row.find('.name-clamp a');
        $link.replaceWith($('<span></span>').text($link.text()).attr('title', $link.attr('title')));
        const $note = $row.find('.js-row-note').empty().append(document.createTextNode(deletedAt ? 'Deleted at ' : 'Deleted'));
        if (deletedAt) {
            $note.append(AppTime.element(deletedAt, 'clock'));
        }
        $row.find('.js-delete, .js-restore').remove();
    }

    /** @param {{state: string, delete_at: ?string, deleted_at: ?string}} state */
    function applyState($row, state) {
        const current = $row.attr('data-state');
        if (state.state === current && state.state !== 'scheduled') {
            return;
        }
        if (state.state === 'active') {
            setActive($row);
        } else if (state.state === 'scheduled') {
            if (current !== 'scheduled' || $row.find('.js-countdown').attr('data-until') !== state.delete_at) {
                setScheduled($row, state.delete_at);
            }
        } else if (state.state === 'deleting') {
            setDeleting($row);
        } else if (current !== 'deleted') {
            setDeleted($row, state.deleted_at);
            FileSync.publish('deleted', { uuid: $row.data('uuid'), deleted_at: state.deleted_at });
        }
    }

    function hasPending() {
        return $tbody.children('tr[data-state="scheduled"], tr[data-state="deleting"]').length > 0;
    }

    // --- Rows added without a reload (rendered by the server with the same partial) ------------------------

    /** @returns {jQuery.Promise} resolved when the row is in place (or not needed) */
    function addRow(uuid, rowUrl) {
        if (!live || rowOf(uuid).length) {
            return $.Deferred().resolve().promise();
        }
        return $.get(rowUrl || '/files/' + uuid + '/row').then(function (html) {
            if (rowOf(uuid).length) {
                return;
            }
            $tbody.children('tr.js-empty').remove();
            const $row = $(html);
            $tbody.prepend($row);
            AppTime.localize($row[0]);
        }, function () {
            return $.Deferred().resolve(); // already deleted: nothing to show
        });
    }

    // --- Actions --------------------------------------------------------------------------------------------

    $table.on('click', '.js-delete', function () {
        const $button = $(this);
        const $row = $button.closest('tr');
        const name = $row.data('name');
        $button.prop('disabled', true);

        $.ajax({ url: $button.data('url'), method: 'DELETE', dataType: 'json' })
            .done(function (response) {
                if (response.status === 'scheduled') {
                    setScheduled($row, response.delete_at);
                    FileSync.publish('scheduled', { uuid: $row.data('uuid'), delete_at: response.delete_at });
                    poller.reschedule();
                    return;
                }

                // DELETE_GRACE_SECONDS=0: the deletion ran in this request.
                const at = AppTime.element(response.deleted_at || new Date(), 'clock');
                if (response.file_deleted) {
                    setDeleted($row, response.deleted_at);
                    FileSync.publish('deleted', { uuid: $row.data('uuid'), deleted_at: response.deleted_at });
                    showAlert(response.status === 'done' ? 'success' : 'warning', response.status === 'done'
                        ? [name + ' deleted at ', at, '. Notification queued.']
                        : [name + ' deleted at ', at, '. The notification will be retried automatically.'], false);
                    return;
                }

                $button.prop('disabled', false);
                if (response.status === 'in_process') {
                    setDeleting($row);
                    showAlert('warning', [name + ': deletion is already in progress (', at, ').'], false);
                } else {
                    showAlert('danger', [name + ': deletion failed at ', at, '. It will be retried automatically.'], true);
                }
            })
            .fail(function (xhr) {
                const at = AppTime.element(new Date(), 'clock');
                if (xhr.status === 404) {
                    setDeleted($row, null);
                    showAlert('info', [name + ' was already deleted (checked at ', at, ').'], false);
                    return;
                }
                $button.prop('disabled', false);
                showAlert('danger', [name + ': delete failed at ', at, ': ' +
                    withPeriod((xhr.responseJSON && xhr.responseJSON.message) || 'HTTP ' + xhr.status)], true);
            });
    });

    $table.on('click', '.js-restore', function () {
        const $button = $(this);
        const $row = $button.closest('tr');
        const name = $row.data('name');
        $button.prop('disabled', true);

        $.ajax({ url: $button.data('url'), method: 'POST', dataType: 'json' })
            .done(function () {
                setActive($row);
                FileSync.publish('restored', { uuid: $row.data('uuid') });
            })
            .fail(function (xhr) {
                const at = AppTime.element(new Date(), 'clock');
                showAlert('danger', [name + ': undo failed at ', at, ': ' +
                    withPeriod((xhr.responseJSON && xhr.responseJSON.message) || 'HTTP ' + xhr.status)], true);
                poller.now(); // show the real state (deleting / deleted)
            });
    });

    // --- Sync -----------------------------------------------------------------------------------------------

    FileSync.subscribe(function (event) {
        if (event.type === 'uploaded') {
            addRow(event.uuid, event.row_url);
            return;
        }
        const $row = rowOf(event.uuid);
        if (!$row.length) {
            return;
        }
        if (event.type === 'scheduled') {
            applyState($row, { state: 'scheduled', delete_at: event.delete_at });
        } else if (event.type === 'restored') {
            applyState($row, { state: 'active' });
        } else if (event.type === 'deleted' && $row.attr('data-state') !== 'deleted') {
            setDeleted($row, event.deleted_at);
        }
        poller.reschedule();
    });

    const poller = FileSync.startPolling({
        url: $table.data('state-url'),
        knownUuids: function () {
            return $tbody.children('tr[data-uuid]').not('[data-state="deleted"]').map(function () {
                return this.dataset.uuid;
            }).get();
        },
        afterId: function () { return live ? lastId : null; },
        hasPending: hasPending,
        onResult: function (result) {
            $.each(result.files || {}, function (uuid, state) {
                const $row = rowOf(uuid);
                if ($row.length) {
                    applyState($row, state);
                }
            });
            // Newest first from the server; prepend the oldest first, one after another, to keep the order.
            (result.new || []).slice().reverse().reduce(function (chain, file) {
                return chain.then(function () { return addRow(file.uuid, file.row_url); });
            }, $.Deferred().resolve().promise());
            if (result.last_id) {
                lastId = Math.max(lastId, result.last_id);
            }
        }
    });
});
