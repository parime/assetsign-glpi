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


// Issue #377 : données hors ligne de l'appareil. Chargé sur les pages de GLPI quand l'option est active.
// Efface tout quand un autre compte est connecté, à la déconnexion, une fois la durée de conservation
// passée ou quand l'option est retirée. N'ouvre aucune base et n'écrit rien tant que la personne n'a rien
// emporté. Sert aussi de socle à store.js (préfixe des clés, effacement).
(function () {
    'use strict';

    var match = document.currentScript.src.match(/^([^?#]*\/)js\/offline\/guard\.js/);
    if (!match) {
        return;
    }
    var base = match[1];
    var path = new URL(base).pathname;
    var prefix = 'assetsign-offline:' + path;

    function read(key) {
        try {
            return window.localStorage.getItem(prefix + ':' + key);
        } catch (e) {
            return null;
        }
    }

    function write(key, value) {
        try {
            if (value === null) {
                window.localStorage.removeItem(prefix + ':' + key);
            } else {
                window.localStorage.setItem(prefix + ':' + key, String(value));
            }
        } catch (e) {
            // Stockage refusé par le navigateur : store.js le signale à l'enregistrement.
        }
    }

    // « wiping » reste posé si la page se ferme avant la fin : l'effacement reprend à la page suivante.
    function wipe() {
        write('wiping', '1');
        ['owner', 'pending', 'touched', 'days', 'logout', 'theme', 'auto'].forEach(function (key) {
            write(key, null);
        });
        return new Promise(function (resolve) {
            if (!window.indexedDB) {
                resolve();
                return;
            }
            var request = window.indexedDB.deleteDatabase(prefix);
            request.onsuccess = function () {
                write('wiping', null);
                resolve();
            };
            request.onerror = resolve;
        });
    }

    // Option retirée : le service worker et les fichiers statiques gardés partent aussi.
    function removeApp() {
        var jobs = [wipe()];
        if ('serviceWorker' in navigator) {
            jobs.push(navigator.serviceWorker.getRegistration(base).then(function (registration) {
                return registration && registration.scope === base ? registration.unregister() : null;
            }));
        }
        if ('caches' in window) {
            jobs.push(window.caches.keys().then(function (names) {
                return Promise.all(names.filter(function (name) {
                    return name.indexOf(prefix + ':') === 0;
                }).map(function (name) {
                    return window.caches.delete(name);
                }));
            }));
        }
        return Promise.all(jobs).then(function () {
            write('worker', null);
        });
    }

    function isExpired() {
        var touched = Number(read('touched') || 0);
        return touched > 0 && touched + Number(read('days') || 0) * 86400000 < Date.now();
    }

    window.assetsignOffline = { base: base, prefix: prefix, read: read, write: write, wipe: wipe, removeApp: removeApp, ready: Promise.resolve() };

    function checkAccount() {
        var meta = document.querySelector('meta[name="assetsign-offline"]');
        var owner = read('owner');
        if (meta && meta.content === 'off') {
            return owner !== null || read('worker') !== null || read('wiping') !== null ? removeApp() : null;
        }
        // Page hors ligne : pas de balise, seule la durée de conservation est contrôlée.
        // « 0 » : page affichée sans session ouverte (session terminée), ce n'est pas un autre compte.
        var otherAccount = meta && meta.content !== '0' && owner !== null && owner !== meta.content;
        return otherAccount || read('wiping') !== null || (owner !== null && isExpired()) ? wipe() : null;
    }

    window.assetsignOffline.ready = new Promise(function (resolve) {
        var run = function () {
            Promise.resolve(checkAccount()).then(resolve, resolve);
        };
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', run);
        } else {
            run();
        }
    });

    // Déconnexion volontaire : effacer avant de quitter la page. Une session qui expire toute seule
    // n'efface rien, sinon le travail fait sans réseau serait perdu au retour.
    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('a[href*="/front/logout.php"]') : null;
        if (!link || read('owner') === null) {
            return;
        }
        event.preventDefault();
        if (Number(read('pending') || 0) > 0 && !window.confirm(read('logout') || '')) {
            return;
        }
        var leave = function () {
            window.location.href = link.href;
        };
        Promise.race([wipe(), new Promise(function (resolve) { setTimeout(resolve, 1500); })]).then(leave, leave);
    }, true);
})();
