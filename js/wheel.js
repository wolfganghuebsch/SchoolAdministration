/*
 * SchoolAdministration: the mouse wheel over a form field scrolls the page.
 *
 * Browsers (e.g. Firefox on Linux) change the value of a drop-down list
 * (and of number/date/time fields) when the wheel turns over it, so the
 * page stops scrolling and a time or duration changes unnoticed. The UI
 * framework has nothing for this, hence this small script:
 * - drop-down list: the page scrolls, the value never changes by the wheel
 *   (clicking its label focuses it, so "focused" does not mean "chosen";
 *   an opened list scrolls its options as usual, the event goes there);
 * - field without focus: the page scrolls, the value stays;
 * - focused number/date/time field: it loses the focus, the page scrolls.
 * List boxes (several rows visible) scroll themselves as usual.
 */
(function () {
    'use strict';
    if (window.xsaWheel) {
        return;
    }
    window.xsaWheel = true;
    var FIELDS = 'select, input[type="number"], input[type="date"], input[type="time"], input[type="datetime-local"]';

    // the element that scrolls the page (ILIAS may scroll a container instead of the window)
    function scroller(el) {
        for (var p = el.parentElement; p && p !== document.body; p = p.parentElement) {
            var overflow = window.getComputedStyle(p).overflowY;
            if ((overflow === 'auto' || overflow === 'scroll') && p.scrollHeight > p.clientHeight) {
                return p;
            }
        }
        return document.scrollingElement || document.documentElement;
    }

    document.addEventListener('wheel', function (e) {
        var field = e.target && e.target.closest ? e.target.closest(FIELDS) : null;
        if (!field || e.ctrlKey || field.multiple || field.size > 1) {
            return;
        }
        if (document.activeElement === field && field.tagName !== 'SELECT') {
            field.blur();
        }
        e.preventDefault();
        var factor = e.deltaMode === 1 ? 16 : (e.deltaMode === 2 ? window.innerHeight : 1);
        scroller(field).scrollBy(e.deltaX * factor, e.deltaY * factor);
    }, {passive: false, capture: true});
})();
