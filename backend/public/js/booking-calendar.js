// Arrow-key movement between booking-calendar day links. Progressive
// enhancement only: every available/full day is already a plain link,
// so Tab/Enter work without this script. Left/right move one linked
// day, up/down move a week (same weekday) when that day is linked.
(function () {
    'use strict';
    var grid = document.querySelector('.booking-calendar-grid');
    if (!grid) return;
    var links = Array.prototype.slice.call(grid.querySelectorAll('a.booking-calendar-day[data-date]'));
    if (!links.length) return;
    var byDate = {};
    links.forEach(function (link) { byDate[link.dataset.date] = link; });

    function shiftDate(key, days) {
        var parts = key.split('-').map(Number);
        var date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2] + days));
        return date.toISOString().slice(0, 10);
    }

    grid.addEventListener('keydown', function (event) {
        var link = event.target.closest ? event.target.closest('a.booking-calendar-day') : null;
        if (!link) return;
        var target = null;
        if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
            target = links[links.indexOf(link) + (event.key === 'ArrowRight' ? 1 : -1)] || null;
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            target = byDate[shiftDate(link.dataset.date, event.key === 'ArrowDown' ? 7 : -7)] || null;
        }
        if (target) {
            event.preventDefault();
            target.focus();
        }
    });
})();
