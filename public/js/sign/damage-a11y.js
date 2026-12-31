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

// Issue #346 : clavier et noms accessibles des repères de l'état des lieux, communs à
// damage-annotation.js (enregistrement immédiat) et damage-annotation-local.js (saisie différée).
window.AssetsignDamageA11y = (function () {
    'use strict';

    var i18n = window.ASSETSIGN_DAMAGE_I18N || {};
    var panelNumber = 0;

    // Nom lu par un lecteur d'écran : gravité, puis description.
    function decorate(marker) {
        var severity = marker.classList.contains('damage-marker-major') ? i18n.markerMajor : i18n.markerMinor;
        marker.setAttribute('tabindex', '0');
        marker.setAttribute('role', 'button');
        marker.setAttribute('aria-label', severity + ' : ' + (marker.title || i18n.noDescription));
    }

    function clamp(value) {
        return Math.min(100, Math.max(0, value));
    }

    // Entrée ou Espace : description. Flèches : déplacement (Maj : plus vite), enregistré après une pause.
    function keys(container, marker, handlers) {
        var steps = { ArrowLeft: [-2, 0], ArrowRight: [2, 0], ArrowUp: [0, -2], ArrowDown: [0, 2] };
        var timer = null;
        marker.addEventListener('keydown', function (evt) {
            if (evt.key === 'Enter' || evt.key === ' ') {
                evt.preventDefault();
                handlers.open();
                return;
            }
            var step = steps[evt.key];
            if (!step || marker.classList.contains('damage-marker-pending')) {
                return;
            }
            evt.preventDefault();
            var factor = evt.shiftKey ? 5 : 1;
            var x = clamp(parseFloat(marker.style.left) + step[0] * factor);
            var y = clamp(parseFloat(marker.style.top) + step[1] * factor);
            marker.style.left = x + '%';
            marker.style.top = y + '%';
            window.clearTimeout(timer);
            timer = window.setTimeout(function () { handlers.move(x, y); }, 600);
        });
    }

    // Panneau d'un repère : libellés reliés aux champs, focus à l'ouverture, Échap pour fermer.
    function panel(element, close) {
        panelNumber += 1;
        var labels = element.querySelectorAll('label');
        var fields = [element.querySelector('.damage-marker-desc'), element.querySelector('.damage-marker-severity')];
        fields.forEach(function (field, index) {
            field.id = 'damage-field-' + panelNumber + '-' + index;
            labels[index].htmlFor = field.id;
        });
        element.addEventListener('keydown', function (evt) {
            if (evt.key === 'Escape') {
                evt.preventDefault();
                close();
            }
        });
        fields[0].focus();
    }

    function addButtonOf(container) {
        return container.parentElement.querySelector('.damage-add-button');
    }

    // Bouton « Ajouter un repère » et zone d'annonce de chaque vue.
    function addButton(container, onAdd) {
        var label = container.parentElement.querySelector('.damage-view-label');
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-outline-secondary damage-add-button';
        button.textContent = i18n.addMarker;
        button.setAttribute('aria-label', i18n.addMarker + ' : ' + (label ? label.textContent.trim() : ''));
        button.addEventListener('click', onAdd);
        var status = document.createElement('p');
        status.className = 'visually-hidden damage-status';
        status.setAttribute('role', 'status');
        container.parentElement.appendChild(button);
        container.parentElement.appendChild(status);
    }

    function announce(container, message) {
        var status = container.parentElement.querySelector('.damage-status');
        if (status) {
            status.textContent = message;
        }
    }

    return { i18n: i18n, decorate: decorate, keys: keys, panel: panel, addButton: addButton, addButtonOf: addButtonOf,
        announce: announce };
})();
