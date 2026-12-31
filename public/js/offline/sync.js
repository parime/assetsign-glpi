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


// Issue #377 : envoi des saisies à front/offlinesync.php, une par une. Partagé par la page Parc > AssetSign >
// Mobile (mobile.js) et la page hors ligne (offline.js), qui affichent chacune le résultat à leur façon.
(function () {
    'use strict';

    var app = window.assetsignOffline;
    if (!app || !app.store) {
        return;
    }
    var store = app.store;
    var url = app.base + 'front/offlinesync.php';
    var token = '';

    // Une réponse qui n'est pas du JSON est une page de connexion ou un refus : « session ».
    function call(address, body) {
        var headers = { 'X-Requested-With': 'XMLHttpRequest' };
        if (body) {
            headers['X-Glpi-Csrf-Token'] = token;
        }
        return fetch(address, { method: body ? 'POST' : 'GET', body: body || undefined, headers: headers, credentials: 'same-origin', cache: 'no-store' }).then(function (res) {
            token = res.headers.get('X-Assetsign-Csrf-Token') || '';
            if (!res.ok || (res.headers.get('Content-Type') || '').indexOf('application/json') !== 0) {
                throw new Error('session');
            }
            return res.json().catch(function () {
                throw new Error('network');
            });
        }, function () {
            throw new Error('network');
        });
    }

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

    // Ce qui a été emporté pour cette saisie ne correspond plus à GLPI : à emporter de nouveau.
    function forget(entry) {
        if (entry.kind === 'sheet') {
            return store.remove('meta', store.itemKey(entry.payload.itemtype, entry.items_id));
        }
        return entry.kind === 'condition' || entry.kind === 'return' ? store.remove('sheets', entry.items_id) : Promise.resolve();
    }

    function sendOne(entry, count) {
        // Marquée avant l'envoi : si la réponse se perd, la saisie n'est plus modifiable avant son renvoi.
        entry.sent = true;
        return store.put('entries', entry).then(function () {
            return call(url, bodyOf(entry));
        }).then(function (answer) {
            if (answer.result === 'account') {
                return app.wipe().then(function () { throw new Error('account'); });
            }
            if (answer.result === 'done') {
                count.done++;
                if (answer.url) {
                    count.created.push({ url: answer.url, message: answer.message });
                }
                return store.remove('entries', entry.uuid).then(function () { return forget(entry); });
            }
            count.left++;
            entry.sent = false;
            entry.state = answer.result === 'conflict' ? 'conflict' : 'refused';
            entry.message = answer.message;
            entry.server = answer.server || null;
            return store.put('entries', entry);
        });
    }

    // Un conflit attend le choix de la personne ; une saisie refusée ne repart que si elle le demande.
    function isSendable(entry, automatic) {
        return entry.state === 'pending' || (!automatic && entry.state === 'refused');
    }

    // Résolue avec { done, left, created } ; rejetée avec « session », « network » ou « account ».
    function send(automatic) {
        var count = { done: 0, left: 0, created: [] };
        // Jeton CSRF frais et compte connecté, demandés à GLPI au début de chaque envoi.
        return call(url).then(function (session) {
            if (String(session.account) !== app.read('owner')) {
                return app.wipe().then(function () { throw new Error('account'); });
            }
            return store.all('entries');
        }).then(function (entries) {
            // Dans l'ordre de saisie.
            return entries.sort(function (a, b) { return a.saved - b.saved; }).reduce(function (previous, entry) {
                return previous.then(function () {
                    if (!isSendable(entry, automatic)) {
                        count.left++;
                        return null;
                    }
                    return sendOne(entry, count);
                });
            }, Promise.resolve());
        }).then(function () {
            return count;
        });
    }

    // Envoi automatique : choix fait sur cet appareil, valable pour ce seul compte, effacé avec le reste.
    function isAutomatic() {
        return app.read('auto') !== null && app.read('auto') === app.read('owner');
    }

    app.sync = { url: url, call: call, send: send, isSendable: isSendable, isAutomatic: isAutomatic, forget: forget };
})();
