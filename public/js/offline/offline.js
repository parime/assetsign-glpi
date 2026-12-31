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
// locale au fur et à mesure. Le réseau revenu, propose l'envoi (sync.js), ou le fait si la personne l'a choisi sur
// cet appareil ; seulement depuis la liste, jamais pendant qu'une saisie est ouverte.
(function () {
    'use strict';

    var app = window.assetsignOffline;
    var store = app && app.store;
    var sync = app && app.sync;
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
        ['empty', 'home', 'scan', 'sheet', 'create'].forEach(function (section) {
            part(section).hidden = section !== name;
        });
        showOffer();
        window.scrollTo(0, 0);
    }

    function fail() {
        var place = part('scan-message');
        if (current && current.sheet) {
            place = part('saved');
        } else if (current && current.create) {
            place = part('create-message');
        }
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
        if (texts) {
            part('when-online').hidden = !reachable;
            // Textes gardés d'une version précédente : pas de lien sans libellé.
            part('glpi').hidden = !reachable || !texts.glpi;
            part('pending-text').hidden = reachable;
            part('pending-text').textContent = sync.isAutomatic() && texts.send_auto ? texts.send_auto : texts.send_later;
            showOffer();
        }
    }

    // --- Envoi au retour du réseau ------------------------------------------------------------------------
    var sending = false;
    // Session terminée : ne pas réessayer seul toutes les quinze secondes.
    var paused = false;

    // Pendant une saisie : un message propose l'envoi. Sur la liste, le bouton y est déjà.
    function showOffer() {
        var count = Number(app.read('pending') || 0);
        var visible = !!(texts && texts.network_back && reachable && current && count && !sending);
        part('back-online').hidden = !visible;
        part('back-online-text').textContent = visible ? texts.network_back.replace('%d', count) : '';
    }

    function showResult(message, isError, count) {
        part('result').hidden = message === '';
        part('result-text').textContent = message;
        part('result-text').className = isError ? 'error' : 'saved';
        part('result-text').classList.toggle('warning', !!(count && count.left));
        part('result-link').hidden = !isError && !(count && count.left);
        var list = part('created');
        list.textContent = '';
        (count ? count.created : []).forEach(function (sheet) {
            var item = make('li');
            var link = make('a', '', sheet.message);
            link.href = sheet.url;
            item.appendChild(link);
            list.appendChild(item);
        });
    }

    function sendEntries(automatic) {
        if (sending || current) {
            return Promise.resolve();
        }
        sending = true;
        paused = false;
        part('home').querySelectorAll('button').forEach(function (button) { button.disabled = true; });
        showResult(texts.sending || '', false);
        return sync.send(automatic).then(function (count) {
            var message = (texts.sent || '%d').replace('%d', count.done);
            showResult(message + (count.left && texts.sent_left ? '. ' + texts.sent_left.replace('%d', count.left) : ''), false, count);
        }, function (error) {
            var kind = error && ['session', 'network', 'account'].indexOf(error.message) !== -1 ? error.message : 'storage';
            if (kind === 'network') {
                reachable = false;
                showNetwork();
            }
            paused = kind !== 'network';
            showResult(texts['send_' + kind] || '', true);
            if (kind === 'account') {
                part('empty-texts').textContent = texts.send_account;
            }
        }).then(function () {
            sending = false;
            return home();
        });
    }

    function sendIfAutomatic() {
        if (!sync.isAutomatic() || !reachable || current || sending || paused) {
            return Promise.resolve();
        }
        return store.all('entries').then(function (entries) {
            var waiting = entries.some(function (entry) { return sync.isSendable(entry, true); });
            return waiting && !current && !sending ? sendEntries(true) : null;
        });
    }

    function network() {
        var probe = navigator.onLine ? fetch(app.base + 'manifest.json', { method: 'HEAD', cache: 'no-store' }) : Promise.reject(new Error('offline'));
        return probe.then(function (res) { return res.ok; }, function () { return false; }).then(function (answer) {
            reachable = answer;
            showNetwork();
            return texts && !part('home').hidden ? sendIfAutomatic() : null;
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
        return Promise.all([store.all('campaigns'), store.all('sheets'), store.all('entries'), store.taken('item')]).then(function (data) {
            var entries = data[2];
            if (!data[0].length && !data[1].length && !entries.length && !data[3].length && part('result').hidden) {
                show('empty');
                return;
            }
            var planned = entries.filter(function (entry) { return entry.kind === 'sheet'; }).length;
            var pendingFor = function (isScan, id) {
                return entries.filter(function (entry) { return entry.kind !== 'sheet' && (entry.kind === 'scan') === isScan && entry.items_id === id; }).length;
            };
            part('create-block').textContent = '';
            part('create-block').hidden = !data[3].length && !planned;
            part('create-block').appendChild(openButton(texts.create, texts.create_detail, planned, openCreate));
            // Textes gardés par une version plus ancienne : seul le lien vers GLPI a un nom.
            part('send').hidden = !texts.send_now;
            part('send').disabled = !entries.some(function (entry) { return sync.isSendable(entry, false); });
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
        showResult('', false);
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

    // Accessoires et matériels rendus : seulement les lignes changées.
    function readReturn() {
        var returns = current.sheet.returns;
        var items = {};
        var accessories = {};
        if (!returns) {
            return null;
        }
        returns.items.forEach(function (item) {
            var state = Number(document.getElementById('return-' + item.id).value);
            var comment = document.getElementById('return-comment-' + item.id).value.trim();
            if (state !== item.state || comment !== item.comment) {
                items[item.id] = { state: state, comment: comment };
            }
        });
        returns.accessories.forEach(function (accessory) {
            var isReturned = document.getElementById('accessory-' + accessory.id).checked;
            if (isReturned !== accessory.returned) {
                accessories[accessory.id] = isReturned ? '1' : '0';
            }
        });
        return Object.keys(items).length + Object.keys(accessories).length ? { base: returns.base, items: items, accessories: accessories } : null;
    }

    var saving = Promise.resolve();

    // Une saisie par fiche et par sorte (« condition », « return »), réécrite à chaque changement.
    function saveSheetEntry(kind, payload) {
        var state = current;
        saving = saving.then(function () {
            return state.entries[kind] ? store.get('entries', state.entries[kind].uuid) : null;
        }).then(function (stored) {
            var old = state.entries[kind];
            // Envoyée depuis un autre onglet entre-temps : GLPI l'a peut-être déjà, ne pas la réécrire.
            if (old && (!stored || stored.sent)) {
                throw new Error('sent');
            }
            if (!payload) {
                state.entries[kind] = null;
                return old ? store.remove('entries', old.uuid) : null;
            }
            var fresh = store.newEntry(kind, state.sheet.id, payload);
            fresh.title = state.sheet.item + ' (' + state.sheet.reference + ')';
            if (old) {
                fresh.uuid = old.uuid;
            }
            state.entries[kind] = fresh;
            return store.put('entries', fresh);
        }).then(function () {
            saidSaved();
        }).catch(fail);
        return saving;
    }

    function saveCondition() {
        return saveSheetEntry('condition', readCondition());
    }

    function saveReturn() {
        return saveSheetEntry('return', readReturn());
    }

    function saidSaved() {
        var place = part('saved');
        place.classList.remove('error');
        place.textContent = texts.saved_at.replace('%s', new Date().toLocaleTimeString(texts.lang));
        part('discard').hidden = !(current && current.entries && (current.entries.condition || current.entries['return']));
        showOffer();
    }

    function renderReturns(payload) {
        var returns = current.sheet.returns;
        var hasLines = !!returns && returns.items.length + returns.accessories.length > 0;
        part('returns-block').hidden = !hasLines;
        part('return-items').textContent = '';
        part('accessories').textContent = '';
        if (!hasLines) {
            return;
        }
        returns.items.forEach(function (item) {
            var typed = (payload.items || {})[item.id] || item;
            var name = item.name + (item.serial ? ' (' + item.serial + ')' : '');
            var wrapper = make('div', 'field');
            var label = make('label', '', name + ' - ' + texts.return_state);
            var select = make('select');
            select.id = 'return-' + item.id;
            label.htmlFor = select.id;
            Object.keys(returns.states).forEach(function (state) { select.appendChild(new Option(returns.states[state], state)); });
            select.value = String(typed.state);
            var commentLabel = make('label', 'note', texts.comment);
            var comment = make('input');
            comment.type = 'text';
            comment.maxLength = 255;
            comment.id = 'return-comment-' + item.id;
            comment.value = typed.comment;
            comment.setAttribute('aria-label', name + ' - ' + texts.comment);
            commentLabel.htmlFor = comment.id;
            [label, select, commentLabel, comment].forEach(function (element) { wrapper.appendChild(element); });
            part('return-items').appendChild(wrapper);
        });
        part('accessories-block').hidden = !returns.accessories.length;
        returns.accessories.forEach(function (accessory) {
            var typed = (payload.accessories || {})[accessory.id];
            var label = make('label', 'check');
            var box = make('input');
            box.type = 'checkbox';
            box.id = 'accessory-' + accessory.id;
            box.checked = typed === undefined ? accessory.returned : typed === '1';
            label.appendChild(box);
            label.appendChild(make('span', '', accessory.name + (accessory.quantity > 1 ? ' \u00d7 ' + accessory.quantity : '')));
            part('accessories').appendChild(label);
        });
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

    function placeDot(marker, number, className) {
        var dot = make('span', 'dot' + className + (marker.severity ? ' major' : ''), String(number));
        dot.style.left = marker.x + '%';
        dot.style.top = marker.y + '%';
        var view = document.querySelector('[data-view="' + marker.view_index + '"]');
        if (view) {
            view.appendChild(dot);
        }
        return dot;
    }

    // Repères déjà dans GLPI : à lire seulement. Ceux posés sur place prennent les numéros suivants.
    function renderKnownMarkers() {
        var known = current.sheet.markers || [];
        var list = part('known');
        list.textContent = '';
        part('known-help').hidden = !known.length;
        known.forEach(function (marker, index) {
            placeDot(marker, index + 1, ' known');
            var view = current.sheet.views.filter(function (row) { return row.index === marker.view_index; })[0];
            var item = make('li', 'known-line', texts.marker_known.replace('%d', index + 1));
            item.appendChild(make('div', '', marker.description || texts.marker_empty));
            item.appendChild(make('div', 'note', [view && view.label, marker.severity ? texts.damage_major : ''].filter(Boolean).join(' - ')));
            list.appendChild(item);
        });
        return known.length;
    }

    function renderMarkers() {
        document.querySelectorAll('.dot').forEach(function (dot) { dot.remove(); });
        var first = renderKnownMarkers() + 1;
        var list = part('markers');
        list.textContent = '';
        current.markers.forEach(function (marker, index) {
            var number = first + index;
            var title = texts.marker.replace('%d', number);
            var dot = placeDot(marker, number, '');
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
            var find = function (kind) {
                return entries.filter(function (row) { return row.kind === kind && row.items_id === sheet.id; })[0] || null;
            };
            var mine = { condition: find('condition'), 'return': find('return') };
            var both = [mine.condition, mine['return']].filter(Boolean);
            var isSent = both.some(function (entry) { return entry.sent; });
            var payload = mine.condition ? mine.condition.payload : {};
            current = { sheet: sheet, entries: mine, markers: (payload.markers || []).slice() };
            showResult('', false);
            part('name', part('sheet')).textContent = sheet.item;
            part('sheet-detail').textContent = [sheet.type + ' ' + sheet.reference, sheet.serial].concat(both.map(function (entry) { return entry.message; })).filter(Boolean).join(' - ');
            part('saved').classList.remove('error');
            part('saved').textContent = texts.autosave;
            part('observations-block').hidden = !sheet.observations_enabled;
            part('checklist-block').hidden = !sheet.checklist.length;
            part('damage-block').hidden = !sheet.views.length;
            part('observations').value = payload.observations !== undefined ? payload.observations : sheet.observations;
            part('locked').hidden = !isSent;
            part('fields').disabled = isSent;
            part('discard').hidden = !both.length || isSent;
            renderChecklist(payload.checklist || {});
            renderViews();
            renderMarkers();
            renderReturns(mine['return'] ? mine['return'].payload : {});
            return renderPhotos();
        }).then(function () { show('sheet'); }).catch(fail);
    }

    // --- Préparer une fiche -------------------------------------------------------------------------------
    function chosenItem() {
        return current.items.filter(function (item) { return item.key === part('item').value; })[0];
    }

    function renderCreateType() {
        var isHandover = part('type').value === '0';
        var item = chosenItem();
        var people = current.people.filter(function (person) { return person.id !== item.holder_id; });
        part('person').textContent = '';
        people.forEach(function (person) { part('person').appendChild(new Option(person.name, person.id)); });
        part('person-block').hidden = !isHandover || !people.length;
        part('no-person').hidden = !isHandover || people.length > 0;
        part('create-keep').disabled = isHandover && !people.length;
    }

    function renderCreateItem() {
        var item = chosenItem();
        var select = part('type');
        part('item-detail').textContent = [item.serial, item.holder ? texts.create_holder.replace('%s', item.holder) : texts.create_no_holder].filter(Boolean).join(' - ');
        select.textContent = '';
        if (item.handover) {
            select.appendChild(new Option(texts.handover, '0'));
        }
        if (item['return']) {
            select.appendChild(new Option(texts['return'], '1'));
        }
        part('create-observations-block').hidden = !item.observations_enabled;
        renderCreateType();
    }

    function renderCreate() {
        return Promise.all([store.taken('item'), store.taken('person'), store.all('entries')]).then(function (data) {
            var planned = data[2].filter(function (entry) { return entry.kind === 'sheet'; });
            // Une seule fiche par matériel et par sortie : la suivante dépendrait d'une fiche pas encore créée.
            current.items = data[0].filter(function (item) {
                return !planned.some(function (entry) { return store.itemKey(entry.payload.itemtype, entry.items_id) === item.key; });
            });
            current.people = data[1];
            part('item').textContent = '';
            current.items.forEach(function (item) { part('item').appendChild(new Option(item.name, item.key)); });
            part('create-form').hidden = !current.items.length;
            part('create-none').hidden = current.items.length > 0;
            part('create-observations').value = '';
            if (current.items.length) {
                renderCreateItem();
            }
            var list = part('planned');
            list.textContent = '';
            part('planned-block').hidden = !planned.length;
            planned.sort(function (a, b) { return b.saved - a.saved; }).forEach(function (entry) {
                var item = make('li', 'row');
                var label = make('div', '', entry.title);
                var note = [entry.payload.observations, entry.message, entry.sent ? texts.sent_unknown : ''].filter(Boolean).join(' - ');
                label.appendChild(make('div', 'note', note));
                item.appendChild(label);
                if (!entry.sent) {
                    var button = make('button', 'danger', texts.remove);
                    button.type = 'button';
                    button.setAttribute('aria-label', texts.remove + ' ' + entry.title);
                    button.addEventListener('click', function () {
                        if (window.confirm(texts.discard_confirm)) {
                            store.remove('entries', entry.uuid).then(renderCreate).catch(fail);
                        }
                    });
                    item.appendChild(button);
                }
                list.appendChild(item);
            });
        });
    }

    function openCreate() {
        current = { create: true, items: [], people: [] };
        showResult('', false);
        part('create-message').textContent = '';
        part('create-message').classList.remove('error');
        return renderCreate().then(function () { show('create'); }).catch(fail);
    }

    function keepCreation() {
        var item = chosenItem();
        var type = Number(part('type').value);
        var person = part('person');
        var payload = { itemtype: item.itemtype, type: type, base: item.base };
        var name = item.holder;
        if (type === 0) {
            payload.users_id = Number(person.value);
            name = person.options[person.selectedIndex].text;
        }
        var observations = part('create-observations').value.trim();
        if (item.observations_enabled && observations) {
            payload.observations = observations;
        }
        var entry = store.newEntry('sheet', item.id, payload);
        entry.title = (type === 0 ? texts.handover : texts['return']) + ' - ' + item.name + ' - ' + name;
        entry.holder = item.holder;
        part('create-keep').disabled = true;
        return store.put('entries', entry).then(function () {
            part('create-message').classList.remove('error');
            part('create-message').textContent = texts.create_saved;
            return renderCreate();
        }).then(showOffer).catch(fail);
    }

    // --- Démarrage --------------------------------------------------------------------------------------
    function keepTyping() {
        if (current && current.sheet && !part('fields').disabled) {
            saveCondition();
            saveReturn();
        }
    }

    function start() {
        document.documentElement.lang = texts.lang;
        document.title = texts.title;
        document.querySelectorAll('[data-t]').forEach(function (element) {
            element.textContent = texts[element.dataset.t] || '';
        });
        part('empty-texts').textContent = '';
        part('empty-texts').appendChild(make('p', '', texts.nothing));
        document.querySelectorAll('[data-o-back]').forEach(function (button) {
            button.addEventListener('click', function () { saving.then(home).then(sendIfAutomatic); });
        });
        part('send').addEventListener('click', function () { sendEntries(false); });
        part('back-online-send').addEventListener('click', function () {
            keepTyping();
            saving.then(home).then(function () { return sendEntries(false); });
        });
        part('item').addEventListener('change', renderCreateItem);
        part('type').addEventListener('change', renderCreateType);
        part('create-form').addEventListener('submit', function (event) {
            event.preventDefault();
            keepCreation();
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
        part('returns-block').addEventListener('change', saveReturn);
        // Le téléphone peut fermer l'application sans prévenir : garder aussi le texte en cours de frappe.
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'hidden') {
                keepTyping();
            }
        });
        part('photo').addEventListener('change', function () { addPhoto(this); });
        part('discard').addEventListener('click', function () {
            if (!window.confirm(texts.discard_confirm)) {
                return;
            }
            saving.then(function () {
                return Promise.all([current.entries.condition, current.entries['return']].filter(Boolean).map(function (entry) {
                    return store.remove('entries', entry.uuid);
                }));
            }).then(function () { return openSheet(current.sheet); }).catch(fail);
        });
        return home().then(sendIfAutomatic);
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
