/*
 * SchoolAdministration, Notenabfrage: grid like a spreadsheet. The UI
 * framework has no grid input, hence this small script (no library).
 * Arrow keys move to the neighbour field, Enter/Shift+Enter one row
 * down/up, Tab is the browser's own. Entering a field selects its text.
 * Ctrl+V with several cells from Excel fills right and down from the
 * active field. Changed fields are marked; leaving with unsaved changes asks.
 */
(function () {
    'use strict';
    if (window.xsaGradeGrid) {
        return;
    }
    window.xsaGradeGrid = true;
    var dirty = false;
    var submitting = false;

    function isGrade(el) {
        return el && el.classList && el.classList.contains('xsa-grade');
    }

    /** A tick box in the sheet (Klassengeschäfte): space ticks, arrows move. */
    function isBox(el) {
        return el && el.type === 'checkbox';
    }

    function position(input) {
        var td = input.closest('td');
        var tr = td ? td.parentElement : null;
        return tr ? { row: tr, index: Array.prototype.indexOf.call(tr.children, td) } : null;
    }

    function inputAt(tr, index) {
        var td = tr && tr.children[index];
        return td ? td.querySelector('input.xsa-grade') : null;
    }

    /** Next field above/below in the same column (rows without one are skipped). */
    function vertical(input, step) {
        var pos = position(input);
        var tr = pos && (step > 0 ? pos.row.nextElementSibling : pos.row.previousElementSibling);
        while (tr) {
            var next = inputAt(tr, pos.index);
            if (next) {
                return next;
            }
            tr = step > 0 ? tr.nextElementSibling : tr.previousElementSibling;
        }
        return null;
    }

    /** Next field left/right in the same row (locked cells are skipped). */
    function horizontal(input, step) {
        var pos = position(input);
        if (!pos) {
            return null;
        }
        for (var i = pos.index + step; i >= 0 && i < pos.row.children.length; i += step) {
            var next = inputAt(pos.row, i);
            if (next) {
                return next;
            }
        }
        return null;
    }

    /** Grades of the scale (lower case), or null if any entry is allowed. */
    function scaleOf(input) {
        // a cell may have its own scale (e.g. "x" for crosses), else the table's
        var table = input.closest('table');
        var raw = input.getAttribute('data-scale') || (table ? table.getAttribute('data-scale') : null);
        if (!raw) {
            return null;
        }
        try {
            return JSON.parse(raw).map(function (l) { return String(l).trim().toLowerCase(); });
        } catch (e) {
            return null;
        }
    }

    function isValid(input) {
        var scale = scaleOf(input);
        var v = input.value.trim().toLowerCase();
        return scale === null || v === '' || scale.indexOf(v) >= 0;
    }

    /** Could still become a grade of the scale (e.g. "1" before "15"). */
    function isStart(input) {
        var scale = scaleOf(input);
        var v = input.value.trim().toLowerCase();
        return scale === null || v === '' || scale.some(function (l) { return l.indexOf(v) === 0; });
    }

    function mark(input) {
        var td = input.closest('td');
        if (td) {
            td.classList.toggle('xsa-dirty', isBox(input) ? input.checked !== input.defaultChecked : input.value !== input.defaultValue);
            td.classList.toggle('xsa-invalid', !isValid(input) && document.activeElement !== input);
        }
        dirty = true;
    }

    function go(target) {
        if (target) {
            target.focus();
            if (!isBox(target)) {
                target.select();
            }
        }
    }

    document.addEventListener('keydown', function (event) {
        var input = event.target;
        if (!isGrade(input) || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }
        var target = null;
        switch (event.key) {
            case 'Enter':
                // Enter never submits half a table by accident
                event.preventDefault();
                target = vertical(input, event.shiftKey ? -1 : 1);
                break;
            case 'ArrowDown':
                target = vertical(input, 1);
                break;
            case 'ArrowUp':
                target = vertical(input, -1);
                break;
            case 'ArrowLeft':
                target = horizontal(input, -1);
                break;
            case 'ArrowRight':
                target = horizontal(input, 1);
                break;
            default:
                return;
        }
        if (target) {
            event.preventDefault();
            go(target);
        }
    });

    // entering a field selects its text: typing replaces it, like in Excel
    document.addEventListener('focusin', function (event) {
        if (isGrade(event.target) && !isBox(event.target)) {
            event.target.select();
        }
    });

    // a key that can never give a grade of the scale (e.g. "z") is refused at once
    var previous = new WeakMap();
    document.addEventListener('beforeinput', function (event) {
        if (isGrade(event.target)) {
            previous.set(event.target, event.target.value);
        }
    });
    document.addEventListener('input', function (event) {
        var input = event.target;
        if (!isGrade(input)) {
            return;
        }
        if (!isBox(input) && event.inputType !== 'insertFromPaste' && !isStart(input)) {
            input.value = previous.has(input) ? previous.get(input) : input.defaultValue;
            var td = input.closest('td');
            if (td) {
                td.classList.add('xsa-refused');
                setTimeout(function () { td.classList.remove('xsa-refused'); }, 400);
            }
        }
        mark(input);
    });
    // leaving a field with an unfinished entry shows it red; the error box goes once all are right
    document.addEventListener('focusout', function (event) {
        if (isGrade(event.target)) {
            var td = event.target.closest('td');
            if (td) {
                td.classList.toggle('xsa-invalid', !isValid(event.target));
            }
            var form = event.target.form;
            var box = form ? form.querySelector('.xsa-grade-error') : null;
            if (box && !box.hidden && !form.querySelector('td.xsa-invalid')) {
                box.hidden = true;
            }
        }
    });

    // paste a block of cells from Excel: tab separates columns, new line rows
    document.addEventListener('paste', function (event) {
        var input = event.target;
        if (!isGrade(input) || !event.clipboardData) {
            return;
        }
        var text = event.clipboardData.getData('text/plain').replace(/\r/g, '').replace(/\n$/, '');
        if (text.indexOf('\t') < 0 && text.indexOf('\n') < 0) {
            return;
        }
        event.preventDefault();
        var rowStart = input;
        text.split('\n').forEach(function (line) {
            var field = rowStart;
            line.split('\t').forEach(function (value) {
                if (field && isBox(field)) {
                    // from Excel: anything in the cell ("x", "ja") is a tick
                    field.checked = value.trim() !== '';
                    mark(field);
                    field = horizontal(field, 1);
                } else if (field) {
                    field.value = value.trim();
                    mark(field);
                    field = horizontal(field, 1);
                }
            });
            rowStart = rowStart ? vertical(rowStart, 1) : null;
        });
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.querySelector || !form.querySelector('input.xsa-grade')) {
            return;
        }
        var wrong = Array.prototype.slice.call(form.querySelectorAll('input.xsa-grade')).filter(function (i) {
            return !isValid(i);
        });
        var box = form.querySelector('.xsa-grade-error');
        if (wrong.length > 0) {
            // no saving with a wrong grade: show it, go to the first one
            event.preventDefault();
            wrong.forEach(function (i) { i.closest('td').classList.add('xsa-invalid'); });
            if (box) {
                box.hidden = false;
            }
            wrong[0].focus();
            return;
        }
        submitting = true;
    });

    window.addEventListener('beforeunload', function (event) {
        if (dirty && !submitting) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
}());
