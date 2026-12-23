// Keeps open pages in sync.
// 1) BroadcastChannel: instant events between tabs of the same browser
//    (uploaded, scheduled, restored, deleted).
// 2) Polling GET /files/state: catches everything else (other browsers, the scheduler's deletions).
//    Every 30 s while the tab is visible, every 10 s while some row is waiting for deletion,
//    and once right away when the tab becomes visible again. Countdowns are computed locally (time.js).
(function (global) {
    const CHANNEL = 'file-storage-sync';
    const IDLE_MS = 30000;
    const PENDING_MS = 10000;
    const channel = 'BroadcastChannel' in global ? new BroadcastChannel(CHANNEL) : null;

    const FileSync = {
        /** @param {'uploaded'|'scheduled'|'restored'|'deleted'} type */
        publish: function (type, payload) {
            if (channel) {
                channel.postMessage(Object.assign({ type: type }, payload));
            }
        },

        subscribe: function (handler) {
            if (channel) {
                channel.addEventListener('message', function (e) { handler(e.data); });
            }
        },

        /**
         * @param {{url: string, knownUuids: function(): string[], afterId?: function(): ?number,
         *          hasPending: function(): boolean, onResult: function(object)}} options
         * @returns {{reschedule: function(), now: function()}}
         */
        startPolling: function (options) {
            let timer = null;
            let inFlight = false;

            function schedule() {
                clearTimeout(timer);
                timer = setTimeout(poll, options.hasPending() ? PENDING_MS : IDLE_MS);
            }

            function poll() {
                if (document.visibilityState !== 'visible') {
                    clearTimeout(timer); // resumed by visibilitychange
                    return;
                }
                const uuids = options.knownUuids();
                const afterId = options.afterId ? options.afterId() : null;
                if (inFlight || (!uuids.length && afterId === null)) {
                    schedule();
                    return;
                }

                inFlight = true;
                const data = { uuids: uuids };
                if (afterId !== null) {
                    data.after_id = afterId;
                }
                $.ajax({ url: options.url, method: 'GET', data: data, dataType: 'json' })
                    .done(options.onResult)
                    .always(function () {
                        inFlight = false;
                        schedule();
                    });
            }

            document.addEventListener('visibilitychange', function () {
                if (document.visibilityState === 'visible') {
                    poll();
                }
            });
            schedule();

            return { reschedule: schedule, now: poll };
        }
    };

    global.FileSync = FileSync;
})(window);
