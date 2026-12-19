/**
 * DuoLabs_LeggerioReports: Duo Labs > Leggerio > Page Speed filters (0.7.4).
 * Applies the filters without the "Show" button, which stays in the form visually hidden (still there for keyboard
 * and screen reader users) and is shown as before without JavaScript.
 * - Radios (device, lab): at once on change.
 * - Selects (store view, period): at once when picked with the pointer. Browsers fire "change" for every arrow key
 *   on a focused select, so a keyboard change waits for Enter or for the select to lose focus.
 */
define([], function () {
    'use strict';

    return function (config, form) {
        var pointer = false,
            pending = null,
            submitted = false;

        function apply() {
            if (submitted) {
                return;
            }
            submitted = true;
            pending = null;
            form.classList.add('gl-report__filters--busy');
            form.submit();
        }

        form.classList.add('gl-report__filters--auto');
        form.addEventListener('pointerdown', function () {
            pointer = true;
        }, true);
        form.addEventListener('keydown', function (event) {
            pointer = false;
            if (event.key === 'Enter' && pending !== null && event.target === pending) {
                event.preventDefault();
                apply();
            }
        }, true);
        form.addEventListener('change', function (event) {
            if (event.target.tagName === 'SELECT' && !pointer) {
                pending = event.target;

                return;
            }
            apply();
        });
        form.addEventListener('focusout', function (event) {
            if (pending !== null && event.target === pending) {
                apply();
            }
        });
        // Back from the next page may restore this one from the back/forward cache, still dimmed.
        window.addEventListener('pageshow', function () {
            submitted = false;
            pending = null;
            form.classList.remove('gl-report__filters--busy');
        });
    };
});
