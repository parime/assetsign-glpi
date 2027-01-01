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

/**
 * Issue #657 : contours des lieux sur un plan. Dessin à la souris, au doigt (toucher chaque angle, glisser les
 * points) et au clavier (boutons, flèches, Suppr, Échap), annonces dans la zone d'état du plan. Le serveur
 * contrôle de nouveau tout à l'enregistrement.
 */
(function () {
    'use strict';

    var root = document.getElementById('assetsign-plan');
    if (!root) {
        return;
    }
    var NAMES_KEY = 'assetsign-plan-names';
    var stage = root.querySelector('[data-plan-stage]');
    var status = root.querySelector('[data-plan-status]');
    var names = root.querySelector('#assetsign-plan-names');
    var placing = root.querySelector('#assetsign-plan-edit');
    var tools = root.querySelector('[data-outline-tools]');
    var picker = root.querySelector('[data-pick-list]'); // Seulement sur la fiche du lieu qui porte le plan.
    var draft = root.querySelector('[data-outline-draft]');
    var text = tools.dataset;
    var min = parseInt(text.min, 10);
    var max = parseInt(text.max, 10);
    var drawing = null; // { id, opener, fresh, before }
    var points = [];
    var handles = [];
    var selected = -1;
    var sayTimer = null;

    function tool(name) {
        return tools.querySelector('[data-outline-' + name + ']');
    }

    function find(kind, id) {
        return root.querySelector('[data-' + kind + '="' + id + '"]');
    }

    function nameOf(id) {
        return find('plan-label', id).textContent;
    }

    // Fonction de remplacement : un « $ » du nom n'est pas interprété.
    function format(pattern) {
        var values = Array.prototype.slice.call(arguments, 1);
        return pattern.replace(/%(?:(\d)\$)?[sd]/g, function (match, position) {
            return values[position ? position - 1 : 0];
        });
    }

    function say(message) {
        clearTimeout(sayTimer);
        status.textContent = message;
    }

    function clamp(value) {
        return Math.round(Math.min(100, Math.max(0, value)) * 100) / 100;
    }

    function pointIn(event) {
        var box = stage.getBoundingClientRect();
        return [clamp((event.clientX - box.left) * 100 / box.width), clamp((event.clientY - box.top) * 100 / box.height)];
    }

    // --------------------------------------------------------- Nom des lieux

    function showNames() {
        root.classList.toggle('has-names', names.checked);
    }

    try {
        names.checked = window.localStorage.getItem(NAMES_KEY) === '1';
    } catch (e) {
        names.checked = false;
    }
    showNames();
    names.addEventListener('change', function () {
        showNames();
        try {
            window.localStorage.setItem(NAMES_KEY, names.checked ? '1' : '0');
        } catch (e) {
            // Stockage refusé par le navigateur : le choix vaut pour cette page.
        }
    });

    // ---------------------------------------------------------------- Points

    function describe(index) {
        var percent = points[index].map(function (value) {
            return value.toLocaleString(document.documentElement.lang || undefined) + ' %';
        });
        return format(text.textPoint, index + 1, points.length, percent[0], percent[1]);
    }

    function refresh() {
        draft.setAttribute('points', points.map(function (point) { return point.join(','); }).join(' '));
        handles.forEach(function (handle, index) {
            handle.style.left = points[index][0] + '%';
            handle.style.top = points[index][1] + '%';
            handle.classList.toggle('is-selected', index === selected);
            handle.setAttribute('aria-label', describe(index));
        });
        tool('save').disabled = tool('save-next').disabled = points.length < min;
        tool('remove').disabled = selected < 0;
        tool('rectangle').hidden = points.length > 0;
    }

    function choose(index, focus) {
        selected = index;
        refresh();
        if (focus && index >= 0) {
            handles[index].focus({ preventScroll: true });
            handles[index].scrollIntoView({ block: 'nearest', inline: 'nearest' });
        }
    }

    function createHandle() {
        var handle = document.createElement('button');
        var start = null;
        var index = function () { return handles.indexOf(handle); };
        handle.type = 'button';
        handle.className = 'assetsign-plan-handle';

        handle.addEventListener('click', function (event) {
            event.stopPropagation();
            choose(index(), true);
        });
        handle.addEventListener('focus', function () {
            if (selected !== index()) {
                choose(index(), false);
            }
        });
        handle.addEventListener('pointerdown', function (event) {
            if (event.button === 0) {
                start = { x: event.clientX, y: event.clientY, from: points[index()], moved: false };
                handle.setPointerCapture(event.pointerId);
            }
        });
        handle.addEventListener('pointermove', function (event) {
            if (!start) {
                return;
            }
            // Un tremblement de la main n'est pas un déplacement.
            start.moved = start.moved || Math.abs(event.clientX - start.x) + Math.abs(event.clientY - start.y) > 4;
            if (start.moved) {
                points[index()] = pointIn(event);
                choose(index(), false);
            }
        });
        handle.addEventListener('pointerup', function () { start = null; });
        handle.addEventListener('pointercancel', function () {
            if (start) {
                points[index()] = start.from;
                start = null;
                refresh();
            }
        });
        handle.addEventListener('keydown', function (event) {
            var step = event.shiftKey ? 5 : 0.5;
            var delta = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }[event.key];
            if (event.key === 'Delete' || event.key === 'Backspace') {
                event.preventDefault();
                removePoint();
            } else if (delta) {
                event.preventDefault();
                var point = points[index()];
                points[index()] = [clamp(point[0] + delta[0]), clamp(point[1] + delta[1])];
                refresh();
                // Une seule annonce à la fin du déplacement, pas une par appui.
                clearTimeout(sayTimer);
                sayTimer = setTimeout(function () {
                    if (drawing && selected >= 0) {
                        say(describe(selected));
                    }
                }, 500);
            }
        });
        return handle;
    }

    function insert(position, point, focus) {
        if (points.length >= max) {
            say(format(text.textMax, max));
            return;
        }
        var handle = createHandle();
        points.splice(position, 0, point);
        stage.insertBefore(handle, handles[position] || null);
        handles.splice(position, 0, handle);
        choose(position, focus);
        say(describe(position));
    }

    // Au clavier : au milieu du côté qui suit le point choisi, ou à côté des premiers points.
    function addPoint() {
        var from = points[selected] || points[points.length - 1];
        if (!from) {
            insert(0, [50, 50], true);
        } else if (points.length < min) {
            var offset = points.length === 1 ? [10, 0] : [0, 10];
            insert(points.length, [clamp(from[0] + (from[0] > 85 ? -1 : 1) * offset[0]), clamp(from[1] + (from[1] > 85 ? -1 : 1) * offset[1])], true);
        } else {
            var index = points.indexOf(from);
            var next = points[(index + 1) % points.length];
            insert(index + 1, [clamp((from[0] + next[0]) / 2), clamp((from[1] + next[1]) / 2)], true);
        }
    }

    function removePoint() {
        if (selected < 0) {
            return;
        }
        points.splice(selected, 1);
        handles.splice(selected, 1)[0].remove();
        selected = Math.min(selected, points.length - 1);
        refresh();
        (handles[selected] || tool('add')).focus();
        say(format(text.textRemoved, points.length));
    }

    // Côté du contour le plus proche du clic, à l'écran : un point ajouté à un contour fini s'y insère.
    function nearestSide(point) {
        var box = stage.getBoundingClientRect();
        var best = { index: points.length, distance: Infinity };
        points.forEach(function (from, index) {
            var to = points[(index + 1) % points.length];
            var dx = (to[0] - from[0]) * box.width;
            var dy = (to[1] - from[1]) * box.height;
            var px = (point[0] - from[0]) * box.width;
            var py = (point[1] - from[1]) * box.height;
            var ratio = Math.min(1, Math.max(0, (px * dx + py * dy) / (dx * dx + dy * dy || 1)));
            var distance = Math.hypot(px - ratio * dx, py - ratio * dy);
            if (distance < best.distance) {
                best = { index: index + 1, distance: distance };
            }
        });
        return best.index;
    }

    // --------------------------------------------------------------- Dessin

    function open(id, opener) {
        if (drawing && !close(true)) {
            return;
        }
        if (placing && placing.checked) {
            placing.click();
        }
        var existing = find('plan-outline', id).querySelector('polygon').getAttribute('points');
        drawing = { id: id, opener: opener, fresh: existing === '', before: existing };
        root.classList.add('is-drawing');
        find('plan-outline', id).classList.add('is-hidden');
        if (placing) {
            placing.disabled = true;
        }
        tools.hidden = false;
        tool('title').textContent = format(text.textTitle, nameOf(id));
        tool('save-next').hidden = !fromPicker(opener) || nextPick(id) === null;
        existing.split(' ').filter(Boolean).forEach(function (pair, index) {
            var handle = createHandle();
            points.push(pair.split(',').map(Number));
            stage.appendChild(handle);
            handles[index] = handle;
        });
        choose(points.length - 1, false);
        // Le plan d'abord, puis les outils juste au-dessus : les deux à l'écran quand la place suffit.
        stage.parentNode.scrollIntoView({ block: 'nearest' });
        tools.scrollIntoView({ block: 'nearest' });
        (handles[0] || tool('add')).focus({ preventScroll: true });
        say(drawing.fresh ? text.textStart : text.textChange);
    }

    // Faux si la personne veut garder son dessin.
    function close(ask) {
        if (ask && draft.getAttribute('points') !== drawing.before && !window.confirm(text.textLeave)) {
            return false;
        }
        var ended = drawing;
        drawing = null;
        find('plan-outline', ended.id).classList.remove('is-hidden');
        root.classList.remove('is-drawing');
        handles.forEach(function (handle) { handle.remove(); });
        handles = [];
        points = [];
        selected = -1;
        refresh();
        tools.hidden = true;
        if (placing) {
            placing.disabled = false;
        }
        ended.opener.focus();
        return true;
    }

    function cancel() {
        if (close(true)) {
            say(text.textCanceled);
        }
    }

    // ------------------------------------------------------- Enregistrement

    function send(id, action, values) {
        var body = new URLSearchParams(values || {});
        body.set(action, '1');
        body.set('id', root.dataset.id);
        body.set('locations_id', id);
        var token = document.querySelector('meta[property="glpi:csrf_token"]');
        return fetch(root.dataset.url, {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': token ? token.content : '' }
        }).then(function (response) {
            if (!response.ok) {
                throw new Error(String(response.status));
            }
            return response.json();
        });
    }

    function surface(outline) {
        var corners = outline.querySelector('polygon').getAttribute('points').split(' ').map(function (pair) { return pair.split(',').map(Number); });
        return Math.abs(corners.reduce(function (sum, corner, index) {
            var next = corners[(index + 1) % corners.length];
            return sum + corner[0] * next[1] - next[0] * corner[1];
        }, 0));
    }

    // Comme au chargement : les petits contours au-dessus, un secteur ne doit pas couvrir ses bureaux.
    function stack() {
        var drawn = Array.prototype.slice.call(root.querySelectorAll('[data-plan-outline]:not(.d-none)'));
        drawn.sort(function (a, b) { return surface(b) - surface(a); });
        drawn.forEach(function (outline) { draft.parentNode.insertBefore(outline, draft); });
    }

    // Contour, nom, liste et boutons d'un lieu, après l'enregistrement.
    function show(id, outline) {
        var drawn = outline.drawn;
        var label = find('plan-label', id);
        var row = find('outline-row', id);
        find('plan-outline', id).querySelector('polygon').setAttribute('points', drawn ? outline.points : '');
        find('plan-outline', id).classList.toggle('d-none', !drawn);
        label.classList.toggle('d-none', !drawn);
        row.classList.toggle('d-none', !drawn);
        row.classList.toggle('d-flex', drawn);
        if (drawn) {
            label.style.left = outline.label[0] + '%';
            label.style.top = outline.label[1] + '%';
        }
        var start = root.querySelector('[data-outline-start]');
        if (start && start.contains(find('outline-edit', id))) {
            start.querySelector('[data-outline-edit-text]').textContent = drawn ? text.textEdit : text.textDraw;
            find('outline-erase', id).classList.toggle('d-none', !drawn);
        }
        var count = root.querySelectorAll('[data-outline-row]:not(.d-none)').length;
        root.querySelector('[data-outline-count]').textContent = count;
        root.querySelector('[data-outline-none]').classList.toggle('d-none', count > 0);
        stack();
        updatePick(id, drawn);
        // Icône et légende de ce lieu : floorplan-overlay.js.
        root.dispatchEvent(new CustomEvent('assetsign:outline', { detail: { id: id, drawn: drawn } }));
    }

    function save(goOn) {
        var id = drawing.id;
        var next = fromPicker(drawing.opener) ? nextPick(id) : null;
        tool('save').disabled = tool('save-next').disabled = true;
        send(id, 'outline', { points: JSON.stringify(points) }).then(function (outline) {
            show(id, outline);
            close(false);
            if (next === null) {
                say(format(text.textSaved, nameOf(id)));
                return;
            }
            var button = next.querySelector('[data-outline-edit]');
            if (goOn) {
                open(next.dataset.pick, button);
            } else {
                button.focus();
            }
            say(format(text.textNext, nameOf(id), nameOf(next.dataset.pick)));
        }).catch(function (error) {
            tool('save').disabled = tool('save-next').disabled = false;
            say(error.message === '400' ? text.textInvalid : text.textFailed);
        });
    }

    function erase(id) {
        if ((drawing && !close(true)) || !window.confirm(format(text.textErase, nameOf(id)))) {
            return;
        }
        send(id, 'erase_outline').then(function (outline) {
            show(id, outline);
            // Le bouton utilisé vient de disparaître : le focus va au dessin, ou à la liste.
            var edit = Array.prototype.filter.call(root.querySelectorAll('[data-outline-edit="' + id + '"]'), function (button) { return button.offsetParent; })[0];
            (edit || root.querySelector('[data-outline-title-list]')).focus();
            say(format(text.textErased, nameOf(id)));
        }).catch(function () { say(text.textFailed); });
    }

    // ------------------------------------------- Choix du lieu à dessiner

    function fromPicker(button) {
        return picker !== null && picker.contains(button);
    }

    function picks() {
        return picker === null ? [] : Array.prototype.slice.call(picker.children);
    }

    // Lieu sans contour qui suit celui-ci dans la liste, recherche comprise ; à la fin, le premier qui reste.
    function nextPick(id) {
        var rows = picks();
        var from = rows.findIndex(function (row) { return row.dataset.pick === id; });
        return rows.slice(from + 1).concat(rows.slice(0, from)).find(function (row) {
            return row.dataset.drawn === '0' && !row.hidden;
        }) || null;
    }

    // Sans contour d'abord, puis dans l'ordre de l'arborescence.
    function arrange() {
        picks().sort(function (a, b) {
            return a.dataset.drawn - b.dataset.drawn || a.dataset.order - b.dataset.order;
        }).forEach(function (row) { picker.appendChild(row); });
    }

    function updatePick(id, drawn) {
        var row = picks().find(function (one) { return one.dataset.pick === id; });
        if (!row) {
            return;
        }
        row.dataset.drawn = drawn ? '1' : '0';
        row.querySelector('[data-pick-drawn]').classList.toggle('d-none', !drawn);
        arrange();
        root.querySelector('[data-pick-count]').textContent = picks().filter(function (one) { return one.dataset.drawn === '0'; }).length;
    }

    function fold(value) {
        return value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }

    if (picker !== null) {
        var search = root.querySelector('[data-pick-search]');
        // Rang dans l'arborescence, gardé quand un lieu change de groupe.
        picks().sort(function (a, b) {
            return a.dataset.search.localeCompare(b.dataset.search, undefined, { numeric: true });
        }).forEach(function (row, index) { row.dataset.order = index; });
        arrange();
        search.addEventListener('input', function () {
            var words = fold(search.value).split(/\s+/).filter(Boolean);
            picks().forEach(function (row) {
                var value = fold(row.dataset.search);
                row.hidden = !words.every(function (word) { return value.indexOf(word) !== -1; });
            });
            say(format(root.dataset.textFound, picks().filter(function (row) { return !row.hidden; }).length));
        });
        // La recherche est dans la page : Entrée ne doit rien envoyer.
        search.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
        });
    }

    // ---------------------------------------------------------- Commandes

    root.querySelectorAll('[data-outline-edit]').forEach(function (button) {
        button.addEventListener('click', function () { open(button.dataset.outlineEdit, button); });
    });
    root.querySelectorAll('[data-outline-erase]').forEach(function (button) {
        button.addEventListener('click', function () { erase(button.dataset.outlineErase); });
    });
    tool('save').addEventListener('click', function () { save(false); });
    tool('save-next').addEventListener('click', function () { save(true); });
    tool('add').addEventListener('click', addPoint);
    tool('remove').addEventListener('click', removePoint);
    tool('cancel').addEventListener('click', cancel);
    tool('rectangle').addEventListener('click', function () {
        [[40, 40], [60, 40], [60, 60], [40, 60]].forEach(function (point, index) { insert(index, point, false); });
        choose(0, true);
        say(describe(0));
    });
    stage.addEventListener('click', function (event) {
        if (drawing) {
            event.preventDefault();
            // Entrée sur un lien de contour ou un repère : ce n'est pas un angle à ajouter.
            if (event.target.closest('a, button')) {
                return;
            }
            var point = pointIn(event);
            insert(drawing.fresh ? points.length : nearestSide(point), point, false);
        }
    });
    root.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && drawing) {
            event.preventDefault();
            event.stopPropagation();
            cancel();
        }
    });
})();
