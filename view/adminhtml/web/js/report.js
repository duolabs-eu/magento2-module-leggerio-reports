/**
 * DuoLabs_LeggerioReports: Duo Labs > Leggerio > Page Speed (0.7.9).
 * Progressive: every control is a link that works without JavaScript (the server filters the page results by the
 * `change` parameter and the panels are <details>). With JavaScript:
 * - the score change filter (summary legend and the filter above the page results) shows and hides the rows in place
 *   and keeps the address in step, so a reload or a shared link shows the same;
 * - "Test history" and "All metrics" open their panel before the browser scrolls to it.
 */
define([], function () {
    'use strict';

    return function (config, root) {
        var results = root.querySelector('#gl-report-results');

        function applyChange(group) {
            var rows = root.querySelectorAll('tr[data-gl-group]'),
                empty = root.querySelector('tr[data-gl-empty]'),
                shown = 0,
                i;

            for (i = 0; i < rows.length; i++) {
                rows[i].hidden = group !== 'all' && rows[i].getAttribute('data-gl-group') !== group;
                shown += rows[i].hidden ? 0 : 1;
            }
            if (empty) {
                empty.hidden = shown > 0;
            }
            root.querySelectorAll('[data-gl-change]').forEach(function (link) {
                if (link.getAttribute('data-gl-change') === group) {
                    link.setAttribute('aria-current', 'true');
                } else {
                    link.removeAttribute('aria-current');
                }
            });
        }

        root.addEventListener('click', function (event) {
            var link = event.target.closest('a[data-gl-change], a[data-gl-open]'),
                panel,
                group;

            if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            if (link.hasAttribute('data-gl-open')) {
                panel = document.getElementById(link.getAttribute('data-gl-open'));
                if (panel && panel.tagName === 'DETAILS') {
                    panel.open = true;
                }

                return;
            }
            group = link.getAttribute('data-gl-change');
            // A second click on the active group of the summary legend shows all pages again.
            if (link.getAttribute('aria-current') === 'true' && group !== 'all' && !link.closest('nav')) {
                group = 'all';
            }
            event.preventDefault();
            applyChange(group);
            if (window.history && window.history.replaceState) {
                window.history.replaceState(null, '', (root.querySelector(
                    'nav a[data-gl-change="' + group + '"]'
                ) || link).href);
            }
            if (results && !link.closest('#gl-report-results')) {
                results.scrollIntoView({block: 'start'});
            }
        });
    };
});
