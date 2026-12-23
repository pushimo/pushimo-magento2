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

                        if (box) {
                            box.innerHTML = html; // Escaped by the module's own templates.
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

        root.addEventListener('click', (event) => {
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
            } else if ('puClose' in button.dataset) {
                notice.hidden = true;
            }
        });

        root.addEventListener('keydown', (event) => {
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
            } else if (input.closest('[data-pu-form="options"]')) {
                saveOptions();
                syncMore();
            }
        });

        root.addEventListener('submit', (event) => {
            const form = event.target;
            const button = form.querySelector('button[type="submit"]');

            event.preventDefault();
            if (form.dataset.puForm === 'connect') {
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
        syncMore();
        openTab(window.location.hash.slice(1));

        // The answer to one-click connect is shown once: a reload must not repeat it.
        if (window.location.search.includes('pushimo_result=')) {
            history.replaceState(null, '', window.location.pathname + window.location.hash);
        }
        if (config.stale) {
            call('refresh').then((answer) => {
                if (!answer.ok) {
                    show(answer.message, 'warning');
                }
            });
        }
    };
});
