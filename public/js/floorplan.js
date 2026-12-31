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
 * Issue #270 : onglet « Plan » d'un lieu. Recherche, choix d'un matériel, placement à la souris (glisser depuis
 * la liste, déplacer un repère, cliquer sur le plan) et au clavier (position saisie, flèches). Le serveur
 * contrôle de nouveau tout à l'enregistrement.
 */
(function () {
    'use strict';

    var root = document.getElementById('assetsign-plan');
    if (!root) {
        return;
    }
    var stage = root.querySelector('[data-plan-stage]');
    var view = stage.parentNode;
    var search = root.querySelector('#assetsign-plan-search');
    var status = root.querySelector('[data-plan-status]');
    var edit = root.querySelector('#assetsign-plan-edit');
    var form = root.querySelector('[data-plan-position]');
    var rows = {};
    var markers = {};
    var selected = null;
    var zoom = 1;
    var keyTimer = null;

    root.querySelectorAll('[data-plan-row]').forEach(function (row) { rows[row.dataset.planRow] = row; });
    root.querySelectorAll('[data-plan-marker]').forEach(function (marker) { markers[marker.dataset.planMarker] = marker; });

    function say(text, value) {
        // Fonction de remplacement : un « $ » du nom n'est pas interprété.
        status.textContent = text.replace(/%[sd]/, function () { return value; });
    }

    function editing() {
        return edit !== null && edit.checked;
    }

    function canPlace(key) {
        return rows[key].dataset.canPlace === '1';
    }

    function clamp(value) {
        return Math.round(Math.min(100, Math.max(0, value)) * 100) / 100;
    }

    function fold(text) {
        return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }

    // ------------------------------------------------------------------ Affichage

    function count() {
        ['placed', 'waiting'].forEach(function (name) {
            root.querySelector('[data-plan-count="' + name + '"]').textContent =
                root.querySelectorAll('[data-plan-list="' + name + '"] > li').length;
        });
    }

    function move(key, x, y) {
        markers[key].style.left = x + '%';
        markers[key].style.top = y + '%';
        if (form && key === selected) {
            form.elements.x.value = x;
            form.elements.y.value = y;
        }
    }

    function render(key) {
        var row = rows[key];
        var placed = !markers[key].hidden;
        var list = root.querySelector('[data-plan-list="' + (placed ? 'placed' : 'waiting') + '"]');
        if (row.parentNode !== list) {
            list.appendChild(row);
            count();
        }
        if (form && key === selected) {
            form.querySelector('[data-plan-remove]').hidden = !placed;
        }
    }

    function select(key) {
        if (selected !== null) {
            rows[selected].querySelector('[data-plan-details]').hidden = true;
            rows[selected].querySelector('[data-plan-select]').setAttribute('aria-expanded', 'false');
            markers[selected].classList.remove('is-selected');
        }
        selected = key;
        if (form) {
            form.hidden = key === null || !canPlace(key);
        }
        if (key === null) {
            return;
        }
        var details = rows[key].querySelector('[data-plan-details]');
        details.hidden = false;
        rows[key].querySelector('[data-plan-select]').setAttribute('aria-expanded', 'true');
        markers[key].classList.add('is-selected');
        if (form && canPlace(key)) {
            details.appendChild(form);
            form.elements.x.value = markers[key].hidden ? '' : rows[key].dataset.x;
            form.elements.y.value = markers[key].hidden ? '' : rows[key].dataset.y;
            render(key);
        }
    }

    function show(key) {
        rows[key].scrollIntoView({ block: 'nearest' });
        if (!markers[key].hidden) {
            markers[key].scrollIntoView({ block: 'nearest', inline: 'nearest' });
        }
    }

    function filter() {
        var words = fold(search.value).split(/\s+/).filter(Boolean);
        var found = [];
        Object.keys(rows).forEach(function (key) {
            var text = fold(rows[key].dataset.search);
            var match = words.every(function (word) { return text.indexOf(word) !== -1; });
            rows[key].hidden = !match;
            markers[key].classList.toggle('is-dimmed', !match);
            markers[key].classList.toggle('is-found', match && words.length > 0);
            if (match) {
                found.push(key);
            }
        });
        if (words.length === 0) {
            status.textContent = '';
            return;
        }
        say(root.dataset.textFound, found.length);
        if (found.length === 1) {
            select(found[0]);
            show(found[0]);
        }
    }

    // ------------------------------------------------------------- Enregistrement

    function send(key, action, values) {
        var body = new URLSearchParams(values || {});
        var separator = key.lastIndexOf(':');
        body.set(action, '1');
        body.set('id', root.dataset.id);
        body.set('itemtype', key.slice(0, separator));
        body.set('items_id', key.slice(separator + 1));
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

    function place(key, x, y) {
        var row = rows[key];
        var before = { hidden: markers[key].hidden, x: row.dataset.x, y: row.dataset.y };
        x = clamp(x);
        y = clamp(y);
        markers[key].hidden = false;
        row.dataset.x = x;
        row.dataset.y = y;
        move(key, x, y);
        render(key);
        return send(key, 'place', { x: x, y: y }).then(function () {
            say(root.dataset.textSaved, row.dataset.name);
        }).catch(function () {
            markers[key].hidden = before.hidden;
            row.dataset.x = before.x;
            row.dataset.y = before.y;
            move(key, before.x, before.y);
            render(key);
            say(root.dataset.textFailed, '');
        });
    }

    function remove(key) {
        send(key, 'unplace').then(function () {
            markers[key].hidden = true;
            render(key);
            select(key);
            rows[key].querySelector('[data-plan-select]').focus();
            say(root.dataset.textRemoved, rows[key].dataset.name);
        }).catch(function () { say(root.dataset.textFailed, ''); });
    }

    function pointIn(event) {
        var box = stage.getBoundingClientRect();
        return { x: (event.clientX - box.left) * 100 / box.width, y: (event.clientY - box.top) * 100 / box.height };
    }

    // --------------------------------------------------------- Liste et recherche

    Object.keys(rows).forEach(function (key) {
        rows[key].querySelector('[data-plan-select]').addEventListener('click', function () {
            select(selected === key ? null : key);
            if (selected === key) {
                show(key);
            }
        });
        rows[key].addEventListener('dragstart', function (event) {
            event.dataTransfer.setData('text/plain', key);
            event.dataTransfer.effectAllowed = 'move';
            root.dataset.dragging = key;
        });
        rows[key].addEventListener('dragend', function () { delete root.dataset.dragging; });
    });
    search.addEventListener('input', filter);
    // La recherche est dans la page : Entrée ne doit rien envoyer.
    search.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
        }
    });
    root.querySelectorAll('[data-plan-zoom]').forEach(function (button) {
        button.addEventListener('click', function () {
            zoom = Math.min(4, Math.max(1, zoom + parseInt(button.dataset.planZoom, 10) / 2));
            stage.style.width = zoom * 100 + '%';
            if (selected !== null) {
                show(selected);
            }
        });
    });

    // -------------------------------------------------------------------- Repères

    Object.keys(markers).forEach(function (key) {
        var marker = markers[key];
        var start = null;

        marker.addEventListener('click', function (event) {
            event.stopPropagation();
            if (selected !== key) {
                select(key);
            }
            rows[key].scrollIntoView({ block: 'nearest' });
        });
        marker.addEventListener('pointerdown', function (event) {
            if (editing() && canPlace(key) && event.button === 0) {
                start = { x: event.clientX, y: event.clientY, moved: false };
                marker.setPointerCapture(event.pointerId);
            }
        });
        marker.addEventListener('pointermove', function (event) {
            if (!start) {
                return;
            }
            // Un tremblement de la main n'est pas un déplacement.
            start.moved = start.moved || Math.abs(event.clientX - start.x) + Math.abs(event.clientY - start.y) > 4;
            if (start.moved) {
                var point = pointIn(event);
                move(key, clamp(point.x), clamp(point.y));
            }
        });
        marker.addEventListener('pointerup', function (event) {
            if (start && start.moved) {
                var point = pointIn(event);
                select(key);
                place(key, point.x, point.y);
            }
            start = null;
        });
        marker.addEventListener('pointercancel', function () {
            start = null;
            move(key, rows[key].dataset.x, rows[key].dataset.y);
        });
        marker.addEventListener('keydown', function (event) {
            var step = event.shiftKey ? 5 : 0.5;
            var delta = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }[event.key];
            if (!delta || !editing() || !canPlace(key)) {
                return;
            }
            event.preventDefault();
            if (selected !== key) {
                select(key);
            }
            var x = clamp(parseFloat(marker.style.left) + delta[0]);
            var y = clamp(parseFloat(marker.style.top) + delta[1]);
            move(key, x, y);
            // Une seule requête à la fin du déplacement, pas une par appui.
            clearTimeout(keyTimer);
            keyTimer = setTimeout(function () { place(key, x, y); }, 500);
        });
    });

    // ------------------------------------------------------------------ Placement

    if (edit) {
        edit.addEventListener('change', function () {
            root.classList.toggle('is-editing', edit.checked);
            root.querySelector('[data-plan-help]').hidden = !edit.checked;
            Object.keys(rows).forEach(function (key) { rows[key].draggable = edit.checked && canPlace(key); });
        });
        stage.addEventListener('dragover', function (event) {
            if (root.dataset.dragging) {
                event.preventDefault();
            }
        });
        stage.addEventListener('drop', function (event) {
            var key = root.dataset.dragging;
            if (key) {
                var point = pointIn(event);
                event.preventDefault();
                select(key);
                place(key, point.x, point.y);
            }
        });
        // Écran tactile, ou sans glisser : choisir dans la liste puis toucher le plan.
        stage.addEventListener('click', function (event) {
            if (editing() && selected !== null && canPlace(selected) && markers[selected].hidden) {
                var point = pointIn(event);
                place(selected, point.x, point.y);
            }
        });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            place(selected, parseFloat(form.elements.x.value), parseFloat(form.elements.y.value));
        });
        form.querySelector('[data-plan-remove]').addEventListener('click', function () { remove(selected); });
    }

    // ------------------------------------------------- « Situer sur le plan »

    if (search.value !== '') {
        filter();
        view.scrollIntoView({ block: 'nearest' });
    } else if (rows[root.dataset.focus]) {
        select(root.dataset.focus);
        show(root.dataset.focus);
        markers[root.dataset.focus].classList.add('is-found');
        if (edit && markers[root.dataset.focus].hidden) {
            edit.click();
        }
    }
})();
