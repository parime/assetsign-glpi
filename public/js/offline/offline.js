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


// Issue #377 : saisie sans réseau (offline.html). Lit ce qui a été emporté et garde chaque saisie dans la base
// locale au fur et à mesure ; n'envoie rien lui-même : l'envoi se fait depuis front/mobile.php, connecté.
(function () {
    'use strict';

    var app = window.assetsignOffline;
    var store = app && app.store;
    var texts = null;
    var camera = null;
    var current = null;
    var MAX_SIDE = 1600;

    function part(name, parent) {
        return (parent || document).querySelector('[data-o-' + name + ']');
    }

    function make(tag, className, text) {
        var element = document.createElement(tag);
        element.className = className || '';
        element.textContent = text || '';
        return element;
    }

    function show(name) {
        ['empty', 'home', 'scan', 'sheet'].forEach(function (section) {
            part(section).hidden = section !== name;
        });
        window.scrollTo(0, 0);
    }

    function fail() {
        var place = current && current.sheet ? part('saved') : part('scan-message');
        place.classList.add('error');
        place.textContent = texts.save_failed;
    }

    // GLPI joignable ou non : « en ligne » pour le navigateur veut seulement dire « relié à un réseau ».
    var reachable = false;

    function showNetwork() {
        var pill = part('network');
        pill.textContent = texts ? (reachable ? texts.online : texts.offline) : '';
        pill.hidden = !texts;
        pill.className = 'pill ' + (reachable ? 'on' : 'off');
        part('when-online').hidden = !reachable;
        part('when-offline').hidden = reachable;
    }

    function network() {
        var probe = navigator.onLine ? fetch(app.base + 'manifest.json', { method: 'HEAD', cache: 'no-store' }) : Promise.reject(new Error('offline'));
        return probe.then(function (res) { return res.ok; }, function () { return false; }).then(function (answer) {
            reachable = answer;
            showNetwork();
        });
    }

    // --- Liste ------------------------------------------------------------------------------------------
    function openButton(title, detail, count, action) {
        var item = make('li');
        var button = make('button', 'open');
        button.type = 'button';
        button.appendChild(make('strong', '', title));
        button.appendChild(make('span', 'note', detail));
        if (count) {
            button.appendChild(make('span', 'note', texts.pending.replace('%d', count)));
        }
        button.addEventListener('click', action);
        item.appendChild(button);
        return item;
    }

    function home() {
        if (camera) {
            camera.stop();
        }
        current = null;
        return Promise.all([store.all('campaigns'), store.all('sheets'), store.all('entries')]).then(function (data) {
            var entries = data[2];
            if (!data[0].length && !data[1].length && !entries.length) {
                show('empty');
                return;
            }
            var pendingFor = function (isScan, id) {
                return entries.filter(function (entry) { return (entry.kind === 'scan') === isScan && entry.items_id === id; }).length;
            };
            var expires = function (row) {
                return texts.expires.replace('%s', new Date(store.expiryOf(row)).toLocaleDateString(texts.lang));
            };
            part('pending').hidden = !entries.length;
            part('pending-count').textContent = texts.pending.replace('%d', entries.length);
            part('campaigns-block').hidden = !data[0].length;
            part('sheets-block').hidden = !data[1].length;
            part('campaigns').textContent = '';
            part('sheets').textContent = '';
            data[0].forEach(function (campaign) {
                part('campaigns').appendChild(openButton(campaign.name, expires(campaign), pendingFor(true, campaign.id), function () { openCampaign(campaign); }));
            });
            data[1].forEach(function (sheet) {
                var detail = [sheet.type + ' ' + sheet.reference, sheet.serial, expires(sheet)].filter(Boolean).join(' - ');
                part('sheets').appendChild(openButton(sheet.item, detail, pendingFor(false, sheet.id), function () { openSheet(sheet); }));
            });
            show('home');
        });
    }

    // --- Inventaire : scans -----------------------------------------------------------------------------
    function campaignScans() {
        return store.all('entries').then(function (entries) {
            return entries.filter(function (entry) { return entry.kind === 'scan' && entry.items_id === current.campaign.id; });
        });
    }

    function renderScans() {
        return campaignScans().then(function (scans) {
            var list = part('scans');
            list.textContent = '';
            scans.sort(function (a, b) { return b.saved - a.saved; }).forEach(function (entry) {
                var item = make('li', 'row');
                var label = make('div', '', entry.payload.code);
                var place = current.campaign.locations.filter(function (location) { return String(location.id) === String(entry.payload.locations_id); })[0];
                label.appendChild(make('div', 'note', [new Date(entry.device_time).toLocaleString(texts.lang), place && place.name, entry.message].filter(Boolean).join(' - ')));
                var button = make('button', 'danger', texts.remove);
                button.type = 'button';
                button.setAttribute('aria-label', texts.remove + ' ' + entry.payload.code);
                button.addEventListener('click', function () {
                    store.remove('entries', entry.uuid).then(renderScans, fail);
                });
                item.appendChild(label);
                item.appendChild(button);
                list.appendChild(item);
            });
        });
    }

    // Un scan après l'autre : une douchette tape plus vite que la base n'écrit.
    var scanQueue = Promise.resolve();

    function addScan(code) {
        code = code.trim().slice(0, 255);
        if (code === '' || !current || !current.campaign) {
            return;
        }
        var campaign = current.campaign;
        var location = part('location').value;
        scanQueue = scanQueue.then(campaignScans).then(function (scans) {
            var known = scans.some(function (entry) { return entry.payload.code === code; });
            var message = part('scan-message');
            message.classList.remove('error');
            if (known) {
                message.textContent = texts.scan_known.replace('%s', code);
                return null;
            }
            var entry = store.newEntry('scan', campaign.id, { code: code, locations_id: location });
            entry.title = campaign.name;
            return store.put('entries', entry).then(function () {
                message.textContent = texts.scan_saved.replace('%s', code);
                if (navigator.vibrate) {
                    navigator.vibrate(80);
                }
                return renderScans();
            });
        }).catch(fail);
    }

    function openCampaign(campaign) {
        current = { campaign: campaign };
        part('name', part('scan')).textContent = campaign.name;
        part('scan-message').textContent = '';
        var select = part('location');
        select.textContent = '';
        campaign.locations.forEach(function (location) {
            select.appendChild(new Option(location.name, location.id));
        });
        renderScans().then(function () { show('scan'); }, fail);
    }

    // --- Fiche : état des lieux ---------------------------------------------------------------------------
    // Seulement ce qui diffère de la version emportée ; rien de saisi, rien à envoyer.
    function readCondition() {
        var sheet = current.sheet;
        var payload = { base: sheet.base };
        var checklist = {};
        if (sheet.observations_enabled && part('observations').value !== sheet.observations) {
            payload.observations = part('observations').value;
        }
        sheet.checklist.forEach(function (point) {
            var field = part('checklist').querySelector('[name="point-' + point.id + '"]');
            var value = point.type === 0 ? (field.checked ? '1' : null) : field.value.trim();
            if (point.type === 0 ? value !== null && point.value === null : value !== '' && value !== point.value) {
                checklist[point.id] = value;
            }
        });
        if (Object.keys(checklist).length) {
            payload.checklist = checklist;
        }
        if (current.markers.length) {
            payload.markers = current.markers;
        }
        return Object.keys(payload).length > 1 ? payload : null;
    }

    var saving = Promise.resolve();

    function saveCondition() {
        var state = current;
        var payload = readCondition();
        saving = saving.then(function () {
            return state.entry ? store.get('entries', state.entry.uuid) : null;
        }).then(function (stored) {
            // Envoyée depuis un autre onglet entre-temps : GLPI l'a peut-être déjà, ne pas la réécrire.
            if (state.entry && (!stored || stored.sent)) {
                throw new Error('sent');
            }
            if (!payload) {
                var old = state.entry;
                state.entry = null;
                return old ? store.remove('entries', old.uuid) : null;
            }
            var fresh = store.newEntry('condition', state.sheet.id, payload);
            fresh.title = state.sheet.item + ' (' + state.sheet.reference + ')';
            if (state.entry) {
                fresh.uuid = state.entry.uuid;
            }
            state.entry = fresh;
            return store.put('entries', fresh);
        }).then(function () {
            saidSaved();
        }).catch(fail);
        return saving;
    }

    function saidSaved() {
        var place = part('saved');
        place.classList.remove('error');
        place.textContent = texts.saved_at.replace('%s', new Date().toLocaleTimeString(texts.lang));
        part('discard').hidden = !(current && current.entry);
    }

    function renderChecklist(values) {
        var box = part('checklist');
        box.textContent = '';
        current.sheet.checklist.forEach(function (point) {
            var name = 'point-' + point.id;
            var typed = values[point.id];
            var field;
            var wrapper = make('div', 'field');
            var label = make('label', point.type === 0 ? 'check' : '', '');
            label.htmlFor = name;
            if (point.type === 0) {
                field = make('input');
                field.type = 'checkbox';
                field.checked = typed !== undefined || point.value !== null;
                // GLPI ne retire pas une case déjà cochée sur la fiche : même règle ici.
                field.disabled = point.value !== null;
                label.appendChild(field);
                label.appendChild(make('span', '', point.name + (point.value !== null ? ' (' + texts.already_checked + ')' : '')));
                wrapper.appendChild(label);
            } else {
                label.textContent = point.name;
                field = make(point.type === 2 ? 'select' : 'input');
                if (point.type === 2) {
                    field.appendChild(new Option('', ''));
                    point.options.forEach(function (option) { field.appendChild(new Option(option, option)); });
                } else {
                    field.type = 'text';
                }
                field.value = typed !== undefined ? typed : (point.value || '');
                wrapper.appendChild(label);
                wrapper.appendChild(field);
            }
            field.id = name;
            field.name = name;
            box.appendChild(wrapper);
        });
    }

    function renderMarkers() {
        document.querySelectorAll('.dot').forEach(function (dot) { dot.remove(); });
        var list = part('markers');
        list.textContent = '';
        current.markers.forEach(function (marker, index) {
            var number = index + 1;
            var title = texts.marker.replace('%d', number);
            var dot = make('span', 'dot' + (marker.severity ? ' major' : ''), String(number));
            dot.style.left = marker.x + '%';
            dot.style.top = marker.y + '%';
            var view = document.querySelector('[data-view="' + marker.view_index + '"]');
            if (view) {
                view.appendChild(dot);
            }
            var item = make('li');
            var label = make('label', '', title + ' - ' + texts.damage_text);
            var input = make('input');
            input.type = 'text';
            input.maxLength = 255;
            input.id = 'marker-' + index;
            label.htmlFor = input.id;
            input.value = marker.description;
            input.addEventListener('change', function () {
                marker.description = input.value;
                saveCondition();
            });
            var row = make('div', 'row');
            var major = make('label', 'check');
            var box = make('input');
            box.type = 'checkbox';
            box.checked = marker.severity === 1;
            box.addEventListener('change', function () {
                marker.severity = box.checked ? 1 : 0;
                dot.classList.toggle('major', box.checked);
                saveCondition();
            });
            major.appendChild(box);
            major.appendChild(make('span', '', texts.damage_major));
            var button = make('button', 'danger', texts.remove);
            button.type = 'button';
            button.setAttribute('aria-label', texts.remove + ' ' + title);
            button.addEventListener('click', function () {
                current.markers.splice(index, 1);
                renderMarkers();
                saveCondition();
            });
            row.appendChild(major);
            row.appendChild(button);
            [label, input, row].forEach(function (element) { item.appendChild(element); });
            list.appendChild(item);
        });
    }

    function renderViews() {
        var box = part('views');
        box.textContent = '';
        current.sheet.views.forEach(function (view) {
            var figure = make('figure');
            var area = make('button', 'view');
            area.type = 'button';
            area.dataset.view = view.index;
            area.setAttribute('aria-label', view.label);
            var image = make('img');
            image.src = view.image;
            image.alt = '';
            area.appendChild(image);
            area.addEventListener('click', function (event) {
                var rect = area.getBoundingClientRect();
                // Au clavier, un clic n'a pas de position : le repère se pose au centre.
                var byKeyboard = event.detail === 0;
                var place = function (at, start, size) {
                    return byKeyboard ? 50 : Math.round(Math.min(100, Math.max(0, (at - start) / size * 100)) * 100) / 100;
                };
                current.markers.push({ view_index: view.index, x: place(event.clientX, rect.left, rect.width), y: place(event.clientY, rect.top, rect.height), description: '', severity: 0 });
                renderMarkers();
                saveCondition();
                document.getElementById('marker-' + (current.markers.length - 1)).focus();
            });
            figure.appendChild(area);
            figure.appendChild(make('figcaption', 'note', view.label));
            box.appendChild(figure);
        });
    }

    // Photo réduite et réécrite en JPEG : plus légère, et sans position GPS ni autre métadonnée.
    function shrink(file) {
        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(file);
            var image = new Image();
            image.onload = function () {
                var scale = Math.min(1, MAX_SIDE / Math.max(image.naturalWidth, image.naturalHeight));
                var canvas = make('canvas');
                canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
                canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
                canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
                URL.revokeObjectURL(url);
                canvas.toBlob(function (blob) {
                    if (blob) {
                        resolve(blob);
                    } else {
                        reject(new Error('photo'));
                    }
                }, 'image/jpeg', 0.85);
            };
            image.onerror = function () {
                URL.revokeObjectURL(url);
                reject(new Error('photo'));
            };
            image.src = url;
        });
    }

    function renderPhotos() {
        return store.all('entries').then(function (entries) {
            var photos = entries.filter(function (entry) { return entry.kind === 'photo' && entry.items_id === current.sheet.id; });
            var left = Math.max(0, current.sheet.photos_left - photos.length);
            var list = part('photos');
            list.textContent = '';
            part('photo-left').textContent = texts.photo_left.replace('%d', left);
            part('photo-button').hidden = left === 0;
            photos.forEach(function (entry, index) {
                var title = texts.photo_n.replace('%d', index + 1);
                var item = make('li');
                var image = make('img');
                image.alt = title;
                image.onload = function () { URL.revokeObjectURL(image.src); };
                image.src = URL.createObjectURL(entry.photo);
                var button = make('button', 'danger', texts.remove);
                button.type = 'button';
                button.setAttribute('aria-label', texts.remove + ' ' + title);
                button.addEventListener('click', function () {
                    store.remove('entries', entry.uuid).then(renderPhotos, fail);
                });
                [image, make('span', 'note', entry.message || title), button].forEach(function (element) { item.appendChild(element); });
                list.appendChild(item);
            });
        });
    }

    function addPhoto(input) {
        var file = input.files[0];
        var sheet = current.sheet;
        input.value = '';
        if (!file) {
            return;
        }
        shrink(file).then(function (blob) {
            var entry = store.newEntry('photo', sheet.id, {});
            entry.photo = blob;
            entry.title = sheet.item + ' (' + sheet.reference + ')';
            return store.put('entries', entry).then(renderPhotos).then(saidSaved);
        }).catch(function (error) {
            if (error && error.message === 'photo') {
                part('saved').classList.add('error');
                part('saved').textContent = texts.photo_bad;
            } else {
                fail();
            }
        });
    }

    function openSheet(sheet) {
        return store.all('entries').then(function (entries) {
            var entry = entries.filter(function (row) { return row.kind === 'condition' && row.items_id === sheet.id; })[0] || null;
            var payload = entry ? entry.payload : {};
            current = { sheet: sheet, entry: entry, markers: (payload.markers || []).slice() };
            part('name', part('sheet')).textContent = sheet.item;
            part('sheet-detail').textContent = [sheet.type + ' ' + sheet.reference, sheet.serial, entry && entry.message].filter(Boolean).join(' - ');
            part('saved').classList.remove('error');
            part('saved').textContent = texts.autosave;
            part('observations-block').hidden = !sheet.observations_enabled;
            part('checklist-block').hidden = !sheet.checklist.length;
            part('damage-block').hidden = !sheet.views.length;
            part('observations').value = payload.observations !== undefined ? payload.observations : sheet.observations;
            part('locked').hidden = !(entry && entry.sent);
            part('fields').disabled = !!(entry && entry.sent);
            part('discard').hidden = !entry || entry.sent;
            renderChecklist(payload.checklist || {});
            renderViews();
            renderMarkers();
            return renderPhotos();
        }).then(function () { show('sheet'); }).catch(fail);
    }

    // --- Démarrage --------------------------------------------------------------------------------------
    function start() {
        document.documentElement.lang = texts.lang;
        document.title = texts.title;
        document.querySelectorAll('[data-t]').forEach(function (element) {
            element.textContent = texts[element.dataset.t] || '';
        });
        part('empty-texts').textContent = '';
        part('empty-texts').appendChild(make('p', '', texts.nothing));
        document.querySelectorAll('[data-o-back]').forEach(function (button) {
            button.addEventListener('click', function () { saving.then(home); });
        });
        camera = window.assetsignQrCamera({
            start: part('camera-start'),
            stop: part('camera-stop'),
            video: part('video'),
            canvas: part('canvas'),
            say: function (text) { part('camera-status').textContent = text; },
            onCode: addScan,
            messages: { none: texts.camera_none, denied: texts.camera_denied, ready: texts.camera_ready }
        });
        part('code-form').addEventListener('submit', function (event) {
            event.preventDefault();
            addScan(part('code').value);
            part('code').value = '';
            part('code').focus();
        });
        part('observations').addEventListener('change', saveCondition);
        part('checklist').addEventListener('change', saveCondition);
        // Le téléphone peut fermer l'application sans prévenir : garder aussi le texte en cours de frappe.
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'hidden' && current && current.sheet && !part('fields').disabled) {
                saveCondition();
            }
        });
        part('photo').addEventListener('change', function () { addPhoto(this); });
        part('discard').addEventListener('click', function () {
            if (!window.confirm(texts.discard_confirm)) {
                return;
            }
            saving.then(function () {
                return current.entry ? store.remove('entries', current.entry.uuid) : null;
            }).then(function () { return openSheet(current.sheet); }).catch(fail);
        });
        return home();
    }

    var theme = app && app.read('theme');
    document.documentElement.dataset.theme = theme || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    window.addEventListener('online', network);
    window.addEventListener('offline', network);
    window.setInterval(function () {
        if (texts && document.visibilityState === 'visible') {
            network();
        }
    }, 15000);
    // Données effacées depuis un autre onglet (déconnexion, autre compte) : ne plus rien montrer.
    window.addEventListener('storage', function (event) {
        if (app && event.key === app.prefix + ':owner' && event.newValue === null) {
            window.location.reload();
        }
    });
    (store && window.indexedDB ? app.ready.then(store.purge).then(function () { return store.get('meta', 'texts'); }) : Promise.resolve(null)).then(function (row) {
        texts = row ? row.value : null;
        showNetwork();
        network();
        return texts ? start() : show('empty');
    }).catch(function () {
        showNetwork();
        show('empty');
    });
})();
