/*
 * SchoolAdministration, "Frage stellen": sends a question with the
 * conversation so far and shows the answer. The UI framework has no chat,
 * hence this small script. Nothing is kept: the conversation is only in
 * this page. The HTML of an answer is made and escaped by the server.
 */
(function () {
    'use strict';

    function openIliasHelp(panel, page) {
        // the switch of ILIAS opens and closes, so only if it is closed
        if (panel.closest('.disengaged') || panel.offsetParent === null) {
            window.jQuery('body').trigger('il-help-toggle-slate');
        }
        window.il.Help.showPage(page);
    }

    function start(box) {
        var texts = JSON.parse(box.dataset.texts);
        var list = box.querySelector('.xsa-hc-list');
        var form = box.querySelector('.xsa-hc-ask');
        var field = form.querySelector('textarea');
        var button = form.querySelector('button');
        var wish = box.querySelector('.xsa-hc-wish');
        var history = [];

        function add(kind, who) {
            var item = document.createElement('div');
            var name = document.createElement('span');
            item.className = 'xsa-hc-' + kind;
            name.className = 'sr-only';
            name.textContent = who + ': ';
            item.appendChild(name);
            list.appendChild(item);
            return item;
        }

        function links(item, all) {
            var line = document.createElement('p');
            line.className = 'xsa-hc-read';
            line.appendChild(document.createTextNode(texts.read + ' '));
            all.forEach(function (link) {
                // the help of ILIAS stands beside the page, only there
                var panel = link.page ? document.getElementById('ilHelpPanel') : null;
                if (!link.url && !panel) {
                    var name = document.createElement('span');
                    name.textContent = link.title;
                    line.appendChild(name);
                    return;
                }
                if (panel) {
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'btn btn-link';
                    b.textContent = link.title;
                    b.addEventListener('click', function () {
                        openIliasHelp(panel, link.page);
                    });
                    line.appendChild(b);
                    return;
                }
                var a = document.createElement('a');
                a.href = link.url;
                a.textContent = link.title;
                // the conversation stays open
                a.target = '_blank';
                a.rel = 'noopener';
                line.appendChild(a);
            });
            item.appendChild(line);
        }

        function offerWish(item, question) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-default';
            b.textContent = texts.wish;
            b.addEventListener('click', function () {
                wish.querySelector('input').value = question;
                wish.submit();
            });
            item.appendChild(b);
        }

        function fail(item, message, question) {
            item.classList.add('xsa-hc-failed');
            item.appendChild(document.createTextNode(message));
            // to send it again without typing it anew
            if (field.value === '') {
                field.value = question;
            }
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var question = field.value.trim();
            if (question === '' || button.disabled) {
                return;
            }
            add('question', texts.you).appendChild(document.createTextNode(question));
            var wait = add('answer', texts.answer);
            wait.classList.add('xsa-hc-wait');
            wait.appendChild(document.createTextNode(texts.wait));
            wait.scrollIntoView({block: 'nearest'});
            field.value = '';
            button.disabled = true;

            var data = new FormData();
            data.append('xsa_hc_question', question);
            data.append('xsa_hc_history', JSON.stringify(history));
            fetch(box.dataset.url, {method: 'POST', body: data, credentials: 'same-origin'}).then(function (response) {
                // logged out: ILIAS sends its login page instead
                return response.ok && !response.redirected ? response.json() : Promise.reject();
            }).then(function (answer) {
                wait.remove();
                var item = add('answer', texts.answer);
                if (answer.error) {
                    fail(item, answer.error, question);
                    return;
                }
                var text = document.createElement('div');
                text.innerHTML = answer.html;
                item.appendChild(text);
                if (answer.links.length > 0) {
                    links(item, answer.links);
                }
                if (answer.wish && wish) {
                    offerWish(item, question);
                }
                history.push({role: 'user', text: question}, {role: 'assistant', text: answer.text});
                history = history.slice(-8);
                item.scrollIntoView({block: 'nearest'});
            }).catch(function () {
                wait.remove();
                fail(add('answer', texts.answer), texts.failed, question);
            }).finally(function () {
                button.disabled = false;
                field.focus();
            });
        });

        // Enter sends, Shift+Enter begins a new line
        field.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                form.requestSubmit();
            }
        });
    }

    function init() {
        document.querySelectorAll('.xsa-hc').forEach(start);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
