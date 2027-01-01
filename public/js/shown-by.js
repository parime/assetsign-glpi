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
 * Issue #654 : un bloc [data-assetsign-shown-by="<id d'une case ou d'un bouton radio>"] n'est montré que si
 * elle est cochée. Il est seulement masqué : ses champs restent envoyés et gardent leur valeur, et sortent de
 * la tabulation. Sans JavaScript, tout reste visible.
 */
(function () {
    'use strict';

    document.querySelectorAll('[data-assetsign-shown-by]').forEach(function (block) {
        var box = document.getElementById(block.dataset.assetsignShownBy);
        if (!box) {
            return;
        }

        function sync() {
            block.classList.toggle('d-none', !box.checked);
            if (!box.checked || !window.tinymce) {
                return;
            }
            // Un éditeur créé pendant que son bloc était masqué n'a pas pu mesurer sa hauteur.
            window.tinymce.get().forEach(function (editor) {
                if (block.contains(editor.getElement()) && editor.initialized && editor.plugins.autoresize) {
                    editor.execCommand('mceAutoResize');
                }
            });
        }

        // Un bouton radio ne prévient pas quand un autre choix le décoche.
        var group = box.type === 'radio' && box.form
            ? Array.prototype.filter.call(box.form.elements, function (field) { return field.type === 'radio' && field.name === box.name; })
            : [box];
        group.forEach(function (field) { field.addEventListener('change', sync); });
        sync();
    });
})();
