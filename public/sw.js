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


// Issue #377 : service worker de l'application mobile, limité au dossier du plugin. Il garde une liste
// fermée de fichiers statiques et la page hors ligne ; aucune page de GLPI, aucune réponse d'une session
// n'est mise en cache. Sans réseau, l'ouverture d'une page du plugin mène à offline.html.
(function () {
    'use strict';

    var scope = self.registration.scope;
    var prefix = 'assetsign-offline:' + new URL(scope).pathname + ':';
    var cacheName = prefix + (new URL(self.location.href).searchParams.get('v') || '0');
    var FILES = [
        'offline.html',
        'css/offline.css',
        'js/offline/guard.js',
        'js/offline/store.js',
        'js/offline/sync.js',
        'js/offline/offline.js',
        'js/inventory/camera.js',
        'lib/scan/jsQR.js',
        'images/app/icon-192.png',
        'images/damage-views/arriere.jpg',
        'images/damage-views/avant.jpg',
        'images/damage-views/dessous.jpg',
        'images/damage-views/arriere_telephone.jpg',
        'images/damage-views/avant_telephone.jpg',
        'images/damage-views/dessous_telephone.jpg'
    ];

    self.addEventListener('install', function (event) {
        event.waitUntil(self.caches.open(cacheName).then(function (cache) {
            return cache.addAll(FILES.map(function (file) {
                // Sans le cache HTTP : GLPI annonce ces fichiers valables un mois.
                return new Request(scope + file, { cache: 'reload', redirect: 'error' });
            }));
        }).then(function () {
            return self.skipWaiting();
        }));
    });

    self.addEventListener('activate', function (event) {
        event.waitUntil(self.caches.keys().then(function (names) {
            return Promise.all(names.filter(function (name) {
                return name.indexOf(prefix) === 0 && name !== cacheName;
            }).map(function (name) {
                return self.caches.delete(name);
            }));
        }).then(function () {
            return self.clients.claim();
        }));
    });

    self.addEventListener('fetch', function (event) {
        var request = event.request;
        var url = request.url.split(/[?#]/)[0];
        if (request.method !== 'GET' || url.indexOf(scope) !== 0) {
            return;
        }
        if (FILES.indexOf(url.slice(scope.length)) !== -1) {
            event.respondWith(self.caches.open(cacheName).then(function (cache) {
                return cache.match(url);
            }).then(function (cached) {
                return cached || fetch(request);
            }));
            return;
        }
        if (request.mode === 'navigate') {
            event.respondWith(fetch(request).catch(function () {
                return Response.redirect(scope + 'offline.html', 302);
            }));
        }
    });
})();
