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

// Issue #570 : rapport de rapprochement d'un inventaire physique. Filtres par colonne, appliques
// dans le navigateur et gardes pour la session (le rapport est recharge apres chaque scan, la page
// apres une suppression), et confirmation avant de supprimer une ligne ou de cloturer.
(function () {
    'use strict';

    var report = document.getElementById('assetsign-inventory-report');
    if (!report) {
        return;
    }
    var storageKey = 'assetsign-inventory-filters-' + report.dataset.campaign;
    var filters = {};
    var focused = null;

    try {
        filters = JSON.parse(window.sessionStorage.getItem(storageKey) || '{}') || {};
    } catch (e) {
        filters = {};
    }

    function save() {
        try {
            window.sessionStorage.setItem(storageKey, JSON.stringify(filters));
        } catch (e) {
            // Stockage refuse par le navigateur : les filtres valent pour cette page seulement.
        }
    }

    // Sans accents ni majuscules : « etage » trouve « Étage ».
    function normalize(text) {
        return String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }

    function matches(row, active) {
        return active.every(function (filter) {
            if (filter.key === 'status') {
                return row.dataset.status === filter.value;
            }
            var cell = row.querySelector('[data-col="' + filter.key + '"]');
            var text = cell ? normalize(cell.textContent) : '';
            return filter.words.every(function (word) { return text.indexOf(word) !== -1; });
        });
    }

    function apply() {
        var active = [];
        report.querySelectorAll('[data-filter]').forEach(function (field) {
            var value = field.value.trim();
            if (value !== '') {
                active.push({ key: field.dataset.filter, value: value, words: normalize(value).split(/\s+/) });
            }
        });
        var shown = 0;
        report.querySelectorAll('[data-report-row]').forEach(function (row) {
            var visible = matches(row, active);
            row.classList.toggle('d-none', !visible);
            shown += visible ? 1 : 0;
        });
        var count = report.querySelector('[data-filter-count]');
        if (count) {
            count.textContent = String(shown);
        }
        var reset = report.querySelector('[data-filter-reset]');
        if (reset) {
            reset.classList.toggle('d-none', active.length === 0);
        }
    }

    function restore() {
        report.querySelectorAll('[data-filter]').forEach(function (field) {
            field.value = filters[field.dataset.filter] || '';
            if (focused === field.dataset.filter) {
                field.focus();
            }
        });
        apply();
    }

    report.addEventListener('input', function (event) {
        var field = event.target.closest('[data-filter]');
        if (field) {
            filters[field.dataset.filter] = field.value;
            save();
            apply();
        }
    });
    // Le filtre en cours de frappe garde le focus quand le rapport est recharge par la camera.
    document.addEventListener('focusin', function (event) {
        var field = event.target.closest('#assetsign-inventory-report [data-filter]');
        focused = field ? field.dataset.filter : null;
    });
    report.addEventListener('click', function (event) {
        if (event.target.closest('[data-filter-reset]')) {
            filters = {};
            save();
            restore();
        }
    });
    report.addEventListener('submit', function (event) {
        var message = event.target.dataset.assetsignConfirm;
        if (!message) {
            return;
        }
        var detail = event.submitter ? event.submitter.dataset.confirmDetail : '';
        if (!window.confirm(detail ? message + '\n' + detail : message)) {
            event.preventDefault();
        }
    });
    report.addEventListener('assetsign:report-loaded', restore);
    restore();
})();
