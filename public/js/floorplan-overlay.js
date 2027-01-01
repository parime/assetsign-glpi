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
 * Issues #701 et #703 : icônes de dotation et légende du plan. Chaque icône est placée dans le contour de son
 * lieu, sans couvrir un nom ni, si la place suffit, un matériel. Elle suit la taille du plan et l'affichage des
 * noms. Sans ce script, l'icône reste au centre du lieu.
 */
(function () {
    'use strict';

    var root = document.getElementById('assetsign-plan');
    if (!root) {
        return;
    }
    var STEPS = 12;
    var stage = root.querySelector('[data-plan-stage]');
    var names = root.querySelector('#assetsign-plan-names');
    var badges = Array.prototype.slice.call(root.querySelectorAll('[data-plan-badge]'));
    var frame = null;

    function find(kind, id) {
        return root.querySelector('[data-' + kind + '="' + id + '"]');
    }

    // Rectangle, en pixels dans le plan, d'un élément centré sur sa position en pourcentage.
    function box(element, width, height) {
        return {
            x: parseFloat(element.style.left) * width / 100,
            y: parseFloat(element.style.top) * height / 100,
            w: element.offsetWidth / 2,
            h: element.offsetHeight / 2
        };
    }

    function overlaps(x, y, half, other) {
        return Math.abs(x - other.x) < half + other.w && Math.abs(y - other.y) < half + other.h;
    }

    function contains(corners, x, y) {
        var inside = false;
        corners.forEach(function (corner, index) {
            var previous = corners[(index || corners.length) - 1];
            if ((previous[1] > y) !== (corner[1] > y)
                && x < previous[0] + (y - previous[1]) * (corner[0] - previous[0]) / (corner[1] - previous[1])) {
                inside = !inside;
            }
        });
        return inside;
    }

    function fits(corners, x, y, half) {
        return contains(corners, x, y) && [[-1, -1], [1, -1], [1, 1], [-1, 1]].every(function (side) {
            return contains(corners, x + side[0] * half, y + side[1] * half);
        });
    }

    // Autour du nom d'abord, puis sur une grille qui couvre le lieu.
    function candidates(corners, label, half) {
        var spots = label.w === 0 ? [[label.x, label.y]] : [
            [label.x, label.y - label.h - half - 1],
            [label.x, label.y + label.h + half + 1],
            [label.x - label.w - half - 1, label.y],
            [label.x + label.w + half + 1, label.y]
        ];
        var xs = corners.map(function (corner) { return corner[0]; });
        var ys = corners.map(function (corner) { return corner[1]; });
        var left = Math.min.apply(null, xs);
        var top = Math.min.apply(null, ys);
        var width = Math.max.apply(null, xs) - left;
        var height = Math.max.apply(null, ys) - top;
        for (var row = 1; row < STEPS; row++) {
            for (var column = 1; column < STEPS; column++) {
                spots.push([left + width * column / STEPS, top + height * row / STEPS]);
            }
        }
        return spots;
    }

    // above : bureaux dessinés par-dessus ce lieu ; l'icône d'un secteur n'y va pas, elle semblerait la leur.
    function choose(corners, label, others, above, half) {
        var spots = candidates(corners, label, half).filter(function (spot) {
            return !above.some(function (inner) { return contains(inner, spot[0], spot[1]); });
        });
        var free = function (spot) { return label.w === 0 || !overlaps(spot[0], spot[1], half, label); };
        var tests = [
            function (spot) {
                return free(spot) && fits(corners, spot[0], spot[1], half)
                    && !others.some(function (other) { return overlaps(spot[0], spot[1], half, other); });
            },
            function (spot) { return free(spot) && fits(corners, spot[0], spot[1], half); },
            // Lieu trop petit : au moins le centre de l'icône dedans, le nom toujours lisible.
            function (spot) { return free(spot) && contains(corners, spot[0], spot[1]); },
            // Le nom couvre tout le lieu : l'icône est accolée au nom, sans en cacher un autre.
            function (spot) { return !others.some(function (other) { return overlaps(spot[0], spot[1], half, other); }); }
        ];
        return tests.reduce(function (found, test) { return found || spots.find(test); }, undefined) || spots[0] || [label.x, label.y];
    }

    function cornersOf(outline, width, height) {
        return outline.querySelector('polygon').getAttribute('points').split(' ').map(function (pair) {
            var point = pair.split(',');
            return [point[0] * width / 100, point[1] * height / 100];
        });
    }

    function visible(selector) {
        return Array.prototype.filter.call(stage.querySelectorAll(selector), function (element) { return element.offsetWidth > 0; });
    }

    function place() {
        frame = null;
        var width = stage.clientWidth;
        var height = stage.clientHeight;
        if (width === 0 || height === 0) {
            return;
        }
        var labels = {};
        visible('[data-plan-label]').forEach(function (label) { labels[label.dataset.planLabel] = box(label, width, height); });
        var obstacles = Object.keys(labels).map(function (id) { return labels[id]; })
            .concat(visible('[data-plan-marker]').map(function (marker) { return box(marker, width, height); }));
        // Dans l'ordre du dessin : ceux qui suivent un contour sont plus petits, et par-dessus.
        var order = Array.prototype.slice.call(stage.querySelectorAll('[data-plan-outline]:not(.d-none)'));
        var shapes = order.map(function (outline) { return cornersOf(outline, width, height); });
        // Tout est mesuré avant de déplacer quoi que ce soit : une seule mise en page, même avec 500 lieux.
        var moves = badges.filter(function (badge) { return badge.offsetWidth > 0; }).map(function (badge) {
            var id = badge.dataset.planBadge;
            var half = badge.offsetWidth / 2;
            var label = labels[id] || Object.assign(box(find('plan-label', id), width, height), { w: 0, h: 0 });
            var rank = order.indexOf(find('plan-outline', id));
            var above = shapes.slice(rank + 1).filter(function (inner) {
                return inner.some(function (corner) { return contains(shapes[rank], corner[0], corner[1]); });
            });
            var spot = choose(shapes[rank], label, obstacles, above, half);
            obstacles.push({ x: spot[0], y: spot[1], w: half, h: half });
            return [badge, spot];
        });
        moves.forEach(function (move) {
            move[0].style.left = move[1][0] * 100 / width + '%';
            move[0].style.top = move[1][1] * 100 / height + '%';
        });
    }

    function later() {
        if (frame === null) {
            frame = requestAnimationFrame(place);
        }
    }

    // Lieux dessinés de chaque ligne de la légende.
    function count() {
        var rows = Array.prototype.slice.call(root.querySelectorAll('[data-outline-row]:not(.d-none)'));
        root.querySelectorAll('[data-legend-key]').forEach(function (line) {
            var total = rows.filter(function (row) { return row.dataset.legendKeys.split(' ').indexOf(line.dataset.legendKey) !== -1; }).length;
            line.querySelector('[data-legend-count]').textContent = total;
            line.classList.toggle('d-none', total === 0 && 'legendOptional' in line.dataset);
        });
    }

    root.addEventListener('assetsign:outline', function (event) {
        var badge = find('plan-badge', event.detail.id);
        if (badge) {
            badge.classList.toggle('d-none', !event.detail.drawn);
        }
        count();
        later();
    });
    names.addEventListener('change', later);
    new ResizeObserver(later).observe(stage);
    later();
})();
