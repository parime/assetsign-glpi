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


// Issue #377 : base locale (IndexedDB) de l'application mobile. Quatre rangements : meta (textes, et matériel
// et personnes emportés pour préparer des fiches), campaigns et sheets (ce qui a été emporté), entries (saisies
// à envoyer). Matériel et personnes sont dans meta pour garder la version 1 de la base : une page hors ligne
// plus ancienne, encore en cache sur l'appareil, l'ouvre toujours et ne perd aucune saisie. La connexion est ouverte pour
// chaque opération puis fermée, pour ne jamais bloquer l'effacement.
(function () {
    'use strict';

    var app = window.assetsignOffline;
    if (!app) {
        return;
    }
    var STORES = { meta: 'key', campaigns: 'id', sheets: 'id', entries: 'uuid' };

    function open() {
        return app.ready.then(function () {
            return new Promise(function (resolve, reject) {
                var request = window.indexedDB.open(app.prefix, 1);
                request.onupgradeneeded = function () {
                    Object.keys(STORES).forEach(function (name) {
                        request.result.createObjectStore(name, { keyPath: STORES[name] });
                    });
                };
                request.onsuccess = function () {
                    request.result.onversionchange = function () {
                        request.result.close();
                    };
                    resolve(request.result);
                };
                request.onerror = function () {
                    reject(request.error);
                };
            });
        });
    }

    // Une opération : résolue quand la transaction est vraiment écrite.
    function run(name, mode, action) {
        if (app.read('owner') === null) {
            // Données effacées (autre compte, déconnexion) pendant que cette page était ouverte.
            return mode === 'readonly' ? Promise.resolve(null) : Promise.reject(new Error('erased'));
        }
        return open().then(function (db) {
            return new Promise(function (resolve, reject) {
                var transaction = db.transaction(name, mode);
                var request = action(transaction.objectStore(name));
                transaction.oncomplete = function () {
                    db.close();
                    resolve(request ? request.result : null);
                };
                transaction.onabort = transaction.onerror = function () {
                    db.close();
                    reject(transaction.error);
                };
            });
        });
    }

    function all(name) {
        return run(name, 'readonly', function (store) { return store.getAll(); }).then(function (rows) { return rows || []; });
    }

    function get(name, key) {
        return run(name, 'readonly', function (store) { return store.get(key); });
    }

    function refreshCount() {
        return all('entries').then(function (entries) {
            if (app.read('owner') !== null) {
                app.write('pending', entries.length);
            }
            return entries.length;
        });
    }

    function put(name, value) {
        return run(name, 'readwrite', function (store) { return store.put(value); }).then(function () {
            app.write('touched', Date.now());
            return name === 'entries' ? refreshCount() : null;
        });
    }

    function remove(name, key) {
        return run(name, 'readwrite', function (store) { return store.delete(key); }).then(function () {
            return name === 'entries' ? refreshCount() : null;
        });
    }

    function expiryOf(record) {
        return record.saved + Number(app.read('days') || 0) * 86400000;
    }

    function itemKey(itemtype, id) {
        return 'item:' + itemtype + ':' + id;
    }

    // Matériel (« item ») ou personnes (« person ») emportés pour préparer des fiches, par nom.
    function taken(kind) {
        return all('meta').then(function (rows) {
            return rows.filter(function (row) { return row.kind === kind; }).sort(function (a, b) { return a.name.localeCompare(b.name); });
        });
    }

    // Chaque élément est effacé pour lui-même, une fois sa durée de conservation passée.
    function purge() {
        return Promise.all(['campaigns', 'sheets', 'entries', 'meta'].map(function (name) {
            return all(name).then(function (rows) {
                return Promise.all(rows.filter(function (row) {
                    return row.saved && expiryOf(row) < Date.now();
                }).map(function (row) {
                    return remove(name, row[STORES[name]]);
                }));
            });
        }));
    }

    // crypto.randomUUID() demande un navigateur récent ; getRandomValues() existe partout.
    function uuid() {
        var bytes = window.crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        var hex = Array.prototype.map.call(bytes, function (byte) { return (byte + 256).toString(16).slice(1); }).join('');
        return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
    }

    // state : pending (à envoyer), conflict ou refused (réponse de GLPI, avec message).
    // sent : envoi commencé et réponse jamais reçue ; la saisie ne change plus avant un nouvel envoi.
    function newEntry(kind, itemsId, payload) {
        var now = Date.now();
        return { uuid: uuid(), kind: kind, items_id: itemsId, payload: payload, state: 'pending', message: '', sent: false, saved: now, device_time: new Date(now).toISOString() };
    }

    app.store = { taken: taken, itemKey: itemKey, all: all, get: get, put: put, remove: remove, purge: purge, newEntry: newEntry, expiryOf: expiryOf, refreshCount: refreshCount };
})();
