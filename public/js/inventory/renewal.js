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
 * Issue #615 : choix des matériels du renouvellement. Le choix suit la personne d'une page et d'un filtre
 * à l'autre (sessionStorage du navigateur) ; le serveur contrôle de nouveau tout à la création.
 */
(function () {
    'use strict';

    var form = document.getElementById('assetsign-renewal-form');
    var status = form && form.querySelector('[data-renewal-status]');
    if (!status) {
        return;
    }
    var max = parseInt(form.dataset.max, 10);
    var storageKey = form.dataset.storageKey;
    var boxes = Array.prototype.slice.call(form.querySelectorAll('input[name="items[]"]'));
    var pageBox = form.querySelector('[data-renewal-page]');
    var clear = form.querySelector('[data-renewal-clear]');
    var list = form.querySelector('[data-renewal-chosen]');
    var submit = form.querySelector('button[name="create_change"]');
    var emptyText = status.textContent;
    var chosen = {};

    function read() {
        var stored = {};
        try {
            stored = JSON.parse(window.sessionStorage.getItem(storageKey) || '{}') || {};
        } catch (e) {
            stored = {};
        }
        // Choix refusé par le serveur : rendu tel quel.
        chosen = form.dataset.restored ? JSON.parse(form.dataset.restored) : stored;
    }

    function save() {
        try {
            window.sessionStorage.setItem(storageKey, JSON.stringify(chosen));
        } catch (e) {
            // Stockage refusé par le navigateur : le choix se limite à la page affichée.
        }
    }

    function render() {
        var keys = Object.keys(chosen);
        var full = keys.length >= max;
        boxes.forEach(function (box) {
            box.checked = Object.prototype.hasOwnProperty.call(chosen, box.value);
            box.disabled = full && !box.checked;
        });
        if (pageBox) {
            var checked = boxes.filter(function (box) { return box.checked; }).length;
            pageBox.checked = checked > 0 && checked === boxes.length;
            pageBox.indeterminate = checked > 0 && checked < boxes.length;
        }
        status.textContent = keys.length === 0
            ? emptyText
            : form.dataset.textCount.replace('%1$d', keys.length).replace('%2$d', max)
                + (full ? '. ' + form.dataset.textFull : '');
        submit.disabled = keys.length === 0 || keys.length > max;
        clear.classList.toggle('d-none', keys.length === 0);
        list.classList.toggle('d-none', keys.length === 0);
        list.replaceChildren.apply(list, keys.map(function (key) {
            var button = document.createElement('button');
            var icon = document.createElement('i');
            button.type = 'button';
            button.className = 'btn btn-sm btn-outline-secondary';
            button.dataset.key = key;
            button.setAttribute('aria-label', form.dataset.textRemove.replace('%s', chosen[key]));
            button.textContent = chosen[key] + ' ';
            icon.className = 'ti ti-x ms-1';
            button.appendChild(icon);
            return button;
        }));
    }

    function change(update) {
        update();
        save();
        render();
    }

    read();
    boxes.forEach(function (box) {
        if (Object.prototype.hasOwnProperty.call(chosen, box.value)) {
            chosen[box.value] = box.dataset.label;
        }
        box.addEventListener('change', function () {
            change(function () {
                if (box.checked) {
                    chosen[box.value] = box.dataset.label;
                } else {
                    delete chosen[box.value];
                }
            });
        });
    });
    if (pageBox) {
        pageBox.addEventListener('change', function () {
            // Maximum déjà atteint avec des matériels de cette page : la case les décoche.
            var wanted = pageBox.checked
                && !(Object.keys(chosen).length >= max && boxes.some(function (box) {
                    return Object.prototype.hasOwnProperty.call(chosen, box.value);
                }));
            change(function () {
                boxes.forEach(function (box) {
                    if (!wanted) {
                        delete chosen[box.value];
                    } else if (Object.keys(chosen).length < max) {
                        chosen[box.value] = box.dataset.label;
                    }
                });
            });
        });
    }
    clear.addEventListener('click', function () {
        change(function () { chosen = {}; });
        submit.focus();
    });
    list.addEventListener('click', function (event) {
        var button = event.target.closest('button[data-key]');
        if (button) {
            change(function () { delete chosen[button.dataset.key]; });
            (list.querySelector('button') || status).focus();
        }
    });
    form.addEventListener('submit', function () {
        var onPage = boxes.map(function (box) { return box.value; });
        Object.keys(chosen).forEach(function (key) {
            if (onPage.indexOf(key) === -1) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'items[]';
                input.value = key;
                form.appendChild(input);
            }
        });
        // Changement créé : le prochain choix repart de zéro ; refusé : le serveur rend ce choix.
        chosen = {};
        save();
    });
    save();
    render();
})();
