/**
 * -------------------------------------------------------------------------
 * AssetSign for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/assetsign-glpi
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */


// Issue #377 : page Parc > AssetSign > Mobile. Installation, choix de ce qui est emporté, envoi des saisies
// une par une à front/offlinesync.php, choix de la personne en cas de conflit, effacement de l'appareil.
(function () {
    'use strict';

    var root = document.getElementById('assetsign-mobile');
    var app = window.assetsignOffline;
    if (!root || !app) {
        return;
    }
    var store = app.store;
    var account = root.dataset.account;
    var texts = JSON.parse(root.dataset.texts);
    var syncUrl = app.base + 'front/offlinesync.php';
    var token = '';
    var busy = false;

    function part(name, parent) {
        return (parent || root).querySelector('[data-' + name + ']');
    }

    function toggle(element, visible) {
        element.classList.toggle('d-none', !visible);
    }

    function say(message, level) {
        var box = part('m-status');
        box.className = 'alert alert-' + (level || 'info');
        box.textContent = message;
        toggle(box, message !== '');
    }

    if (!window.isSecureContext || !('serviceWorker' in navigator) || !window.indexedDB) {
        toggle(part('m-unsupported'), true);
        toggle(part('m-content'), false);
        return;
    }

    // --- Installation -------------------------------------------------------------------------------
    app.write('worker', '1');
    navigator.serviceWorker.register(app.base + 'sw.js?v=' + encodeURIComponent(root.dataset.version)).catch(function () {
        say(root.dataset.msgStorage, 'warning');
    });
    var installPrompt = null;
    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        installPrompt = event;
        toggle(part('m-install'), true);
    });
    part('m-install').addEventListener('click', function () {
        if (installPrompt) {
            installPrompt.prompt();
            installPrompt = null;
            toggle(part('m-install'), false);
        }
    });
    toggle(part('m-installed'), window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true);

    // --- Échanges avec GLPI ---------------------------------------------------------------------------
    // Une réponse qui n'est pas du JSON est une page de connexion ou un refus : « session ».
    function call(url, body) {
        var headers = { 'X-Requested-With': 'XMLHttpRequest' };
        if (body) {
            headers['X-Glpi-Csrf-Token'] = token;
        }
        return fetch(url, { method: body ? 'POST' : 'GET', body: body || undefined, headers: headers, credentials: 'same-origin', cache: 'no-store' }).then(function (res) {
            token = res.headers.get('X-Assetsign-Csrf-Token') || '';
            if (!res.ok || (res.headers.get('Content-Type') || '').indexOf('application/json') !== 0) {
                throw new Error('session');
            }
            return res.json();
        }, function () {
            throw new Error('network');
        });
    }

    function explain(error) {
        var messages = { session: root.dataset.msgSession, network: root.dataset.msgNetwork };
        say(messages[error && error.message] || root.dataset.msgStorage, 'danger');
    }

    function setBusy(value) {
        busy = value;
        ['m-send', 'm-prepare', 'm-erase'].forEach(function (name) {
            part(name).disabled = value;
        });
        return value ? null : render();
    }

    // --- Ce qui est emporté ---------------------------------------------------------------------------
    function chosen(name) {
        return Array.prototype.map.call(root.querySelectorAll('input[name="' + name + '"]:checked'), function (input) { return input.value; });
    }

    function prepare() {
        var campaigns = chosen('campaigns');
        var sheets = chosen('sheets');
        var max = Number(root.dataset.max);
        if (!campaigns.length && !sheets.length) {
            say(root.dataset.msgNone, 'warning');
            return;
        }
        if (campaigns.length > max || sheets.length > max) {
            say(root.dataset.msgMax, 'warning');
            return;
        }
        setBusy(true);
        var query = ['prepare=1'].concat(campaigns.map(function (id) { return 'campaigns[]=' + id; }), sheets.map(function (id) { return 'sheets[]=' + id; }));
        var kept = false;
        store.all('entries').then(function (entries) {
            var waiting = entries.filter(function (entry) { return entry.kind === 'condition'; }).map(function (entry) { return entry.items_id; });
            return call(syncUrl + '?' + query.join('&')).then(function (data) {
                if (String(data.account) !== account) {
                    throw new Error('session');
                }
                app.write('owner', account);
                app.write('days', root.dataset.days);
                app.write('logout', texts.logout);
                app.write('theme', document.documentElement.getAttribute('data-glpi-theme-dark') === '1' ? 'dark' : 'light');
                var now = Date.now();
                var jobs = [store.put('meta', { key: 'texts', value: texts })];
                data.campaigns.forEach(function (campaign) {
                    campaign.saved = now;
                    jobs.push(store.put('campaigns', campaign));
                });
                data.sheets.forEach(function (sheet) {
                    // Une saisie s'appuie sur la version emportée : la remplacer cacherait un conflit.
                    if (waiting.indexOf(sheet.id) !== -1) {
                        kept = true;
                        return;
                    }
                    sheet.saved = now;
                    jobs.push(store.put('sheets', sheet));
                });
                return Promise.all(jobs).then(function () {
                    return navigator.serviceWorker.ready;
                }).then(function () {
                    // Demande au navigateur de ne pas effacer ces données de lui-même s'il manque de place.
                    return navigator.storage && navigator.storage.persist ? navigator.storage.persist().catch(function () {}) : null;
                }).then(function () {
                    var notes = [root.dataset.msgPrepared];
                    if (data.skipped) {
                        notes.push(root.dataset.msgSkipped);
                    }
                    if (kept) {
                        notes.push(root.dataset.msgKeep);
                    }
                    say(notes.join(' '), notes.length > 1 ? 'warning' : 'success');
                });
            });
        }).catch(explain).then(function () { return setBusy(false); });
    }

    // --- Envoi ----------------------------------------------------------------------------------------
    function bodyOf(entry) {
        var body = new FormData();
        ['uuid', 'kind', 'items_id', 'device_time'].forEach(function (key) {
            body.append(key, entry[key]);
        });
        body.append('account', app.read('owner') || '');
        body.append('payload', JSON.stringify(entry.payload || {}));
        if (entry.photo) {
            body.append('photo', entry.photo, 'photo.jpg');
        }
        return body;
    }

    function sendOne(entry, count) {
        // Marquée avant l'envoi : si la réponse se perd, la saisie n'est plus modifiable avant son renvoi.
        entry.sent = true;
        return store.put('entries', entry).then(function () {
            return call(syncUrl, bodyOf(entry));
        }).then(function (answer) {
            if (answer.result === 'account') {
                return app.wipe().then(function () { throw new Error('account'); });
            }
            if (answer.result === 'done') {
                count.done++;
                return store.remove('entries', entry.uuid).then(function () {
                    // La version emportée ne correspond plus à GLPI : à emporter de nouveau.
                    return entry.kind === 'condition' ? store.remove('sheets', entry.items_id) : null;
                });
            }
            count.left++;
            entry.sent = false;
            entry.state = answer.result === 'conflict' ? 'conflict' : 'refused';
            entry.message = answer.message;
            entry.server = answer.server || null;
            return store.put('entries', entry);
        });
    }

    function sendAll() {
        setBusy(true);
        var count = { done: 0, left: 0 };
        // Jeton CSRF frais et compte connecté, demandés à GLPI au début de chaque envoi.
        call(syncUrl).then(function (session) {
            if (String(session.account) !== app.read('owner')) {
                return app.wipe().then(function () { throw new Error('account'); });
            }
            return store.all('entries');
        }).then(function (entries) {
            // Dans l'ordre de saisie ; un conflit attend le choix de la personne.
            return entries.sort(function (a, b) { return a.saved - b.saved; }).reduce(function (previous, entry) {
                return previous.then(function () {
                    if (entry.state === 'conflict') {
                        count.left++;
                        return null;
                    }
                    return sendOne(entry, count);
                });
            }, Promise.resolve());
        }).then(function () {
            var notes = [root.dataset.msgSent.replace('%d', count.done)];
            if (count.left) {
                notes.push(root.dataset.msgLeft.replace('%d', count.left));
            }
            say(notes.join('. '), count.left ? 'warning' : 'success');
        }).catch(function (error) {
            if (error && error.message === 'account') {
                say(root.dataset.msgErased, 'warning');
                return;
            }
            explain(error);
        }).then(function () { return setBusy(false); });
    }

    // --- Affichage ------------------------------------------------------------------------------------
    function describeChecklist(point, value) {
        if (point.type === 0) {
            return value === null || value === undefined ? root.dataset.labelUnchecked : root.dataset.labelChecked;
        }
        return value || root.dataset.labelEmpty;
    }

    function addComparison(body, label, mine, theirs) {
        var row = body.insertRow();
        [label, mine, theirs].forEach(function (text) {
            var cell = row.insertCell();
            cell.className = 'text-break';
            cell.style.whiteSpace = 'pre-line';
            cell.textContent = text;
        });
    }

    function fillConflict(row, entry) {
        var body = part('f-compare', row);
        var server = entry.server;
        if (entry.payload.observations !== undefined) {
            addComparison(body, texts.observations, entry.payload.observations || root.dataset.labelEmpty, server.observations || root.dataset.labelEmpty);
        }
        server.checklist.forEach(function (point) {
            var values = entry.payload.checklist || {};
            if (values[point.id] !== undefined) {
                addComparison(body, point.name, describeChecklist(point, values[point.id]), describeChecklist(point, point.value));
            }
        });
        toggle(part('f-conflict', row), true);
        part('f-mine', row).addEventListener('click', function () {
            // Choix explicite : la saisie repart de la version de GLPI affichée ici. Si elle change encore
            // avant l'envoi, un nouveau conflit est signalé.
            entry.payload.base = server.base;
            entry.state = 'pending';
            entry.message = '';
            entry.server = null;
            store.put('entries', entry).then(sendAll, explain);
        });
        part('f-theirs', row).addEventListener('click', function () {
            store.remove('entries', entry.uuid).then(function () {
                return store.remove('sheets', entry.items_id);
            }).then(render, explain);
        });
    }

    function entryRow(entry, names) {
        var row = part('m-entry-template').content.cloneNode(true).firstElementChild;
        var state = part('f-state', row);
        var color = { pending: 'primary', conflict: 'warning', refused: 'danger' }[entry.state];
        state.classList.add('bg-' + color + '-subtle', 'text-' + color + '-emphasis');
        state.textContent = root.dataset['label' + entry.state.charAt(0).toUpperCase() + entry.state.slice(1)];
        part('f-kind', row).textContent = root.dataset['label' + entry.kind.charAt(0).toUpperCase() + entry.kind.slice(1)];
        part('f-title', row).textContent = (entry.kind === 'scan' ? entry.payload.code + ' - ' : '') + (names[(entry.kind === 'scan' ? 'c' : 's') + entry.items_id] || entry.title || '');
        var markers = (entry.payload && entry.payload.markers || []).length;
        part('f-detail', row).textContent = new Date(entry.device_time).toLocaleString(texts.lang)
            + (markers ? ' - ' + root.dataset.labelMarkers.replace('%d', markers) : '')
            + ' - ' + texts.expires.replace('%s', new Date(store.expiryOf(entry)).toLocaleDateString(texts.lang));
        part('f-message', row).textContent = entry.message;
        part('f-remove', row).addEventListener('click', function () {
            if (!busy && window.confirm(root.dataset.msgDiscard)) {
                store.remove('entries', entry.uuid).then(render, explain);
            }
        });
        if (entry.state === 'conflict' && entry.server) {
            toggle(part('f-remove', row), false);
            fillConflict(row, entry);
        }
        return row;
    }

    function render() {
        return Promise.all([store.all('campaigns'), store.all('sheets'), store.all('entries')]).then(function (data) {
            var names = {};
            var list = part('m-prepared-list');
            list.textContent = '';
            data[0].forEach(function (campaign) { names['c' + campaign.id] = campaign.name; });
            data[1].forEach(function (sheet) { names['s' + sheet.id] = sheet.item + ' (' + sheet.reference + ')'; });
            data[0].concat(data[1]).forEach(function (row) {
                var item = document.createElement('li');
                item.className = 'list-group-item d-flex flex-wrap align-items-center gap-2';
                var name = names[(row.locations ? 'c' : 's') + row.id];
                var label = document.createElement('div');
                label.className = 'text-break';
                label.textContent = name;
                var note = document.createElement('div');
                note.className = 'text-muted small';
                note.textContent = texts.expires.replace('%s', new Date(store.expiryOf(row)).toLocaleDateString(texts.lang));
                label.appendChild(note);
                item.appendChild(label);
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-sm btn-ghost-danger ms-auto';
                button.textContent = texts.remove;
                button.setAttribute('aria-label', texts.remove + ' ' + name);
                button.addEventListener('click', function () {
                    if (!busy) {
                        store.remove(row.locations ? 'campaigns' : 'sheets', row.id).then(render, explain);
                    }
                });
                item.appendChild(button);
                list.appendChild(item);
            });
            var hasWork = data[0].length + data[1].length > 0;
            toggle(part('m-prepared'), hasWork);
            toggle(part('m-open'), hasWork);

            var entries = part('m-entries');
            entries.textContent = '';
            data[2].sort(function (a, b) { return a.saved - b.saved; }).forEach(function (entry) {
                entries.appendChild(entryRow(entry, names));
            });
            part('m-count').textContent = data[2].length;
            toggle(part('m-no-entry'), !data[2].length);
            part('m-send').disabled = busy || !data[2].some(function (entry) { return entry.state !== 'conflict'; });
        }).catch(explain);
    }

    part('m-filter').addEventListener('input', function () {
        var words = this.value.trim().toLowerCase();
        root.querySelectorAll('[data-m-choice]').forEach(function (choice) {
            toggle(choice, choice.textContent.toLowerCase().indexOf(words) !== -1);
        });
    });
    part('m-prepare').addEventListener('click', prepare);
    part('m-send').addEventListener('click', sendAll);
    part('m-erase').addEventListener('click', function () {
        if (window.confirm(root.dataset.msgErase)) {
            app.wipe().then(function () {
                say(root.dataset.msgErased, 'success');
                return render();
            });
        }
    });
    app.ready.then(store.purge).then(render, render);
})();
