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

(function () {
    'use strict';

    var a11y = window.AssetsignDamageA11y;

    var containers = document.querySelectorAll('.damage-view[data-mode="local"]');
    if (containers.length === 0) {
        return; // rien a cabler (etat des lieux desactive, ou fiche non concernee)
    }

    // Contrairement a damage-annotation.js (qui persiste chaque action tout
    // de suite par AJAX, cf. front/damagemarker.php), une fiche de maintenance
    // n'existe pas encore au moment ou ces marqueurs sont deposes (formulaire
    // de creation, cf. Maintenance.php - fiche immuable des sa creation,
    // aucune fenetre d'edition ulterieure a offrir). Etat garde entierement
    // cote client, serialise en JSON dans le champ cache #damage_markers_input
    // a chaque modification, et soumis d'un bloc avec le reste du formulaire.
    var markers = []; // { tempId, viewIndex, x, y, description, severity }
    var nextTempId = 1;

    var hiddenInput = document.getElementById('damage_markers_input');

    function syncHiddenInput() {
        if (!hiddenInput) {
            return;
        }
        hiddenInput.value = JSON.stringify(markers.map(function (m) {
            return {
                view_index: m.viewIndex,
                x: m.x,
                y: m.y,
                description: m.description,
                severity: m.severity
            };
        }));
    }

    function percentFromEvent(container, clientX, clientY) {
        var rect = container.getBoundingClientRect();
        var x = ((clientX - rect.left) / rect.width) * 100;
        var y = ((clientY - rect.top) / rect.height) * 100;
        return {
            x: Math.min(100, Math.max(0, x)),
            y: Math.min(100, Math.max(0, y))
        };
    }

    function createMarkerElement(container, marker) {
        var el = document.createElement('div');
        el.className = 'damage-marker' + (marker.severity === 1 ? ' damage-marker-major' : '');
        el.dataset.tempId = marker.tempId;
        el.style.left = marker.x + '%';
        el.style.top = marker.y + '%';
        el.title = marker.description || '';
        container.appendChild(el);
        wireMarker(container, marker, el);
        return el;
    }

    function refocus(container, el) {
        (el && el.isConnected ? el : a11y.addButtonOf(container)).focus();
    }

    function wireMarker(container, marker, el) {
        var dragging = false;
        var moved = false;

        a11y.decorate(el);
        a11y.keys(container, el, {
            open: function () { openMarkerPanel(container, marker, el); },
            move: function (x, y) {
                marker.x = x;
                marker.y = y;
                syncHiddenInput();
                a11y.announce(container, a11y.i18n.moved);
            }
        });

        el.addEventListener('mousedown', function (evt) {
            evt.stopPropagation();
            dragging = true;
            moved = false;
        });

        document.addEventListener('mousemove', function (evt) {
            if (!dragging) {
                return;
            }
            moved = true;
            var pos = percentFromEvent(container, evt.clientX, evt.clientY);
            el.style.left = pos.x + '%';
            el.style.top = pos.y + '%';
        });

        document.addEventListener('mouseup', function (evt) {
            if (!dragging) {
                return;
            }
            dragging = false;
            if (moved) {
                var pos = percentFromEvent(container, evt.clientX, evt.clientY);
                marker.x = pos.x;
                marker.y = pos.y;
                syncHiddenInput();
            } else {
                openMarkerPanel(container, marker, el);
            }
        });
    }

    function openMarkerPanel(container, marker, el) {
        var existing = container.parentElement.querySelector('.damage-marker-panel');
        if (existing) {
            existing.remove();
        }

        var panel = document.createElement('div');
        panel.className = 'damage-marker-panel';
        panel.innerHTML =
            '<label>' + (window.ASSETSIGN_DAMAGE_I18N.description || 'Description') + '</label>' +
            '<input type="text" class="form-control form-control-sm damage-marker-desc" value="' +
                (marker.description || '').replace(/"/g, '&quot;') + '">' +
            '<label>' + (window.ASSETSIGN_DAMAGE_I18N.severity || 'Gravité') + '</label>' +
            '<select class="form-select form-select-sm damage-marker-severity">' +
                '<option value="0"' + (marker.severity === 1 ? '' : ' selected') + '>' +
                    (window.ASSETSIGN_DAMAGE_I18N.minor || 'Mineure') + '</option>' +
                '<option value="1"' + (marker.severity === 1 ? ' selected' : '') + '>' +
                    (window.ASSETSIGN_DAMAGE_I18N.major || 'Majeure') + '</option>' +
            '</select>' +
            '<div class="damage-marker-panel-actions">' +
                '<button type="button" class="btn btn-sm btn-secondary damage-marker-save">' + (window.ASSETSIGN_DAMAGE_I18N.save || 'Enregistrer') + '</button>' +
                '<button type="button" class="btn btn-sm btn-outline-danger damage-marker-delete">' + (window.ASSETSIGN_DAMAGE_I18N.deleteLabel || 'Supprimer') + '</button>' +
            '</div>';

        container.parentElement.appendChild(panel);
        a11y.panel(panel, function () {
            panel.remove();
            refocus(container, el);
        });

        panel.querySelector('.damage-marker-save').addEventListener('click', function () {
            marker.description = panel.querySelector('.damage-marker-desc').value;
            marker.severity = panel.querySelector('.damage-marker-severity').value === '1' ? 1 : 0;
            el.title = marker.description;
            el.classList.toggle('damage-marker-major', marker.severity === 1);
            a11y.decorate(el);
            syncHiddenInput();
            panel.remove();
            refocus(container, el);
            a11y.announce(container, a11y.i18n.saved);
        });

        panel.querySelector('.damage-marker-delete').addEventListener('click', function () {
            markers = markers.filter(function (m) { return m.tempId !== marker.tempId; });
            el.remove();
            syncHiddenInput();
            panel.remove();
            refocus(container, null);
            a11y.announce(container, a11y.i18n.deleted);
        });
    }

    containers.forEach(function (container) {
        var viewIndex = parseInt(container.dataset.viewIndex, 10);

        function addAt(pos) {
            var marker = {
                tempId: nextTempId++,
                viewIndex: viewIndex,
                x: pos.x,
                y: pos.y,
                description: '',
                severity: 0
            };
            markers.push(marker);
            var el = createMarkerElement(container, marker);
            syncHiddenInput();
            a11y.announce(container, a11y.i18n.added);
            return el;
        }

        container.addEventListener('click', function (evt) {
            if (evt.target !== container && !evt.target.classList.contains('damage-view-img')) {
                return; // clic sur un marqueur existant, deja gere par wireMarker/mouseup
            }
            addAt(percentFromEvent(container, evt.clientX, evt.clientY));
        });
        a11y.addButton(container, function () {
            addAt({ x: 50, y: 50 }).focus();
        });
    });

    syncHiddenInput(); // champ cache initialise a "[]" des le chargement
})();
