// Shared time formatting for all pages: "YYYY.MM.DD HH:MM:SS" in the browser's time zone,
// with the same moment in UTC, in the same format, in the title attribute.
(function (global) {
    function pad(n) {
        return String(n).padStart(2, '0');
    }

    function toDate(value) {
        return value instanceof Date ? value : new Date(value);
    }

    function datePart(d, utc) {
        return utc
            ? d.getUTCFullYear() + '.' + pad(d.getUTCMonth() + 1) + '.' + pad(d.getUTCDate())
            : d.getFullYear() + '.' + pad(d.getMonth() + 1) + '.' + pad(d.getDate());
    }

    function timePart(d, utc) {
        return utc
            ? pad(d.getUTCHours()) + ':' + pad(d.getUTCMinutes()) + ':' + pad(d.getUTCSeconds())
            : pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
    }

    const AppTime = {
        /** "YYYY.MM.DD HH:MM:SS", browser time zone */
        local: function (value) {
            const d = toDate(value);
            return datePart(d, false) + ' ' + timePart(d, false);
        },

        /** "HH:MM:SS", browser time zone */
        clock: function (value) {
            return timePart(toDate(value), false);
        },

        /** "YYYY.MM.DD HH:MM:SS UTC" */
        utc: function (value) {
            const d = toDate(value);
            return datePart(d, true) + ' ' + timePart(d, true) + ' UTC';
        },

        /** Distance to a future moment without seconds: "in 23 h 52 min", "in 5 min", "in less than a minute". */
        relative: function (value, now) {
            const minutes = Math.floor((toDate(value).getTime() - (now ? toDate(now) : new Date()).getTime()) / 60000);
            if (minutes < 0) {
                return 'due for deletion';
            }
            if (minutes < 1) {
                return 'in less than a minute';
            }
            const h = Math.floor(minutes / 60);
            const m = minutes % 60;
            return 'in ' + (h ? h + ' h ' : '') + m + ' min';
        },

        /**
         * Countdown of a scheduled deletion, rounded to the nearest minute so that a fresh 120 s window reads
         * "Deleting in 2 min" (not 1): "Deleting in 2 min", "Deleting in 1 min", "Deleting in less than a minute",
         * then "Deleting now..." until the page sees the deletion.
         */
        countdown: function (value, now) {
            const seconds = (toDate(value).getTime() - (now ? toDate(now) : new Date()).getTime()) / 1000;
            if (seconds <= 0) {
                return 'Deleting now...';
            }
            if (seconds < 60) {
                return 'Deleting in less than a minute';
            }
            const minutes = Math.round(seconds / 60);
            const h = Math.floor(minutes / 60);
            return 'Deleting in ' + (h ? h + ' h ' : '') + (minutes % 60) + ' min';
        },

        /**
         * <time datetime="ISO UTC" title="... UTC">local text</time>
         * @param {'local'|'clock'} format
         */
        element: function (value, format) {
            const d = toDate(value);
            const el = document.createElement('time');
            el.className = 'text-nowrap';
            el.dateTime = d.toISOString();
            el.title = AppTime.utc(d);
            el.textContent = format === 'clock' ? AppTime.clock(d) : AppTime.local(d);
            return el;
        },

        /** Formats server-rendered <time class="js-time" datetime="..."> elements and relative hints inside root. */
        localize: function (root) {
            (root || document).querySelectorAll('time.js-time[datetime]').forEach(function (el) {
                el.title = AppTime.utc(el.dateTime);
                el.textContent = AppTime.local(el.dateTime);
            });
            AppTime.refreshRelative(root);
        },

        refreshRelative: function (root) {
            (root || document).querySelectorAll('.js-relative[data-until]').forEach(function (el) {
                el.textContent = '(' + AppTime.relative(el.dataset.until) + ')';
            });
            (root || document).querySelectorAll('.js-countdown[data-until]').forEach(function (el) {
                el.textContent = AppTime.countdown(el.dataset.until);
                el.title = AppTime.utc(el.dataset.until);
            });
        }
    };

    global.AppTime = AppTime;

    if (typeof document !== 'undefined') {
        document.addEventListener('DOMContentLoaded', function () {
            AppTime.localize(document);
            setInterval(function () { AppTime.refreshRelative(document); }, 30000);
        });
    }
})(typeof window !== 'undefined' ? window : globalThis);
