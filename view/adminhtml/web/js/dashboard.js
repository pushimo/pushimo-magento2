/**
 * Copyright © Pushimo. See LICENSE.md for license details.
 *
 * Pushimo screen: tabs, instant saving and the test button.
 */
define(['Magento_Ui/js/modal/confirm'], function (confirm) {
    'use strict';

    return function (config, root) {
        const notice = root.querySelector('[data-pu-notice]');
        const toast = document.createElement('div');

        const all = (selector) => Array.from(root.querySelectorAll(selector));

        /** Call an action. Magento checks the form key; answers may carry new HTML for parts of the screen. */
        function call(action, data = new FormData()) {
            data.append('form_key', window.FORM_KEY);
            data.append('isAjax', 'true');

            return fetch(config.urls[action], {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: {'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'}
            })
                .then((response) => response.json())
                .then((answer) => {
                    // The session ended: Magento answers with the address of the login page.
                    if (answer.ajaxExpired) {
                        return {redirect: answer.ajaxRedirect};
                    }
                    Object.entries(answer.parts || {}).forEach(([part, html]) => {
                        const box = root.querySelector('[data-pu-part="' + part + '"]');

                        if (box && !box.querySelector('dialog[open]')) {
                            const open = box.querySelector('.is-expanded [data-pu-more]');

                            box.innerHTML = html; // Escaped by the module's own templates.
                            if (open) {
                                expand(box.querySelector('[data-pu-more]'));
                            }
                        }
                    });

                    return answer;
                })
                .catch(() => ({ok: false, message: config.error}));
        }

        function show(text, tone) {
            notice.querySelector('[data-pu-notice-text]').textContent = text;
            notice.dataset.tone = tone;
            notice.hidden = false;
            notice.scrollIntoView({block: 'nearest'});
        }

        function flash(text) {
            toast.textContent = text;
            toast.classList.add('is-on');
            clearTimeout(toast.timer);
            toast.timer = setTimeout(() => toast.classList.remove('is-on'), 1600);
        }

        /** "Show more" and "Show less" on the Website Health Check card. */
        function expand(button) {
            const label = button.querySelector('span');
            const on = button.closest('[data-pu-health]').classList.toggle('is-expanded');

            [label.textContent, button.dataset.puMore] = [button.dataset.puMore, label.textContent];
            button.setAttribute('aria-expanded', String(on));
        }

        /** The upgrade pop-up. Returns false when this click has nothing to do with it. */
        function upgrade(event) {
            const target = event.target;
            const dialog = root.querySelector('[data-pu-dialog]');

            if (!dialog) {
                return false;
            }
            if (dialog.contains(target)) {
                const box = dialog.getBoundingClientRect();
                const outside = target === dialog && (event.clientX < box.left || event.clientX > box.right
                    || event.clientY < box.top || event.clientY > box.bottom);

                if (outside || target.closest('[data-pu-dialog-close]')) {
                    dialog.close();
                }

                return true;
            }
            if (target.closest('[data-pu-upgrade]') && !target.closest('[data-pu-more], a')) {
                dialog.showModal();

                return true;
            }

            return false;
        }

        function openTab(name, focus) {
            const tabs = all('[data-pu-tab]');

            if (!tabs.some((tab) => tab.dataset.puTab === name)) {
                return;
            }
            tabs.forEach((tab) => {
                const on = tab.dataset.puTab === name;

                tab.setAttribute('aria-selected', String(on));
                tab.tabIndex = on ? 0 : -1;
                document.getElementById(tab.getAttribute('aria-controls')).hidden = !on;
                if (on && focus) {
                    tab.focus();
                }
            });
            history.replaceState(null, '', '#' + name);
        }

        /** Extra options are shown only while their switch is on. */
        function syncMore() {
            const count = root.querySelector('[data-pu-count]');

            all('[data-pu-for]').forEach((box) => {
                const name = box.dataset.puFor;
                const input = root.querySelector('[data-pu-event="' + name + '"], input[name="' + name + '"]');

                box.hidden = !(input && input.checked);
            });
            if (count) {
                count.textContent = String(all('[data-pu-event]:checked').length);
            }
        }

        /** Something was saved. On one website, that gives it settings of its own. */
        function saved(text) {
            const own = root.querySelector('[data-pu-own]');

            if (own) {
                own.hidden = false;
            }
            flash(text);
        }

        function saveOptions() {
            const data = new FormData();

            all('[data-pu-form="options"]').forEach((form) => {
                new FormData(form).forEach((value, name) => data.append(name, value));
            });
            call('options', data).then((answer) => {
                if (answer.ok) {
                    saved(answer.message);
                } else {
                    follow(answer);
                }
            });
        }

        /** Go where the answer says, or show its message. */
        function follow(answer) {
            if (answer.redirect) {
                window.location.href = answer.redirect;
            } else if (answer.reload) {
                window.location.reload();
            } else if (answer.message) {
                show(answer.message, answer.tone || (answer.ok ? 'success' : 'danger'));
            }

            return !answer.redirect && !answer.reload;
        }

        function run(button) {
            const data = new FormData();

            if (button.dataset.id) {
                data.append('id', button.dataset.id);
            }
            button.classList.add('is-busy');
            button.disabled = true;
            call(button.dataset.puAction, data).then((answer) => {
                if (follow(answer)) {
                    button.classList.remove('is-busy');
                    button.disabled = false;
                }
            });
        }

        /** The example phone: notifications slide in one by one and go round. One is always there. */
        function live(list) {
            const times = list.dataset.puLive.split('|');
            const items = Array.from(list.children);
            let next = 1;

            items.slice(1).forEach((item) => item.remove());
            setInterval(() => {
                if (document.hidden || !list.offsetParent) {
                    return; // Only while somebody can see it.
                }
                const item = items[next].cloneNode(true);

                next = (next + 1) % items.length;
                item.classList.remove('is-in', 'is-out');
                list.insertBefore(item, list.firstChild);
                item.getBoundingClientRect(); // The closed state is drawn first, so it slides open.
                item.classList.add('is-in');
                list.querySelectorAll('.pu-live:not(.is-out)').forEach((row, i) => {
                    if (i > 2) {
                        row.classList.add('is-out');
                        row.classList.remove('is-in');
                        setTimeout(() => row.remove(), 700);
                    } else {
                        row.querySelector('time').textContent = times[i];
                    }
                });
            }, 2800);
        }

        /** "Send a push": the phone shows the text while it is written. */
        function preview() {
            all('[data-pu-out]').forEach((out) => {
                out.textContent = document.getElementById('pu-push-' + out.dataset.puOut).value.trim() || out.dataset.empty;
            });
        }

        /** "All phones" is the same as no phone chosen. */
        function choosePhones(input) {
            const box = input.closest('[data-pu-to]');
            const everyone = box.querySelector('[data-all]');
            const phones = Array.from(box.querySelectorAll('input[name]'));

            if (input === everyone) {
                phones.forEach((phone) => { phone.checked = false; });
            }
            everyone.checked = !phones.some((phone) => phone.checked);
        }

        /** Send what was written. One click, one push. */
        function send(form, submitter) {
            const buttons = Array.from(form.querySelectorAll('button[type="submit"]'));
            const button = submitter || buttons[0];
            const data = new FormData(form);

            if (form.classList.contains('is-sending')) {
                return;
            }
            if ('puTodo' in button.dataset) {
                data.append('push[todo]', '1');
            }
            form.classList.add('is-sending');
            button.classList.add('is-busy');
            buttons.forEach((one) => { one.disabled = true; });
            call('send', data).then((answer) => {
                const box = root.querySelector('[data-pu-result]');
                const title = box.querySelector('[data-pu-result-title]');
                const text = box.querySelector('[data-pu-result-text]');

                if (answer.redirect) {
                    follow(answer);

                    return;
                }
                form.classList.remove('is-sending');
                button.classList.remove('is-busy');
                buttons.forEach((one) => { one.disabled = false; });
                title.textContent = answer.ok ? title.dataset.ok : title.dataset.bad;
                text.textContent = (answer.text || answer.message || config.error) + (answer.ok ? '' : ' ' + text.dataset.kept);
                box.classList.toggle('is-ok', Boolean(answer.ok));
                box.querySelector('[data-pu-result-plans]').hidden = !answer.plans;
                box.hidden = false;
                box.scrollIntoView({block: 'nearest'});
                if (answer.next) {
                    form.reset();
                    form.elements['push[id]'].value = answer.next.id;
                    form.elements['push[source]'].value = answer.next.source;
                    preview();
                }
            });
        }

        root.addEventListener('input', (event) => {
            if (event.target.closest('[data-pu-form="send"]')) {
                preview();
            }
        });

        root.addEventListener('click', (event) => {
            if (upgrade(event)) {
                return;
            }
            const button = event.target.closest('button');

            if (!button) {
                return;
            }
            if (button.dataset.confirm) {
                confirm({content: button.dataset.confirm, actions: {confirm: () => run(button)}});
            } else if (button.dataset.puAction) {
                run(button);
            } else if (button.dataset.puTab) {
                openTab(button.dataset.puTab);
            } else if (button.dataset.puGo) {
                openTab(button.dataset.puGo, true);
            } else if (button.dataset.puHistory) {
                const data = new FormData();

                data.append('status', button.dataset.puHistory);
                data.append('page', button.dataset.page || '1');
                call('history', data).then(follow);
            } else if (button.dataset.puMore) {
                expand(button);
            } else if ('puClose' in button.dataset) {
                notice.hidden = true;
            }
        });

        root.addEventListener('keydown', (event) => {
            if (event.target.matches('section[data-pu-upgrade]') && [' ', 'Enter'].includes(event.key)) {
                event.preventDefault();
                upgrade(event);

                return;
            }
            const step = {ArrowLeft: -1, ArrowRight: 1}[event.key];

            if (event.target.dataset.puTab && step) {
                const tabs = all('[data-pu-tab]');

                openTab(tabs[(tabs.indexOf(event.target) + step + tabs.length) % tabs.length].dataset.puTab, true);
            }
        });

        root.addEventListener('change', (event) => {
            const input = event.target;

            if ('puScope' in input.dataset) {
                window.location.href = input.value;
            } else if (input.dataset.puEvent) {
                const data = new FormData();

                data.append('event', input.dataset.puEvent);
                data.append('on', input.checked ? '1' : '0');
                call('event', data).then((answer) => {
                    if (answer.ok) {
                        saved(answer.message);
                    } else {
                        input.checked = !input.checked;
                        follow(answer);
                    }
                    syncMore();
                });
                syncMore();
            } else if (input.dataset.puCheck) {
                const data = new FormData();

                data.append('check', input.dataset.puCheck);
                data.append('on', input.checked ? '1' : '0');
                input.disabled = true;
                call('health', data).then((answer) => {
                    if (answer.ok) {
                        flash(answer.message);
                    } else {
                        input.checked = !input.checked;
                        input.disabled = false;
                        follow(answer);
                    }
                });
            } else if (input.closest('[data-pu-to]')) {
                choosePhones(input);
            } else if (input.closest('[data-pu-form="options"]')) {
                saveOptions();
                syncMore();
            }
        });

        root.addEventListener('submit', (event) => {
            const form = event.target;
            const button = form.querySelector('button[type="submit"]');

            event.preventDefault();
            if (form.dataset.puForm === 'send') {
                send(form, event.submitter);
            } else if (form.dataset.puForm === 'connect') {
                button.classList.add('is-busy');
                call('connect', new FormData(form)).then((answer) => {
                    if (follow(answer)) {
                        button.classList.remove('is-busy');
                    }
                });
            }
        });

        toast.className = 'pu-toast';
        toast.setAttribute('role', 'status');
        root.appendChild(toast);
        all('[data-pu-live]').forEach(live);
        preview();
        syncMore();
        openTab(window.location.hash.slice(1));

        // The answer to one-click connect is shown once: a reload must not repeat it.
        if (window.location.search.includes('pushimo_result=')) {
            history.replaceState(null, '', window.location.pathname + window.location.hash);
        }
        // The first result of Website Health Check comes within a minute or two: look for it a few times.
        let looks = 5;

        setInterval(() => {
            if (looks > 0 && !document.hidden && root.querySelector('.pu-health__status .pu-beat--unknown')) {
                looks -= 1;
                call('refresh');
            }
        }, 45000);

        if (config.stale) {
            call('refresh').then((answer) => {
                if (!answer.ok) {
                    show(answer.message, 'warning');
                }
            });
        }
    };
});
