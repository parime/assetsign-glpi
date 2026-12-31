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
 * Issue #668 : arrivée par « Localiser ». Amène le contour cherché à l'écran et l'annonce dans la zone d'état.
 */
(function () {
    'use strict';

    var label = document.querySelector('.assetsign-plan-label.is-target');
    var row = document.querySelector('[data-plan-target]');
    if (!label) {
        return;
    }
    var stage = label.parentNode;
    var image = stage.querySelector('img');
    var outline = stage.querySelector('.assetsign-plan-outline.is-target polygon');
    var GAP = 6;

    /** Surface commune à deux cadres, en pixels. */
    function overlap(a, b) {
        return Math.max(0, Math.min(a.right, b.right) - Math.max(a.left, b.left))
            * Math.max(0, Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top));
    }

    /**
     * Pose l'épingle à l'endroit, au centre du contour si rien ne s'y trouve, sinon autour, qui cache le moins de repères de matériel.
     * Sans contour dessiné, elle garde la place donnée par le serveur.
     */
    function place() {
        var frame = stage.getBoundingClientRect();
        if (!outline || frame.width === 0) {
            return;
        }
        var target = outline.getBoundingClientRect();
        var size = label.getBoundingClientRect();
        var markers = Array.prototype.map.call(stage.querySelectorAll('.assetsign-plan-marker'), function (marker) {
            return marker.getBoundingClientRect();
        });
        var middleX = (target.left + target.right) / 2;
        var middleY = (target.top + target.bottom) / 2;
        var halfX = size.width / 2;
        var halfY = size.height / 2;
        var best = null;
        [
            [middleX, middleY],
            [middleX, target.top - halfY - GAP],
            [middleX, target.bottom + halfY + GAP],
            [middleX, target.top + halfY + GAP],
            [middleX, target.bottom - halfY - GAP],
            [target.right + halfX + GAP, middleY],
            [target.left - halfX - GAP, middleY]
        ].forEach(function (point) {
            // Jamais hors du plan : le nom serait coupé.
            var x = Math.min(Math.max(point[0], frame.left + halfX), frame.right - halfX);
            var y = Math.min(Math.max(point[1], frame.top + halfY), frame.bottom - halfY);
            var box = { left: x - halfX, right: x + halfX, top: y - halfY, bottom: y + halfY };
            var hidden = markers.reduce(function (sum, marker) { return sum + overlap(box, marker); }, 0);
            if (best === null || hidden < best.hidden) {
                best = { x: x, y: y, hidden: hidden };
            }
        });
        label.style.left = ((best.x - frame.left) / frame.width * 100) + '%';
        label.style.top = ((best.y - frame.top) / frame.height * 100) + '%';
    }

    function reveal() {
        if (row) {
            row.scrollIntoView({ block: 'nearest' });
        }
        label.scrollIntoView({ block: 'center', inline: 'center' });
    }

    if (row) {
        document.querySelector('[data-plan-status]').textContent = row.dataset.planTarget;
    }
    place();
    reveal();
    // Zoom, fenêtre redimensionnée, repère déplacé ou masqué par la recherche : la place libre change.
    new ResizeObserver(place).observe(stage);
    new MutationObserver(function (changes) {
        if (changes.some(function (change) { return change.target.classList.contains('assetsign-plan-marker') || change.type === 'childList'; })) {
            place();
        }
    }).observe(stage, { subtree: true, childList: true, attributes: true, attributeFilter: ['style', 'hidden', 'class'] });
    // L'image a déjà sa place (width et height) ; un second passage corrige une mise en page tardive.
    if (!image.complete) {
        image.addEventListener('load', function () {
            place();
            reveal();
        }, { once: true });
    }
})();
