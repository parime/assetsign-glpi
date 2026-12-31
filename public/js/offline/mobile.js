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
// (sync.js), choix de la personne en cas de conflit, effacement de l'appareil.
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
    var sync = app.sync;
    var basket = { items: {}, people: {} };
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
    function explain(error) {
        var messages = { session: root.dataset.msgSession, network: root.dataset.msgNetwork };
        say(messages[error && error.message] || root.dataset.msgStorage, 'danger');
    }

    function setBusy(value) {
        busy = value;
        ['m-send', 'm-prepare', 'm-erase', 'm-search'].forEach(function (name) {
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
        var items = Object.keys(basket.items);
        var people = Object.keys(basket.people);
        var max = Number(root.dataset.max);
        if (!campaigns.length && !sheets.length && !items.length && !people.length) {
            say(root.dataset.msgNone, 'warning');
            return;
        }
        if (Math.max(campaigns.length, sheets.length, items.length, people.length) > max) {
            say(root.dataset.msgMax, 'warning');
            return;
        }
        setBusy(true);
        var query = ['prepare=1'];
        [['campaigns', campaigns], ['sheets', sheets], ['items', items], ['people', people]].forEach(function (choice) {
            choice[1].forEach(function (id) { query.push(choice[0] + '[]=' + encodeURIComponent(id)); });
        });
        var kept = false;
        store.all('entries').then(function (entries) {
            var waiting = entries.filter(function (entry) { return entry.kind === 'condition' || entry.kind === 'return'; }).map(function (entry) { return entry.items_id; });
            var planned = entries.filter(function (entry) { return entry.kind === 'sheet'; }).map(function (entry) { return store.itemKey(entry.payload.itemtype, entry.items_id); });
            return sync.call(sync.url + '?' + query.join('&')).then(function (data) {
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
                data.items.forEach(function (item) {
                    item.key = store.itemKey(item.itemtype, item.id);
                    if (planned.indexOf(item.key) !== -1) {
                        kept = true;
                        return;
                    }
                    item.kind = 'item';
                    item.saved = now;
                    jobs.push(store.put('meta', item));
                });
                data.people.forEach(function (person) {
                    jobs.push(store.put('meta', { key: 'person:' + person.id, kind: 'person', id: person.id, name: person.name, saved: now }));
                });
                return Promise.all(jobs).then(function () {
                    basket = { items: {}, people: {} };
                    renderBasket();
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

    // --- Matériel et personnes des fiches à préparer ------------------------------------------------------
    function basketRow(list, name, detail, remove) {
        var item = document.createElement('li');
        item.className = 'list-group-item d-flex flex-wrap align-items-center gap-2';
        var label = document.createElement('div');
        label.className = 'text-break';
        label.textContent = name;
        var note = document.createElement('div');
        note.className = 'text-muted small';
        note.textContent = detail;
        label.appendChild(note);
        item.appendChild(label);
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-ghost-danger ms-auto';
        button.textContent = texts.remove;
        button.setAttribute('aria-label', texts.remove + ' ' + name);
        button.addEventListener('click', function () {
            if (!busy) {
                remove();
            }
        });
        item.appendChild(button);
        list.appendChild(item);
    }

    function renderBasket() {
        var list = part('m-basket');
        list.textContent = '';
        [['items', root.dataset.labelItem], ['people', root.dataset.labelPerson]].forEach(function (group) {
            Object.keys(basket[group[0]]).forEach(function (key) {
                basketRow(list, basket[group[0]][key], group[1], function () {
                    delete basket[group[0]][key];
                    renderBasket();
                });
            });
        });
        toggle(part('m-basket-block'), list.children.length > 0);
    }

    function renderFound(found) {
        var list = part('m-found');
        list.textContent = '';
        found.forEach(function (row) {
            var item = document.createElement('li');
            item.className = 'list-group-item d-flex flex-wrap align-items-center gap-2';
            var label = document.createElement('div');
            label.className = 'text-break';
            label.textContent = row.name;
            [[row.serial, row.holder && root.dataset.labelHolder.replace('%s', row.holder)].filter(Boolean).join(' - '), row.reason].filter(Boolean).forEach(function (text) {
                var note = document.createElement('div');
                note.className = 'text-muted small';
                note.textContent = text;
                label.appendChild(note);
            });
            item.appendChild(label);
            if (!row.reason) {
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-sm btn-outline-primary ms-auto';
                button.textContent = texts.add;
                button.setAttribute('aria-label', texts.add + ' ' + row.name);
                button.addEventListener('click', function () {
                    basket.items[row.key] = row.name;
                    item.remove();
                    renderBasket();
                });
                item.appendChild(button);
            }
            list.appendChild(item);
        });
        toggle(part('m-found-none'), !found.length);
    }

    function search() {
        var text = part('m-item-text').value.trim();
        if (busy || text.length < 2) {
            return;
        }
        part('m-search').disabled = true;
        sync.call(sync.url + '?search=' + encodeURIComponent(text)).then(function (data) {
            renderFound(data.found || []);
        }).catch(explain).then(function () {
            part('m-search').disabled = busy;
        });
    }

    function addPerson() {
        var select = root.querySelector('select[name="assetsign_mobile_person"]');
        if (select && Number(select.value) > 0) {
            basket.people[select.value] = select.options[select.selectedIndex].text.trim();
            renderBasket();
        }
    }

    // --- Envoi ----------------------------------------------------------------------------------------
    function renderCreated(created) {
        var list = part('m-created');
        created.forEach(function (sheet) {
            var item = document.createElement('li');
            var link = document.createElement('a');
            link.className = 'text-decoration-underline';
            link.href = sheet.url;
            link.textContent = sheet.message;
            item.appendChild(link);
            list.appendChild(item);
        });
        toggle(part('m-created-block'), list.children.length > 0);
    }

    function sendAll(automatic) {
        if (busy) {
            return;
        }
        setBusy(true);
        sync.send(automatic).then(function (count) {
            var notes = [root.dataset.msgSent.replace('%d', count.done)];
            if (count.left) {
                notes.push(root.dataset.msgLeft.replace('%d', count.left));
            }
            say(notes.join('. '), count.left ? 'warning' : 'success');
            renderCreated(count.created);
        }).catch(function (error) {
            if (error && error.message === 'account') {
                say(root.dataset.msgErased, 'warning');
                return;
            }
            explain(error);
        }).then(function () { return setBusy(false); });
    }

    // Réseau présent et saisies en attente : envoyer si la personne l'a demandé sur cet appareil, sinon le dire.
    function offerSending(isBack) {
        return store.all('entries').then(function (entries) {
            var waiting = entries.filter(function (entry) { return sync.isSendable(entry, true); }).length;
            if (!waiting || busy || !navigator.onLine) {
                return;
            }
            if (sync.isAutomatic()) {
                sendAll(true);
            } else if (isBack) {
                say(texts.network_back.replace('%d', waiting), 'info');
            }
        }).catch(explain);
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

    function compareCondition(body, entry, server) {
        if (entry.payload.observations !== undefined) {
            addComparison(body, texts.observations, entry.payload.observations || root.dataset.labelEmpty, server.observations || root.dataset.labelEmpty);
        }
        server.checklist.forEach(function (point) {
            var values = entry.payload.checklist || {};
            if (values[point.id] !== undefined) {
                addComparison(body, point.name, describeChecklist(point, values[point.id]), describeChecklist(point, point.value));
            }
        });
    }

    function compareReturn(body, entry, server) {
        var returns = server.returns;
        var line = function (state, comment) { return [returns.states[state], comment].filter(Boolean).join(' - '); };
        returns.items.forEach(function (item) {
            var value = (entry.payload.items || {})[item.id];
            if (value) {
                addComparison(body, item.name, line(value.state, value.comment), line(item.state, item.comment));
            }
        });
        returns.accessories.forEach(function (accessory) {
            var value = (entry.payload.accessories || {})[accessory.id];
            if (value !== undefined) {
                var describe = function (returned) { return returned ? root.dataset.labelReturned : root.dataset.labelNotReturned; };
                addComparison(body, accessory.name, describe(value === '1'), describe(accessory.returned));
            }
        });
    }

    function compareSheet(body, entry, server) {
        addComparison(body, root.dataset.labelUser, entry.holder || root.dataset.labelNobody, server.holder || root.dataset.labelNobody);
        if (server.last_sheet) {
            addComparison(body, root.dataset.labelLastSheet, '', server.last_sheet);
        }
    }

    function fillConflict(row, entry) {
        var server = entry.server;
        ({ condition: compareCondition, 'return': compareReturn, sheet: compareSheet })[entry.kind](part('f-compare', row), entry, server);
        if (entry.kind === 'sheet') {
            part('f-mine-text', row).textContent = root.dataset.labelCreateAnyway;
            part('f-theirs-text', row).textContent = root.dataset.labelCreateNot;
            part('f-mine-head', row).textContent = root.dataset.labelAtDeparture;
        }
        toggle(part('f-conflict', row), true);
        part('f-mine', row).addEventListener('click', function () {
            // Choix explicite : la saisie repart de la version de GLPI affichée ici. Si elle change encore
            // avant l'envoi, un nouveau conflit est signalé.
            entry.payload.base = entry.kind === 'return' ? server.returns.base : server.base;
            entry.holder = entry.kind === 'sheet' ? server.holder : '';
            entry.state = 'pending';
            entry.message = '';
            entry.server = null;
            store.put('entries', entry).then(function () { sendAll(false); }, explain);
        });
        part('f-theirs', row).addEventListener('click', function () {
            store.remove('entries', entry.uuid).then(function () { return sync.forget(entry); }).then(render, explain);
        });
    }

    function entryRow(entry, names) {
        var row = part('m-entry-template').content.cloneNode(true).firstElementChild;
        var state = part('f-state', row);
        var color = { pending: 'primary', conflict: 'warning', refused: 'danger' }[entry.state];
        state.classList.add('bg-' + color + '-subtle', 'text-' + color + '-emphasis');
        state.textContent = root.dataset['label' + entry.state.charAt(0).toUpperCase() + entry.state.slice(1)];
        part('f-kind', row).textContent = root.dataset['label' + entry.kind.charAt(0).toUpperCase() + entry.kind.slice(1)];
        var name = entry.kind === 'sheet' ? '' : names[(entry.kind === 'scan' ? 'c' : 's') + entry.items_id];
        part('f-title', row).textContent = (entry.kind === 'scan' ? entry.payload.code + ' - ' : '') + (name || entry.title || '');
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
        return Promise.all([store.all('campaigns'), store.all('sheets'), store.all('entries'), store.taken('item'), store.taken('person')]).then(function (data) {
            var names = {};
            var list = part('m-prepared-list');
            list.textContent = '';
            data[0].forEach(function (campaign) { names['c' + campaign.id] = campaign.name; });
            data[1].forEach(function (sheet) { names['s' + sheet.id] = sheet.item + ' (' + sheet.reference + ')'; });
            var addRow = function (storeName, key, name, row) {
                basketRow(list, name, texts.expires.replace('%s', new Date(store.expiryOf(row)).toLocaleDateString(texts.lang)), function () {
                    store.remove(storeName, key).then(render, explain);
                });
            };
            data[0].forEach(function (row) { addRow('campaigns', row.id, names['c' + row.id], row); });
            data[1].forEach(function (row) { addRow('sheets', row.id, names['s' + row.id], row); });
            data[3].concat(data[4]).forEach(function (row) { addRow('meta', row.key, row.name, row); });
            var hasWork = list.children.length > 0;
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
    part('m-send').addEventListener('click', function () { sendAll(false); });
    part('m-item-form').addEventListener('submit', function (event) {
        event.preventDefault();
        search();
    });
    part('m-add-person').addEventListener('click', addPerson);
    part('m-auto').addEventListener('change', function () {
        app.write('auto', this.checked ? account : null);
    });
    window.addEventListener('online', function () { offerSending(true); });
    part('m-erase').addEventListener('click', function () {
        if (window.confirm(root.dataset.msgErase)) {
            app.wipe().then(function () {
                say(root.dataset.msgErased, 'success');
                part('m-auto').checked = false;
                return render();
            });
        }
    });
    app.ready.then(store.purge).then(function () {
        part('m-auto').checked = app.read('auto') === account;
        // Textes de la page hors ligne : ceux de cette version, dans la langue actuelle.
        return app.read('owner') === account ? store.put('meta', { key: 'texts', value: texts }) : null;
    }).then(render, render).then(function () { return offerSending(false); });
})();
