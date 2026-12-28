/*
 * SchoolAdministration, Klassenbuch: colours a row by its mark, shows the
 * minutes only for "V" (every tap on it adds 5, another mark clears them), a
 * second tap takes a mark back, "Alle anwesend" fills only the empty ones,
 * Enter in a remark goes one row down. Every change is saved shortly after it,
 * closing the hour needs a mark for everybody, leaving asks only if something
 * could not be saved. Einrichten:
 * add and remove periods. Administration: rows for the number of hours.
 */
(function () {
    'use strict';
    if (window.xsaClassBook) {
        return;
    }
    window.xsaClassBook = true;
    var dirty = false;
    var timer = null;
    var running = null;

    function main() {
        return document.querySelector('.xsa-cb-form[data-auto]');
    }

    /** What happened to the last change, beside the date. */
    function state(name, time) {
        var form = main();
        var line = document.querySelector('.xsa-cb-state');
        line.textContent = form.getAttribute('data-' + name).replace('%s', time || '');
        line.classList.toggle('xsa-cb-failed', name === 'failed' || name === 'gone' || name === 'out');
    }

    /** Something changed: save it when the hand rests for a moment. */
    function touched() {
        dirty = true;
        clearTimeout(timer);
        timer = setTimeout(save, 700);
    }

    /** One row as it is on the page: [mark, minutes, remark]. */
    function read(row) {
        var chosen = row.querySelector('.xsa-cb-mark:checked');
        var here = row.querySelector('.xsa-cb-here');
        var mark = chosen ? chosen.value : '';
        if (here) {
            mark = row.querySelector('.xsa-cb-ignore').checked ? 'I' : (here.checked ? 'x' : '');
        }
        var minutes = row.querySelector('.xsa-cb-minutes input');
        return [mark, minutes && mark === 'V' ? minutes.value : '', row.querySelector('.xsa-cb-note').value];
    }

    /** Writes a text unless somebody is typing there or it was changed since it was sent. */
    function put(field, sent, value) {
        if (field !== document.activeElement && field.value === sent && field.value.trim() !== value) {
            field.value = value;
        }
    }

    /** The hour as stored now: what somebody else entered appears, what was changed here since stays. */
    function apply(form, sent, answer) {
        form.querySelectorAll('tbody tr').forEach(function (row, i) {
            var id = row.querySelector('input[name="cb_rows[]"]').value;
            var now = answer.marks[id] || {mark: '', minutes: 0, note: ''};
            var page = read(row);
            var was = sent.rows[i];
            row.querySelector('input[name="cb_was[mark][' + id + ']"]').value = now.mark + ':' + now.minutes;
            row.querySelector('input[name="cb_was[note][' + id + ']"]').value = now.note;
            put(row.querySelector('.xsa-cb-note'), was[2], now.note);
            if (page[0] !== was[0] || page[1] !== was[1]) {
                return;
            }
            var cell = row.querySelector('.xsa-cb-cell');
            if (row.querySelector('.xsa-cb-here')) {
                row.querySelector('.xsa-cb-here').checked = now.mark === 'x' || now.mark === 'V';
                row.querySelector('.xsa-cb-ignore').checked = now.mark === 'I';
                return;
            }
            cell.querySelectorAll('.xsa-cb-mark').forEach(function (radio) {
                radio.checked = radio.value === now.mark;
            });
            var minutes = row.querySelector('.xsa-cb-minutes input');
            if (minutes !== document.activeElement) {
                minutes.value = now.minutes > 0 ? now.minutes : '';
            }
            refresh(cell);
        });
        Object.keys(sent.lesson).forEach(function (name) {
            form.querySelector('[name="cb_was[' + name + ']"]').value = answer.lesson[name];
            put(form.querySelector('[name="cb_' + name + '"]'), sent.lesson[name], answer.lesson[name]);
        });
        form.querySelector('.xsa-cb-by').textContent = answer.by;
        form.toggleAttribute('data-closed', answer.closed);
        noGuess();
        check();
    }

    /** Entschuldigen: a day as it is on the page; none of E, A, U chosen is "F" again, "" several marks untouched. */
    function chosen(row) {
        var radio = row.querySelector('.xsa-cb-excuse:checked');
        return radio ? radio.value : (row.getAttribute('data-was-mark') === '' ? '' : 'F');
    }

    function choose(row, mark) {
        row.querySelectorAll('.xsa-cb-excuse').forEach(function (radio) {
            radio.checked = radio.value === mark;
        });
    }

    /** Only the days changed on the page. */
    function excuses(form) {
        var body = new URLSearchParams();
        form.querySelectorAll('tr[data-day]').forEach(function (row) {
            var note = row.querySelector('.xsa-cb-note');
            var name = 'cb_excuse[' + row.getAttribute('data-student') + '][' + row.getAttribute('data-day') + ']';
            if (!note) {
                return;
            }
            if (chosen(row) !== row.getAttribute('data-was-mark')) {
                body.append(name + '[mark]', chosen(row));
            }
            if (note.value.trim() !== row.getAttribute('data-was-note')) {
                body.append(name + '[note]', note.value);
            }
        });
        return body;
    }

    function excused(form, sent, answer) {
        if (answer.summary) {
            document.querySelector('.xsa-cb-summary').innerHTML = answer.summary;
        }
        Object.keys(answer.days).forEach(function (id) {
            Object.keys(answer.days[id]).forEach(function (day) {
                var row = form.querySelector('tr[data-student="' + id + '"][data-day="' + day + '"]');
                var now = answer.days[id][day];
                row.setAttribute('data-was-mark', now.mark);
                row.setAttribute('data-was-note', now.note);
                row.querySelector('.xsa-cb-missed').innerHTML = now.missed;
            });
        });
    }

    /** The line "for all days": holds for the days that were open when the page was opened. */
    function forAll(head, change) {
        head.parentNode.querySelectorAll('tr[data-open]').forEach(change);
    }

    /** Saves what is not saved yet, one request at a time. Resolves in any case; "dirty" says if something is left. */
    function save() {
        var form = main();
        clearTimeout(timer);
        if (running) {
            return running.then(save);
        }
        if (!form || !dirty) {
            return Promise.resolve();
        }
        var excuse = form.hasAttribute('data-excuse');
        var body = excuse ? excuses(form) : new URLSearchParams(new FormData(form));
        body.append(excuse ? 'cmd[cbExcuseAuto]' : 'cmd[cbAuto]', '1');
        body = body.toString();
        var sent = excuse ? null : {
            rows: Array.prototype.map.call(form.querySelectorAll('tbody tr'), read),
            lesson: {}
        };
        if (sent) {
            ['subject', 'content', 'task', 'due'].forEach(function (name) {
                sent.lesson[name] = form.querySelector('[name="cb_' + name + '"]').value;
            });
        }
        dirty = false;
        state('saving');
        running = fetch(form.getAttribute('data-auto'), {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
            body: body,
            // goes on when the page is left; browsers allow this up to 64 KB
            keepalive: body.length < 60000
        }).then(function (response) {
            if ((response.headers.get('Content-Type') || '').indexOf('application/json') !== 0) {
                throw new Error(response.ok ? 'out' : 'failed');
            }
            return response.json();
        }).then(function (answer) {
            if (answer.error) {
                throw new Error('gone');
            }
            (excuse ? excused : apply)(form, sent, answer);
            state('saved', answer.time);
        }).catch(function (error) {
            dirty = true;
            var name = error.message === 'out' || error.message === 'gone' ? error.message : 'failed';
            state(name);
            if (name === 'failed') {
                timer = setTimeout(save, 5000);
            }
        }).then(function () {
            running = null;
        });
        return running;
    }

    function refresh(cell) {
        var minutes = cell.parentNode.querySelector('.xsa-cb-minutes');
        if (!minutes) {
            return;
        }
        var chosen = cell.querySelector('input.xsa-cb-mark:checked');
        var mark = chosen ? chosen.value : '';
        cell.setAttribute('data-mark', mark);
        minutes.hidden = mark !== 'V';
        cell.querySelector('.xsa-cb-late').textContent = mark === 'V' ? minutes.querySelector('input').value : '';
    }

    /** One more tap on "V": 5, 10, 15 … (7 becomes 10); up to a double lesson, more only in the field. */
    function later(cell) {
        var input = cell.parentNode.querySelector('.xsa-cb-minutes input');
        var value = parseInt(input.value, 10) || 0;
        if (value < 90) {
            input.value = Math.floor(value / 5) * 5 + 5;
        }
        refresh(cell);
    }

    /** What was proposed is now like anything else: overwritten, or stored with the first entry. */
    function noGuess() {
        document.querySelectorAll('.xsa-cb-lesson [data-guess]').forEach(function (field) {
            document.getElementById(field.getAttribute('aria-describedby')).remove();
            field.removeAttribute('data-guess');
            field.removeAttribute('aria-describedby');
        });
    }

    /** Is anything entered in this hour? */
    function begun(form) {
        return Array.prototype.some.call(form.querySelectorAll('.xsa-cb-mark:checked, .xsa-cb-here:checked, .xsa-cb-ignore:checked, .xsa-cb-note, [name="cb_subject"]:not([data-guess]), [name="cb_content"]:not([data-guess]), [name="cb_task"], [name="cb_due"], .xsa-cb-material li'), function (field) {
            return field.type === 'radio' || field.type === 'checkbox' || field.tagName === 'LI' || field.value.trim() !== '';
        });
    }

    /** The sign at the hour above the list: ✓ closed, … begun. */
    function mark(name) {
        var hour = document.querySelector('.xsa-cb-active > span');
        if (!hour) {
            return;
        }
        var sign = hour.querySelector('span');
        if (!sign) {
            sign = document.createElement('span');
            hour.append(' ', sign);
        }
        sign.textContent = {done: '✓', open: '…'}[name] || '';
        sign.title = name ? main().getAttribute('data-' + name) : '';
        sign.setAttribute('aria-label', sign.title);
    }

    /** Closing the hour needs a mark for everybody; by tapping at least one tick, the others are then absent. */
    function check() {
        var form = main();
        if (!form || form.hasAttribute('data-excuse')) {
            return;
        }
        var tap = form.hasAttribute('data-tap');
        var closed = form.hasAttribute('data-closed');
        var open = tap ? 0 : form.querySelectorAll('.xsa-cb-cell[data-mark=""]').length;
        var hint = form.querySelector('.xsa-cb-open');
        var button = form.querySelector('.btn-primary');
        button.disabled = open > 0 || (tap && !form.querySelector('.xsa-cb-here:checked'));
        button.hidden = closed;
        form.querySelector('.xsa-cb-closed').hidden = !closed;
        mark(closed ? 'done' : (begun(form) ? 'open' : ''));
        hint.hidden = open === 0;
        hint.textContent = hint.getAttribute('data-text').replace('%d', open);
    }

    // also after "back": the browser puts the marks chosen before into the page again
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('.xsa-cb-form td.xsa-cb-cell').forEach(refresh);
        check();
    });

    document.addEventListener('change', function (event) {
        var el = event.target;
        if (el.checked && el.classList.contains('xsa-cb-ignore')) {
            el.closest('td').querySelector('.xsa-cb-here').checked = false;
        }
        if (el.checked && el.classList.contains('xsa-cb-here')) {
            el.closest('td').querySelector('.xsa-cb-ignore').checked = false;
        }
        if (el.classList.contains('xsa-cb-mark')) {
            var cell = el.closest('td');
            cell.parentNode.querySelector('.xsa-cb-minutes input').value = '';
            if (el.value === 'V') {
                later(cell);
            } else {
                refresh(cell);
            }
            check();
        }
        if (el.id === 'xsa_cb_count') {
            document.querySelectorAll('[data-cb-hour]').forEach(function (row) {
                row.hidden = parseInt(row.getAttribute('data-cb-hour'), 10) > parseInt(el.value, 10);
            });
        }
        if (el.classList.contains('xsa-cb-two')) {
            var odd = document.querySelector('.xsa-cb-tt-week[data-week="odd"]');
            var even = document.querySelector('.xsa-cb-tt-week[data-week="even"]');
            var fields = even.querySelectorAll('input');
            // begins as a copy of the other week
            if (el.checked && !Array.prototype.some.call(fields, function (field) { return field.value !== ''; })) {
                odd.querySelectorAll('input').forEach(function (field, i) {
                    fields[i].value = field.value;
                });
            }
            even.hidden = !el.checked;
            odd.querySelector('h3').hidden = !el.checked;
            even.querySelector('h3').hidden = !el.checked;
        }
        if (el.classList.contains('xsa-cb-choose')) {
            // another student: first save, then go
            save().then(function () {
                window.location.href = el.value;
            });
            return;
        }
        var head = el.closest('tr[data-all]');
        if (head && el.classList.contains('xsa-cb-excuse')) {
            forAll(head, function (row) {
                choose(row, el.value);
            });
        }
        if (el.closest('.xsa-cb-form')) {
            check();
            touched();
        }
    });
    document.addEventListener('input', function (event) {
        var head = event.target.closest('tr[data-all]');
        if (head && event.target.classList.contains('xsa-cb-note')) {
            // a remark of its own stays
            forAll(head, function (row) {
                var note = row.querySelector('.xsa-cb-note');
                if (note.value === (head.getAttribute('data-last') || '')) {
                    note.value = event.target.value;
                }
            });
            head.setAttribute('data-last', event.target.value);
        }
        if (event.target.id === 'xsa_cb_subject' || event.target.id === 'xsa_cb_content') {
            noGuess();
        }
        if (event.target.closest('.xsa-cb-form')) {
            touched();
        }
        if (event.target.closest('.xsa-cb-minutes')) {
            refresh(event.target.closest('tr').querySelector('.xsa-cb-cell'));
        }
    });

    document.addEventListener('click', function (event) {
        var radio = event.target;
        if (radio.classList && radio.classList.contains('xsa-cb-excuse')) {
            // tapped again: open again. The click comes before "change", hence the state is kept in the group.
            var group = radio.closest('.xsa-cb-marks');
            var before = group.getAttribute('data-chosen');
            if (before === null) {
                before = (radio.closest('tr').getAttribute('data-was-mark') || '');
            }
            if (before === radio.value) {
                radio.checked = false;
                if (radio.closest('tr[data-all]')) {
                    forAll(radio.closest('tr'), function (row) {
                        choose(row, '');
                        row.querySelector('.xsa-cb-marks').setAttribute('data-chosen', '');
                    });
                }
                touched();
            } else if (radio.closest('tr[data-all]')) {
                forAll(radio.closest('tr'), function (row) {
                    row.querySelector('.xsa-cb-marks').setAttribute('data-chosen', radio.value);
                });
            }
            group.setAttribute('data-chosen', before === radio.value ? '' : radio.value);
            return;
        }
        if (radio.classList && radio.classList.contains('xsa-cb-mark')) {
            // the mark already chosen, tapped again: "V" counts on, else no mark (the click comes before "change")
            if (radio.closest('td').getAttribute('data-mark') === radio.value) {
                if (radio.value === 'V') {
                    later(radio.closest('td'));
                } else {
                    radio.checked = false;
                    refresh(radio.closest('td'));
                }
                check();
                touched();
            }
            return;
        }
        var link = event.target.closest('a[href]');
        if (link && dirty && main() && !link.target && !event.defaultPrevented && !event.ctrlKey && !event.metaKey && !event.shiftKey && link.getAttribute('href').charAt(0) !== '#') {
            // first save, then go
            event.preventDefault();
            save().then(function () {
                window.location.href = link.href;
            });
            return;
        }
        var button = event.target.closest('button');
        if (!button) {
            return;
        }
        if (button.classList.contains('xsa-cb-all')) {
            var form = button.closest('form');
            form.querySelectorAll('.xsa-cb-cell[data-mark=""] input.xsa-cb-mark[value="x"]').forEach(function (radio) {
                radio.checked = true;
                refresh(radio.closest('td'));
            });
            form.querySelectorAll('.xsa-cb-cell[data-mark=""] input.xsa-cb-here').forEach(function (box) {
                box.checked = true;
            });
            check();
            touched();
        } else if (button.classList.contains('xsa-cb-open')) {
            var empty = button.closest('form').querySelector('.xsa-cb-cell[data-mark=""]');
            empty.scrollIntoView({block: 'center'});
            empty.querySelector('input').focus({preventScroll: true});
        } else if (button.classList.contains('xsa-cb-add')) {
            var set = button.closest('fieldset');
            var list = set.querySelector('.xsa-cb-periods');
            list.appendChild(set.querySelector('template').content.cloneNode(true));
            list.lastElementChild.querySelector('input').focus();
        } else if (button.classList.contains('xsa-cb-remove')) {
            button.closest('.xsa-cb-period').remove();
        }
    });

    document.addEventListener('keydown', function (event) {
        var el = event.target;
        if (event.key !== 'Enter' || !el.classList || !(el.classList.contains('xsa-cb-note') || el.closest('.xsa-cb-minutes'))) {
            return;
        }
        // Enter never saves half a list by accident
        event.preventDefault();
        var row = el.closest('tr').nextElementSibling;
        var next = el.classList.contains('xsa-cb-note') ? row && row.querySelector('.xsa-cb-note') : el.closest('tr').querySelector('.xsa-cb-note');
        if (next) {
            next.focus();
        }
    });

    document.addEventListener('submit', function (event) {
        if (event.target.classList.contains('xsa-cb-form')) {
            clearTimeout(timer);
            dirty = false;
        } else if (dirty && main() && (event.target.classList.contains('xsa-cb-go') || event.target.id === 'xsa_cb_material')) {
            var form = event.target;
            var button = event.submitter;
            event.preventDefault();
            save().then(function () {
                form.requestSubmit(button);
            });
        }
    });
    /** Where the browser refuses the clipboard (no https), an invisible field does it. */
    function copyOld(text) {
        var area = document.createElement('textarea');
        area.value = text;
        area.readOnly = true;
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        var ok = document.execCommand('copy');
        area.remove();
        return ok;
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('.xsa-cb-copy');
        if (!button) {
            return;
        }
        var text = button.getAttribute('data-copy');
        var label = button.getAttribute('data-label') || button.textContent;
        button.setAttribute('data-label', label);
        var done = function () {
            button.textContent = button.getAttribute('data-copied');
            setTimeout(function () {
                button.textContent = label;
            }, 2000);
        };
        var old = function () {
            if (copyOld(text)) {
                done();
            }
            button.focus();
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done, old);
        } else {
            old();
        }
    });

    // the tablet is put away or another app opened
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            save();
        }
    });
    window.addEventListener('online', save);
    window.addEventListener('beforeunload', function (event) {
        if (dirty) {
            save();
            event.preventDefault();
            event.returnValue = '';
        }
    });
}());
